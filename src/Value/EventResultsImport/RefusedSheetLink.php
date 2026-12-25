<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\EventResultsImport;

use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * The link of a refused "Change sheet", kept in the session until the import page is shown again: its form opens with
 * the link, so nothing has to be pasted twice. Never a flash - the layout prints every flash as a message, on any page.
 */
readonly final class RefusedSheetLink
{
    private const string SESSION_KEY = 'results_import_refused_sheet_link';

    private const int LONGEST_LINK = 2000;

    public function __construct(
        public string $link,
        // Translation key of what is wrong with the link; null = the link was not the reason
        public null|string $reason,
    ) {
    }

    public function keep(SessionInterface $session, string $sourceId): void
    {
        $session->set(self::SESSION_KEY, [
            'source' => $sourceId,
            'link' => mb_substr($this->link, 0, self::LONGEST_LINK),
            'reason' => $this->reason,
        ]);
    }

    /**
     * Read once: it is gone from the session afterwards, also when it belongs to another source.
     */
    public static function take(SessionInterface $session, string $sourceId): null|self
    {
        $kept = $session->remove(self::SESSION_KEY);

        if (!is_array($kept) || ($kept['source'] ?? null) !== $sourceId || !is_string($kept['link'] ?? null)) {
            return null;
        }

        return new self($kept['link'], is_string($kept['reason'] ?? null) ? $kept['reason'] : null);
    }
}
