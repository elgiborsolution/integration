<?php

namespace Tests\Feature;

use App\Models\User;
use ElgiborSolution\Attachments\Concerns\HasAttachments;
use ElgiborSolution\Attachments\Models\Attachment;
use ElgiborSolution\Documents\Events\DocumentStored;
use ElgiborSolution\Documents\Facades\Documents;
use ElgiborSolution\Documents\Support\SampleData;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** A host-app model that stores rendered documents (reuses the users table). */
class DocumentOwner extends User
{
    use HasAttachments;

    protected $table = 'users';
}

/**
 * laravel-documents 1.0 inside the full app: rendering, branding API with real auth permissions, tenancy, both envelope
 * modes, and store() / queue() / attachment logos through laravel-attachments.
 */
class DocumentsTest extends TestCase
{
    private const BRANDING = ['name' => 'PT Harness', 'address' => 'Jl. Harness 1', 'primary_color' => '#0F766E',
        'bank_accounts' => [['bank' => 'BCA', 'account_number' => '123', 'account_name' => 'PT Harness']]];


    public function test_every_template_renders_a_pdf_next_to_all_packages(): void
    {
        $this->assertTrue(Schema::hasTable('document_brandings'));
        $this->assertTrue(Schema::hasTable('document_templates'));
        foreach (['invoice' => 'a4', 'quotation' => 'a4', 'purchase-order' => 'a4', 'delivery-note' => 'a4', 'receipt' => 'a5'] as $type => $paper) {
            $pdf = Documents::make($type, SampleData::for($type), ['paper' => $paper])->pdf();
            $this->assertStringStartsWith('%PDF-', $pdf, $type);
        }
        $thermal = Documents::make('receipt', SampleData::thermal(), ['paper' => 'thermal-58']);
        $this->assertStringStartsWith('%PDF-', $thermal->pdf());
        $this->assertStringStartsWith("\x1B@", $thermal->escpos());
    }

    public function test_branding_api_with_auth_permissions_and_tenant_isolation(): void
    {
        config(['documents.branding.driver' => 'database']);
        $editor = $this->userWith(['Documents.Brandings.View', 'Documents.Brandings.Edit']);
        $viewer = $this->userWith(['Documents.Brandings.View']);
        $other = $this->userWith(['Documents.Brandings.View', 'Documents.Brandings.Edit'], ['tenant_id' => '2']);
        $envelope = (bool) config('elgibor.responses.envelope');

        $this->as($editor, 'PUT', 'api/documents/branding', self::BRANDING)->assertCreated()->assertJsonPath('data.name', 'PT Harness');
        if ($envelope) {
            $this->as($editor, 'GET', 'api/documents/branding')->assertOk()->assertJsonPath('status', 200)->assertJsonPath('errors', null);
        }
        $this->as($viewer, 'GET', 'api/documents/branding')->assertOk()->assertJsonPath('data.bank_accounts.0.bank', 'BCA');
        $this->as($viewer, 'PUT', 'api/documents/branding', self::BRANDING)->assertForbidden();
        $this->as($editor, 'PUT', 'api/documents/branding', ['primary_color' => 'red;x'] + self::BRANDING)->assertUnprocessable();

        $this->as($other, 'GET', 'api/documents/branding')->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->json('GET', 'api/documents/branding', [], $this->bearer($other) + ['X-Tenant' => '1'])->assertForbidden();
        $this->assertFalse(Route::has('documents.templates.index'), 'tenant templates are off by default');

        $html = app(TenantResolver::class)->runAs('1', fn () => Documents::make('invoice', SampleData::invoice())->html());
        $this->assertStringContainsString('PT Harness', $html);
        $html = app(TenantResolver::class)->runAs('2', fn () => Documents::make('invoice', SampleData::invoice())->html());
        $this->assertStringNotContainsString('PT Harness', $html);
    }

    public function test_store_queue_and_logo_go_through_laravel_attachments(): void
    {
        Storage::fake('local');
        Event::fake([DocumentStored::class]);
        $owner = $this->userWith(['Documents.Brandings.Edit'], ['tenant_id' => '1']);
        $other = $this->userWith(['Documents.Brandings.Edit'], ['tenant_id' => '2']);
        $model = DocumentOwner::query()->findOrFail($owner->id);
        $tenants = app(TenantResolver::class);

        // store(): the PDF becomes a private attachment of the model, in the rendering tenant.
        $attachment = $tenants->runAs('1', fn () => Documents::make('invoice', SampleData::invoice())->store($model, 'invoices'));
        $this->assertInstanceOf(Attachment::class, $attachment);
        $this->assertSame('1', $attachment->tenant_id);
        $this->assertSame('application/pdf', $attachment->mime);
        $this->assertSame('INV-2026-12-0042.pdf', $attachment->original_name);
        $this->assertCount(1, $model->attachments('invoices')->get());

        // queue(): the sync queue runs the job inside the tenant and fires DocumentStored with the attachment.
        $pending = $tenants->runAs('1', fn () => Documents::make('receipt', SampleData::for('receipt'))->queue($model, 'receipts'));
        Event::assertDispatched(DocumentStored::class, fn (DocumentStored $e) => $e->pendingId === $pending->id
            && $e->tenantId === '1' && $e->attachment instanceof Attachment && $e->attachment->tenant_id === '1');
        $this->assertCount(1, $model->attachments('receipts')->get());

        // Branding logo by attachment id: only an image attachment of the same tenant is accepted.
        config(['documents.branding.driver' => 'database']);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        $logo = $tenants->runAs('1', fn () => $model->attach(UploadedFile::fake()->createWithContent('logo.png', $png), 'logos'));
        $this->as($owner, 'PUT', 'api/documents/branding', ['logo_attachment_id' => (string) $logo->id] + self::BRANDING)->assertCreated();
        $this->as($other, 'PUT', 'api/documents/branding', ['logo_attachment_id' => (string) $logo->id] + self::BRANDING)
            ->assertUnprocessable();
        $this->as($owner, 'PUT', 'api/documents/branding', ['logo_attachment_id' => (string) $attachment->id] + self::BRANDING)
            ->assertUnprocessable(); // a PDF is not a logo
    }
}
