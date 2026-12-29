<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who refused an e-mail, in a word people know: "Gmail says this address does not exist". A domain we have no name for
 * speaks for itself ("example.com says …").
 */
final readonly class MailProviderName
{
    private const array NAMES = [
        'icloud.com' => 'iCloud',
        'me.com' => 'iCloud',
        'mac.com' => 'iCloud',
        'aol.com' => 'AOL',
        'web.de' => 'WEB.DE',
        't-online.de' => 'T-Online',
        'orange.fr' => 'Orange',
        'wanadoo.fr' => 'Orange',
        'proton.me' => 'Proton Mail',
        'protonmail.com' => 'Proton Mail',
    ];

    public static function of(string $email): string
    {
        $domain = strtolower(trim(substr($email, (int) strrpos($email, '@') + 1)));

        return WebmailProvider::fromEmail($email)->name
            ?? self::NAMES[$domain]
            ?? (preg_match('/^gmx\.(?:net|com|de|at|ch|eu|org)$/', $domain) === 1 ? 'GMX' : $domain);
    }
}
