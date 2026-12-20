<?php

namespace App\Support;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Drops recipients whose address is on a domain listed in MAIL_SKIP_DOMAINS.
 *
 * The demo data is thousands of accounts on made-up domains (odcat.com,
 * odcat-dataset.test, ...). With real SMTP switched on, every approval, alert
 * and sweep would email them: the sending inbox fills with bounces, a domain
 * that turns out to be real gets mail meant for nobody, and Gmail's ~500 a day
 * cap is spent on mail nobody can read, so the real ones (login codes) stop.
 *
 * A listed domain also covers its subdomains (odcat.com covers
 * dataset.odcat.com). When every recipient is skipped the message is not sent
 * at all; returning false from a MessageSending listener cancels it. Unset (the
 * default) nothing is filtered.
 */
class MailRecipientFilter
{
    public static function handle(MessageSending $event): ?bool
    {
        $skip = self::skippedDomains();
        if (!$skip || !$event->message instanceof Email) {
            return null;
        }

        $message = $event->message;
        $removed = [];

        $keep = function (array $addresses) use ($skip, &$removed): array {
            return array_values(array_filter($addresses, function (Address $address) use ($skip, &$removed) {
                if (self::isSkipped($address->getAddress(), $skip)) {
                    $removed[] = $address->getAddress();
                    return false;
                }
                return true;
            }));
        };

        $to = $keep($message->getTo());
        $cc = $keep($message->getCc());
        $bcc = $keep($message->getBcc());

        if (!$removed) {
            return null;
        }

        if (!$to && !$cc && !$bcc) {
            Log::info('Mail not sent: every recipient is on a MAIL_SKIP_DOMAINS domain', ['to' => $removed]);
            return false;
        }

        $message->to(...$to)->cc(...$cc)->bcc(...$bcc);

        return null;
    }

    /** @param array<int, string> $skip */
    public static function isSkipped(string $email, array $skip): bool
    {
        $domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));
        if ($domain === '') {
            return false;
        }

        foreach ($skip as $entry) {
            if ($domain === $entry || str_ends_with($domain, '.'.$entry)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, string> */
    private static function skippedDomains(): array
    {
        return array_values(array_filter(array_map(
            fn ($d) => strtolower(trim($d, " \t.@")),
            explode(',', (string) config('mail.skip_domains', ''))
        )));
    }
}
