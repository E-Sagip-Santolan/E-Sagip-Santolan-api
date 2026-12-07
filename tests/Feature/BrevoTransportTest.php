<?php

namespace Tests\Feature;

use App\Mail\EmailVerificationCodeMail;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class BrevoTransportTest extends TestCase
{
    public function test_brevo_mailer_sends_transactional_email_over_https(): void
    {
        config([
            'services.brevo.api_key' => 'test-brevo-key-placeholder',
            'mail.from.address' => 'sender@example.com',
            'mail.from.name' => 'E-Sagip',
        ]);
        Mail::purge('brevo');

        Http::fake([
            'api.brevo.com/v3/smtp/email' => Http::response(['messageId' => '<msg-123@brevo>'], 201),
        ]);

        $user = User::factory()->make([
            'name' => 'Juan Dela Cruz',
            'email' => 'juan@example.com',
        ]);

        Mail::mailer('brevo')
            ->to($user->email)
            ->send(new EmailVerificationCodeMail($user, '482910', 15));

        Http::assertSent(function (HttpClientRequest $request): bool {
            $data = $request->data();

            return $request->url() === 'https://api.brevo.com/v3/smtp/email'
                && $request->hasHeader('api-key', 'test-brevo-key-placeholder')
                && ($data['sender']['email'] ?? null) === 'sender@example.com'
                && ($data['to'][0]['email'] ?? null) === 'juan@example.com'
                && ($data['subject'] ?? null) === 'E-Sagip Email Verification Code'
                && str_contains((string) ($data['htmlContent'] ?? ''), '482910');
        });
    }

    public function test_brevo_mailer_fails_closed_when_api_key_is_missing(): void
    {
        config(['services.brevo.api_key' => '']);
        Mail::purge('brevo');
        Http::fake();

        $user = User::factory()->make([
            'name' => 'Juan Dela Cruz',
            'email' => 'juan@example.com',
        ]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Brevo API key is not configured.');

        try {
            Mail::mailer('brevo')
                ->to($user->email)
                ->send(new EmailVerificationCodeMail($user, '482910', 15));
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_brevo_mailer_throws_transport_exception_on_api_failure_without_leaking_key(): void
    {
        $secretPlaceholder = 'super-secret-brevo-key-placeholder';
        config([
            'services.brevo.api_key' => $secretPlaceholder,
            'mail.from.address' => 'sender@example.com',
            'mail.from.name' => 'E-Sagip',
        ]);
        Mail::purge('brevo');

        Http::fake([
            'api.brevo.com/v3/smtp/email' => Http::response(['message' => 'Unauthorized'], 401),
        ]);

        $user = User::factory()->make([
            'name' => 'Juan Dela Cruz',
            'email' => 'juan@example.com',
        ]);

        try {
            Mail::mailer('brevo')
                ->to($user->email)
                ->send(new EmailVerificationCodeMail($user, '482910', 15));

            $this->fail('Expected TransportException was not thrown.');
        } catch (TransportException $e) {
            $this->assertSame('Brevo mail request failed with status 401.', $e->getMessage());
            $this->assertStringNotContainsString($secretPlaceholder, $e->getMessage());
        }
    }
}
