<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where a /get-app link stands (`?from=`). A closed list: it becomes the campaign name in both stores and a row on the
 * admin page, so nobody else's text gets there. A new place to put the link = a new case.
 */
enum AppLinkSource: string
{
    case Footer = 'footer';
    case Menu = 'menu';
    case AppPage = 'app_page';
    case Newsletter = 'newsletter';
    case Email = 'email';
    case Instagram = 'instagram';
    case Facebook = 'facebook';
    case Discord = 'discord';
    case Event = 'event';
    case Qr = 'qr';
    case Other = 'other';

    public static function fromQuery(mixed $value): self
    {
        return is_string($value) ? self::tryFrom($value) ?? self::Other : self::Other;
    }
}
