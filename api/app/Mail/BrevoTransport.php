<?php

namespace App\Mail;

use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Sends mail through the Brevo transactional API over HTTPS.
 *
 * The local network blocks outbound SMTP ports, so the smtp transport cannot
 * reach smtp-relay.brevo.com. HTTPS works, and this transport uses it.
 */
final class BrevoTransport extends AbstractTransport
{
    public function __construct(
        private string $apiKey,
        private string $endpoint = 'https://api.brevo.com/v3/smtp/email',
        private int $timeout = 20,
    ) {
        parent::__construct();
    }

    public function __toString(): string
    {
        return 'brevo+https://api.brevo.com';
    }

    protected function doSend(SentMessage $message): void
    {
        if ($this->apiKey === '') {
            throw new TransportException('The BREVO_API_KEY value is empty. Set it in api/.env.');
        }

        $email = $message->getOriginalMessage();
        if (! $email instanceof Email) {
            throw new TransportException('The Brevo transport only sends Email messages.');
        }

        $sender = $email->getFrom()[0] ?? $message->getEnvelope()->getSender();
        if (! $sender instanceof Address) {
            throw new TransportException('The message has no From address.');
        }

        $text = trim((string) $email->getTextBody());
        $html = trim((string) $email->getHtmlBody());

        $payload = [
            'sender' => ['email' => $sender->getAddress(), 'name' => $sender->getName() ?: $sender->getAddress()],
            'to' => array_map(
                fn (Address $recipient): array => ['email' => $recipient->getAddress(), 'name' => $recipient->getName() ?: $recipient->getAddress()],
                $message->getEnvelope()->getRecipients(),
            ),
            'subject' => $email->getSubject() ?? '(no subject)',
            'htmlContent' => $html !== '' ? $html : nl2br(e($text), false),
            'textContent' => $text !== '' ? $text : strip_tags($html),
        ];

        try {
            $response = Http::withHeaders(['api-key' => $this->apiKey, 'accept' => 'application/json'])
                ->timeout($this->timeout)
                ->post($this->endpoint, $payload);
        } catch (\Throwable $error) {
            throw new TransportException('Cannot reach the Brevo API: '.$error->getMessage(), 0, $error);
        }

        if (! $response->successful()) {
            throw new TransportException('The Brevo API rejected the message: '.$response->body());
        }

        $message->setMessageId($response->json('messageId'));
    }
}
