<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use SpeedPuzzling\Web\Services\OnlineRounds\SharedAnswers;
use SpeedPuzzling\Web\Value\LoungeDay;

/**
 * The guests standing on the stage who turned their own microphone off (StageGuests::mutedAmong()) - **one answer for
 * every page of the day**, kept as long as the stage's own (OnlineStageView::TTL_SECONDS, its generation: forgotten with
 * it after every write, StageSignal - the lounge's Microphone of a guest on the stage signals it, ApiLoungeVoiceController).
 * Nobody stands = no statement. The pages leave them out of the stage's voices and say "Muted" on their tile.
 */
final readonly class StageMutedGuests
{
    private const string KEY_PREFIX = 'online_stage_muted.v1.';

    public function __construct(
        private SharedAnswers $sharedAnswers,
        private StageGuests $stageGuests,
    ) {
    }

    /**
     * @param list<string> $standing participant ids on the stage now (the stage answer's `guests`)
     * @return list<string> those of them muted, lower case
     */
    public function among(LoungeDay $day, array $standing): array
    {
        $standing = array_map(strtolower(...), $standing);

        if ($standing === []) {
            return [];
        }

        sort($standing);
        // OnlineStageView::cacheKey()'s form: its generation forgets this too
        $scopeKey = str_replace(':', '.', strtolower($day->scope));

        /** @var list<string> $muted */
        $muted = $this->sharedAnswers->get(
            self::KEY_PREFIX . $scopeKey . '.' . sha1(implode(',', $standing)),
            OnlineStageView::TTL_SECONDS,
            [OnlineStageView::GENERATION_KEY_PREFIX . $scopeKey],
            fn (): array => $this->stageGuests->mutedAmong($day, $standing),
        );

        return $muted;
    }
}
