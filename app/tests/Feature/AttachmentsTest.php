<?php

namespace Tests\Feature;

use App\Models\User;
use ElgiborSolution\Attachments\AttachmentManager;
use ElgiborSolution\Attachments\Concerns\HasAttachments;
use ElgiborSolution\Attachments\Models\Attachment;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** A host-app model with attachments (reuses the users table). */
class AttachableProfile extends User
{
    use HasAttachments;

    protected $table = 'users';
}

class AttachmentsTest extends TestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Gate::define('attachments.view', fn ($user, Attachment $a) => true); // tenant is checked by the package first
    }

    public function test_attach_download_via_signed_url_and_other_tenant_denied(): void
    {
        $owner = $this->userWith([], ['tenant_id' => '1']);
        $other = $this->userWith([], ['tenant_id' => '2']);
        $profile = AttachableProfile::query()->findOrFail($owner->id);

        $attachment = app(TenantResolver::class)->runAs('1', fn () => $profile->attach(
            UploadedFile::fake()->createWithContent('Faktur.pdf', self::PDF), 'invoices'));

        $this->assertSame('1', $attachment->tenant_id);
        $this->assertSame('application/pdf', $attachment->mime);
        $this->assertCount(1, $profile->attachments('invoices')->get());

        $url = app(AttachmentManager::class)->temporaryUrl($attachment);

        $this->app['auth']->forgetGuards();
        $ok = $this->get($url, $this->bearer($owner));
        $ok->assertOk();
        $this->assertSame(self::PDF, $ok->streamedContent());
        $this->assertSame('nosniff', $ok->headers->get('X-Content-Type-Options'));
        $this->assertStringStartsWith('attachment;', (string) $ok->headers->get('Content-Disposition'));

        $this->app['auth']->forgetGuards();
        $this->get($url, $this->bearer($other))->assertNotFound();          // other tenant, valid signature
        $this->app['auth']->forgetGuards();
        $this->get($url.'x', $this->bearer($owner))->assertForbidden();     // tampered signature
        $this->app['auth']->forgetGuards();
        $this->getJson($url)->assertUnauthorized();
    }

    public function test_upload_api_uses_auth_package_permissions(): void
    {
        config(['attachments.attachables' => ['profile' => AttachableProfile::class]]);
        Gate::define('attachments.create', fn ($user, $model) => (string) $model->tenant_id === (string) $user->tenant_id);
        $allowed = $this->userWith(['Attachments.Files.Create'], ['tenant_id' => '1']);
        $denied = $this->userWith([], ['tenant_id' => '1']);
        $body = fn () => ['attachable_type' => 'profile', 'attachable_id' => (string) $allowed->id,
            'file' => UploadedFile::fake()->createWithContent('a.pdf', self::PDF)];

        $this->app['auth']->forgetGuards();
        $this->post('api/attachments', $body(), $this->bearer($denied))->assertForbidden();
        $this->app['auth']->forgetGuards();
        $res = $this->post('api/attachments', $body(), $this->bearer($allowed))->assertCreated();

        $id = config('elgibor.responses.envelope') ? $res->json('data.id') : $res->json('id');
        $this->assertSame('1', Attachment::query()->findOrFail($id)->tenant_id);
    }
}
