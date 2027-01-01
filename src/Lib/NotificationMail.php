<?php
declare(strict_types=1);

namespace App\Lib;

use Cake\Mailer\Mailer;
use RuntimeException;
use Throwable;

/**
 * Validate the same CakePHP profile for notifications, test messages and the read-only installation check.
 */
final class NotificationMail
{
    /**
     * Build the mailer without connecting. Return only safe configuration errors to the console.
     */
    public static function create(): Mailer
    {
        $from = Mailer::getConfig('default')['from'] ?? null;
        if (is_array($from) && count($from) > 1) {
            throw new RuntimeException('Email.default.from vsebuje več naslovov. Nastavite enega pošiljatelja.');
        }
        $address = is_array($from) ? array_key_first($from) : $from;
        if (is_int($address)) {
            $address = $from[$address];
        }
        if (
            !is_string($address) || !filter_var($address, FILTER_VALIDATE_EMAIL) ||
            str_ends_with(strtolower($address), '.invalid') || str_ends_with(strtolower($address), '@example.com')
        ) {
            throw new RuntimeException('V Email.default.from nastavite veljaven naslov pošiljatelja.');
        }

        try {
            $mailer = new Mailer('default');
            $mailer->getTransport();
        } catch (Throwable $e) {
            throw new RuntimeException(
                'Preverite Email.default.transport in EmailTransport.default (' . $e::class . ').',
            );
        }

        // Use the configured From address as the SMTP envelope sender.
        return $mailer->setReturnPath($address)->setEmailFormat('text');
    }
}
