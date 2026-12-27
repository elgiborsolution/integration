<?php

namespace Tests\Feature;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelEmail\Notifications\EmailChannel;
use ESolution\LaravelEmail\Notifications\EmailMessage;
use ESolution\LaravelEmail\Testing\SendGridFake;
use ESolution\WhatsApp\Models\WhatsappAccount;
use ESolution\WhatsApp\Models\WhatsappMessage as MessageRecord;
use ESolution\WhatsApp\Notifications\WhatsAppChannel;
use ESolution\WhatsApp\Notifications\WhatsAppMessage;
use ESolution\WhatsApp\Testing\WhatsAppFake;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification as Notify;
use Tests\TestCase;

/** Phase D5: Laravel notification channels of laravel-whatsapp-meta 3.1 and laravel-email 3.1 in one app. */
class NotificationChannelsTest extends TestCase
{
    public function test_whatsapp_channel_sends_through_the_package_and_stays_inside_the_tenant(): void
    {
        if (! class_exists(WhatsAppChannel::class)) {
            $this->markTestSkipped('laravel-whatsapp-meta < 3.1 has no notification channel');
        }
        config(['whatsapp.base_url' => 'https://graph.facebook.com/v23.0', 'whatsapp.queue' => null]);
        $fake = WhatsAppFake::fake();
        WhatsappAccount::create(['name' => 'T1', 'waba_id' => 'W1', 'phone_number_id' => 'PN-T1', 'access_token' => 'tok', 'is_default' => true, 'tenant_id' => '1']);
        Event::fake([NotificationFailed::class]);
        $tenants = app(TenantResolver::class);

        $tenants->runAs('1', fn () => Notify::route('whatsapp', '0812-3456-7890')->notify(new HarnessWaNotice()));
        $fake->assertMessageSent('6281234567890', fn (array $b) => $b['text']['body'] === 'Harness notice')
            ->assertNotificationSent(HarnessWaNotice::class, '6281234567890');
        $this->assertSame('sent', MessageRecord::sole()->status);

        // Tenant 2 has no account: refused, never served by tenant 1's account. Invalid number: not sent.
        $tenants->runAs('2', fn () => Notify::route('whatsapp', '0812-3456-7890')->notify(new HarnessWaNotice()));
        $tenants->runAs('1', fn () => Notify::route('whatsapp', '0812-abc')->notify(new HarnessWaNotice()));
        // Permanent Meta rejection (template not approved): reported, not thrown.
        $fake->failNext('send', 400, WhatsAppFake::error(400, 132001, 'Template does not exist'));
        $tenants->runAs('1', fn () => Notify::route('whatsapp', '0812-3456-7890')->notify(new HarnessWaNotice()));

        $fake->assertSentCount(1);
        foreach (['WHATSAPP_NO_ACCOUNT', 'WHATSAPP_INVALID_NUMBER', '132001'] as $code) {
            Event::assertDispatched(NotificationFailed::class, fn (NotificationFailed $e) => $e->channel === 'whatsapp'
                && ($e->data['code'] ?? null) === $code && ($e->data['transient'] ?? null) === false);
        }
    }

    public function test_email_channel_sends_through_sendgrid_and_skips_suppressed_addresses(): void
    {
        if (! class_exists(EmailChannel::class)) {
            $this->markTestSkipped('laravel-email < 3.1 has no notification channel');
        }
        config(['mail.from.address' => 'noreply@harness.test', 'mail.from.name' => 'Harness']);
        $fake = SendGridFake::fake();
        Event::fake([NotificationFailed::class]);
        DB::table('le_suppressions')->insert(['email' => 'bounced@example.com', 'reason' => 'bounce', 'created_at' => now(), 'updated_at' => now()]);

        Notify::route('esolution-email', 'Ann@Example.com')->notify(new HarnessMailNotice());
        Notify::route('esolution-email', 'bounced@example.com')->notify(new HarnessMailNotice());
        Notify::route('esolution-email', "a@example.com\r\nBcc: evil@example.com")->notify(new HarnessMailNotice());

        $fake->assertNotificationSent(HarnessMailNotice::class, 'ann@example.com')
            ->assertNotificationNotSent(HarnessMailNotice::class, 'bounced@example.com');
        $fake->assertSentCount(1);
        Event::assertDispatched(NotificationFailed::class, fn (NotificationFailed $e) => $e->channel === 'esolution-email'
            && ($e->data['code'] ?? null) === 'EMAIL_INVALID_ADDRESS' && ($e->data['transient'] ?? null) === false);
    }
}

class HarnessWaNotice extends Notification
{
    public function via(object $notifiable): array
    {
        return ['whatsapp'];
    }

    public function toWhatsApp(object $notifiable): WhatsAppMessage
    {
        return WhatsAppMessage::text('Harness notice');
    }
}

class HarnessMailNotice extends Notification
{
    public function via(object $notifiable): array
    {
        return ['esolution-email'];
    }

    public function toEsolutionEmail(object $notifiable): EmailMessage
    {
        return (new EmailMessage())->subject('Harness notice')->html('<p>Hello</p>')->text('Hello');
    }
}
