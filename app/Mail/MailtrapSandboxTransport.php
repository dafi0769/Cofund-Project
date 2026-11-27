<?php

namespace App\Mail;

use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class MailtrapSandboxTransport extends AbstractTransport
{
    public function __construct(
        private readonly string $apiToken,
        private readonly string $inboxId,
    ) {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $email = $message->getOriginalMessage();

        if (! $email instanceof Email) {
            throw new \LogicException('Mailtrap Sandbox transport only supports email messages.');
        }

        $from = $email->getFrom()[0] ?? null;

        if (! $from instanceof Address || $email->getTo() === []) {
            throw new \LogicException('Email requires a sender and at least one recipient.');
        }

        $html = $this->bodyToString($email->getHtmlBody());
        $text = $this->bodyToString($email->getTextBody());

        if ($text === '' && $html !== '') {
            $text = trim(strip_tags($html));
        }

        $payload = [
            'from' => $this->formatAddress($from),
            'to' => array_map(fn (Address $address) => $this->formatAddress($address), $email->getTo()),
            'subject' => $email->getSubject() ?? '(no subject)',
            'text' => $text,
        ];

        if ($html !== '') {
            $payload['html'] = $html;
        }

        Http::timeout(20)
            ->withHeaders(['Api-Token' => $this->apiToken])
            ->post("https://sandbox.api.mailtrap.io/api/send/{$this->inboxId}", $payload)
            ->throw();
    }

    public function __toString(): string
    {
        return 'mailtrap+api';
    }

    private function formatAddress(Address $address): array
    {
        $formatted = ['email' => $address->getAddress()];

        if ($address->getName() !== '') {
            $formatted['name'] = $address->getName();
        }

        return $formatted;
    }

    private function bodyToString(mixed $body): string
    {
        if (is_string($body)) {
            return $body;
        }

        if (is_resource($body)) {
            $contents = stream_get_contents($body);

            return $contents === false ? '' : $contents;
        }

        return '';
    }
}
