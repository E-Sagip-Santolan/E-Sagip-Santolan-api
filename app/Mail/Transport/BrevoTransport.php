<?php

namespace App\Mail\Transport;

use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\MessageConverter;

class BrevoTransport extends AbstractTransport
{
    private const ENDPOINT = 'https://api.brevo.com/v3/smtp/email';

    public function __construct(
        private readonly string $apiKey,
    ) {
        parent::__construct();
    }

    /**
     * Send an email over HTTPS via Brevo's transactional API (avoids blocked SMTP ports).
     */
    protected function doSend(SentMessage $message): void
    {
        $apiKey = trim($this->apiKey);

        if ($apiKey === '') {
            throw new TransportException('Brevo API key is not configured.');
        }

        $email = MessageConverter::toEmail($message->getOriginalMessage());
        $from = $email->getFrom()[0] ?? new Address(
            (string) config('mail.from.address', 'hello@example.com'),
            (string) config('mail.from.name', 'E-Sagip'),
        );

        $payload = [
            'sender' => $this->formatAddress($from),
            'to' => array_map($this->formatAddress(...), $email->getTo()),
            'subject' => (string) $email->getSubject(),
        ];

        $html = $email->getHtmlBody();
        if (is_string($html) && $html !== '') {
            $payload['htmlContent'] = $html;
        }

        $text = $email->getTextBody();
        if (is_string($text) && $text !== '') {
            $payload['textContent'] = $text;
        }

        $response = Http::acceptJson()
            ->timeout(10)
            ->withHeaders([
                'api-key' => $apiKey,
            ])
            ->post(self::ENDPOINT, $payload);

        if (! $response->successful()) {
            throw new TransportException(
                sprintf('Brevo mail request failed with status %d.', $response->status())
            );
        }
    }

    /**
     * Format a MIME Address into Brevo's {email, name?} object shape.
     *
     * @return array{email: string, name?: string}
     */
    private function formatAddress(Address $address): array
    {
        $entry = ['email' => $address->getAddress()];
        $name = trim($address->getName());

        if ($name !== '') {
            $entry['name'] = $name;
        }

        return $entry;
    }

    public function __toString(): string
    {
        return 'brevo';
    }
}
