<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\CompetitionToolkit;

use SpeedPuzzling\Web\Results\CopiedCompetitionDisplay;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What to check in a display copied from another event, in the reader's language - plain text above its editor.
 */
readonly final class CopiedDisplayNotice
{
    private const int TEXTS = 3;
    private const int TEXT_LENGTH = 60;

    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param string $added the first sentence: that it was added, or which event it is at now
     */
    public function text(CopiedCompetitionDisplay $copied, string $added): string
    {
        $lines = [$added];

        if ($copied->typedTexts !== []) {
            $quoted = array_map(
                fn (string $text): string => $this->translator->trans('competition_display.from_event.check.quoted', [
                    '%text%' => mb_strlen($text) > self::TEXT_LENGTH ? mb_rtrim(mb_substr($text, 0, self::TEXT_LENGTH - 1)) . '…' : $text,
                ]),
                array_slice($copied->typedTexts, 0, self::TEXTS),
            );
            $more = count($copied->typedTexts) - count($quoted);
            $texts = implode(', ', $quoted) . ($more > 0 ? ' ' . $this->translator->trans('competition_display.from_event.check.more', ['%count%' => $more]) : '');

            $lines[] = $this->translator->trans('competition_display.from_event.check.texts', ['%texts%' => $texts, '%count%' => count($copied->typedTexts)]);
        }

        foreach (
            [
            'qr' => $copied->hasOwnQrAddress,
            'round' => $copied->roundLeftBehind,
            'division' => $copied->divisionMissing,
            'results' => $copied->liveResultsOff,
            'pictures' => $copied->picturesMissing,
            ] as $key => $applies
        ) {
            if ($applies) {
                $lines[] = $this->translator->trans('competition_display.from_event.check.' . $key);
            }
        }

        return implode(' ', $lines);
    }
}
