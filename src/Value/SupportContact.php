<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The one public support address (Jan 2026-12-02): the Help and support page (`contact` route, also the stores' support
 * URL), the legal texts, the e-mails' contact lines, the store listings, and the recipient of the "Report" e-mails.
 * Personal addresses are never shown publicly.
 */
final class SupportContact
{
    public const string EMAIL = 'support@myspeedpuzzling.com';
}
