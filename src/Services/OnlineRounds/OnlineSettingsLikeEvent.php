<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use DateTimeImmutable;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Entity\OnlineStageSettings;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Value\DuplicateDateShift;

/**
 * A new event set the way another one of the same organisation is ("An online evening", creation-wizard.md): what an
 * organiser chose once for their online events is not asked, and not lost, the next time. The new event's rounds use
 * online timing already; the camera mode they were given stays.
 *
 * Per round OnlineRound::takeSettingsOf(), from the other event's round of the same kind (the second pairs' round from its
 * second one; more rounds than it had, from its last of the kind; a kind it had not, from its last round). For the event: the
 * door, when the lounge opens and the switches of the stage - what nobody ever chose there keeps the preset of a new event
 * (OnlineRoundSetUp::presetEvent()). Never what belongs to one evening: a link, a stream, slides, a lounge closed by hand.
 */
readonly final class OnlineSettingsLikeEvent
{
    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineStageSettingsRepository $onlineStageSettingsRepository,
    ) {
    }

    public function apply(Competition $source, Competition $new, null|Player $by, DateTimeImmutable $now): void
    {
        $organization = $source->organization ?? $source->series?->organization;
        $ownOrganization = $new->organization ?? $new->series?->organization;

        if ($organization === null || $ownOrganization === null || $organization->id->equals($ownOrganization->id) === false) {
            throw new InvalidArgumentException('Settings are taken over from an event of the same organisation only.');
        }

        $sourceRounds = $this->onlineRoundRepository->ofCompetition($source->id->toString());
        $ofKind = [];

        foreach ($sourceRounds as $sourceRound) {
            $ofKind[$sourceRound->round->category->value][] = $sourceRound;
        }

        $seen = [];

        foreach ($this->onlineRoundRepository->ofCompetition($new->id->toString()) as $onlineRound) {
            $kind = $onlineRound->round->category->value;
            $number = $seen[$kind] ?? 0;
            $seen[$kind] = $number + 1;
            $like = $ofKind[$kind][$number] ?? array_last($ofKind[$kind] ?? $sourceRounds);

            if ($like !== null) {
                $onlineRound->takeSettingsOf($like, DuplicateDateShift::between(self::day($like), self::day($onlineRound)), $now);
            }
        }

        $new->changeOnlineDoor($source->onlineDoor());

        if ($source->onlineLoungeOpens !== null) {
            $new->changeLoungeOpens($source->onlineLoungeOpens);
        }

        $stage = $this->onlineStageSettingsRepository->ofCompetition($source->id->toString());

        if ($stage !== null) {
            $own = $this->onlineStageSettingsRepository->ofCompetition($new->id->toString()) ?? new OnlineStageSettings(Uuid::uuid7(), $new, $now);
            $own->change($stage->switches(), $by, $now);
            $this->onlineStageSettingsRepository->save($own);
        }
    }

    /**
     * The round's day where it takes place
     */
    private static function day(OnlineRound $onlineRound): DateTimeImmutable
    {
        return $onlineRound->round->startsAt->setTimezone(new \DateTimeZone($onlineRound->round->displayTimezone()));
    }
}
