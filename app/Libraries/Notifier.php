<?php

namespace App\Libraries;

/**
 * Operator e-mails (game results, low house funds), sent by the settle cron. Recipient from .env NOTIFY_EMAIL (unset =
 * off), SMTP from CodeIgniter's email.* settings. NOTIFY_OUTBOX=<file> appends the mails to that file instead of
 * sending them (local development, tests).
 */
final class Notifier
{
    public static function enabled(): bool
    {
        return (bool) env('NOTIFY_EMAIL');
    }

    /** Sends a plain-text mail; false (logged) on failure, so the caller retries on its next run. */
    public static function send(string $subject, string $body): bool
    {
        if ($outbox = env('NOTIFY_OUTBOX')) {
            return file_put_contents($outbox, "To: " . env('NOTIFY_EMAIL') . "\nSubject: $subject\n\n$body\n---\n", FILE_APPEND | LOCK_EX) !== false;
        }
        $email = service('email');
        $email->setTo(env('NOTIFY_EMAIL'));
        $email->setSubject($subject);
        $email->setMailType('text');
        $email->setMessage($body);
        if ($email->send(false)) return true;
        log_message('error', 'ergoflip notify: mail not sent: {debug}', ['debug' => $email->printDebugger(['headers'])]);
        return false;
    }

    public static function explorer(string $kind, string $id): string
    {
        return House::network() === 'testnet' ? "https://testnet.ergoplatform.com/en/$kind/$id" : "https://ergexplorer.com/$kind/$id";
    }
}
