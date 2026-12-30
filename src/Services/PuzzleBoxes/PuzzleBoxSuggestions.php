<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleBoxes;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleBoxSuggestion;
use SpeedPuzzling\Web\Entity\PuzzleBoxSuggestionVoice;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Query\GetCurrentPuzzleIds;
use SpeedPuzzling\Web\Repository\ModerationEscalationRepository;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxSuggestionRepository;
use SpeedPuzzling\Web\Services\ModerationEscalationGuard;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\MergeRequestPuzzles;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionSource;

/**
 * One card per box: what is suggested about puzzles that are on a card already joins that card, and two cards that turn
 * out to share a puzzle become one.
 */
readonly final class PuzzleBoxSuggestions
{
    public function __construct(
        private PuzzleBoxSuggestionRepository $repository,
        private GetCurrentPuzzleIds $getCurrentPuzzleIds,
        private ModerationEscalationRepository $moderationEscalationRepository,
        private ModerationEscalationGuard $moderationEscalationGuard,
        private ClockInterface $clock,
        private NotificationRepository $notificationRepository,
    ) {
    }

    /**
     * Everybody with a voice on the card hears its answer once, except whoever decided it. "Left out of another box" is the
     * voice of the moderator who made that box, not of somebody who suggested anything.
     *
     * @param null|Player $by Null = closed by itself
     * @param null|Player $toldAlready Hears it as the answer to a report of their own
     */
    public function tellWhoSuggested(PuzzleBoxSuggestion $suggestion, NotificationType $type, null|Player $by = null, null|Player $toldAlready = null): void
    {
        $told = [$by?->id->toString(), $toldAlready?->id->toString()];

        foreach ($this->repository->voicesOf($suggestion) as $voice) {
            if ($voice->player === null || $voice->source === PuzzleBoxSuggestionSource::LeftOut || in_array($voice->player->id->toString(), $told, true)) {
                continue;
            }

            $told[] = $voice->player->id->toString();
            $this->notificationRepository->save(new Notification(
                id: Uuid::uuid7(),
                player: $voice->player,
                type: $type,
                notifiedAt: $this->clock->now(),
                targetBoxSuggestion: $suggestion,
            ));
        }
    }

    /**
     * @param list<string> $puzzleIds
     * @param null|list<PuzzleBoxSuggestion> $pending Null = read them; the nightly job hands over the ones it has
     */
    public function suggest(array $puzzleIds, PuzzleBoxSuggestionSource $source, null|Player $player = null, null|array $pending = null): PuzzleBoxSuggestion
    {
        $puzzleIds = array_values(array_unique(array_map(strtolower(...), $puzzleIds)));
        $now = $this->clock->now();
        $cards = $this->sharingAPuzzle($puzzleIds, $pending ?? $this->repository->pending());
        $card = $cards[0] ?? null;

        if ($card === null) {
            $card = new PuzzleBoxSuggestion(Uuid::uuid7(), $now, $puzzleIds);
            $this->repository->save($card);
            $this->repository->saveVoice(new PuzzleBoxSuggestionVoice(Uuid::uuid7(), $card, $source, $player, $now));

            return $card;
        }

        $card->addPuzzles($puzzleIds);
        $voices = $this->repository->voicesOf($card);

        foreach (array_slice($cards, 1) as $other) {
            $card->addPuzzles($other->puzzleIds);
            $other->close($now);

            foreach ($this->repository->voicesOf($other) as $voice) {
                if (self::isAmong($voices, $voice->source, $voice->player)) {
                    continue;
                }

                $voice->moveTo($card);
                $voices[] = $voice;
            }
        }

        if (self::isAmong($voices, $source, $player) === false) {
            $this->repository->saveVoice(new PuzzleBoxSuggestionVoice(Uuid::uuid7(), $card, $source, $player, $now));
        }

        return $card;
    }

    /**
     * The puzzles of a card as they are now - one merged meanwhile is the puzzle it was merged into.
     *
     * @return list<string>
     */
    public function currentPuzzleIds(PuzzleBoxSuggestion $suggestion): array
    {
        return MergeRequestPuzzles::resolve($suggestion->puzzleIds, $this->getCurrentPuzzleIds->of($suggestion->puzzleIds))->currentIds();
    }

    /**
     * Which of these puzzles somebody said come in one box with one of the others - a card waits for that already.
     *
     * @param list<string> $puzzleIds Lower case
     * @param list<string> $others Lower case
     * @return list<string>
     */
    public function waitingTogether(array $puzzleIds, array $others): array
    {
        if ($puzzleIds === []) {
            return [];
        }

        $waiting = [];

        foreach ($this->sharingAPuzzle($puzzleIds, $this->repository->pending()) as $card) {
            $onCard = $this->currentPuzzleIds($card);

            if (array_intersect($onCard, $others) !== []) {
                $waiting = [...$waiting, ...array_intersect($puzzleIds, $onCard)];
            }
        }

        return array_values(array_unique($waiting));
    }

    /**
     * Two puzzles of a card that waits for the team do not come into one box behind its back.
     *
     * @param list<string> $inBox The puzzles of the box as it will be
     * @param list<string> $added Those of them that are new in it
     *
     * @throws ModerationItemWithTheTeam
     */
    public function assertNotWithTheTeam(array $inBox, array $added, Player $moderator): void
    {
        if ($added === [] || $moderator->isAdmin) {
            return;
        }

        foreach ($this->sharingAPuzzle($added, $this->repository->pending()) as $card) {
            if (count(array_intersect($this->currentPuzzleIds($card), $inBox)) >= 2) {
                $this->moderationEscalationGuard->assertDecidable(EscalationSubject::PuzzleBox, $card->id->toString(), $moderator);
            }
        }
    }

    /**
     * The card that is with the team first (a moderator waits for its answer), then the oldest.
     *
     * @param list<string> $puzzleIds
     * @param list<PuzzleBoxSuggestion> $pending
     * @return list<PuzzleBoxSuggestion>
     */
    private function sharingAPuzzle(array $puzzleIds, array $pending): array
    {
        $current = $this->getCurrentPuzzleIds->of(array_merge([], ...array_map(static fn (PuzzleBoxSuggestion $card): array => $card->puzzleIds, $pending)));
        $withTheTeam = [];
        $others = [];

        foreach ($pending as $card) {
            if ($card->isPending() === false || array_intersect($puzzleIds, MergeRequestPuzzles::resolve($card->puzzleIds, $current)->currentIds()) === []) {
                continue;
            }

            if ($this->moderationEscalationRepository->findOpen(EscalationSubject::PuzzleBox, $card->id->toString()) !== null) {
                $withTheTeam[] = $card;
            } else {
                $others[] = $card;
            }
        }

        return [...$withTheTeam, ...$others];
    }

    /**
     * @param list<PuzzleBoxSuggestionVoice> $voices
     */
    private static function isAmong(array $voices, PuzzleBoxSuggestionSource $source, null|Player $player): bool
    {
        return array_any($voices, static fn (PuzzleBoxSuggestionVoice $voice): bool => $voice->isFrom($source, $player));
    }
}
