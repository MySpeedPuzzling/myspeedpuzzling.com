<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveCard;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetLockScreenSettings;
use SpeedPuzzling\Web\Query\GetPlayerBestSoloTimes;
use SpeedPuzzling\Web\Results\LockScreenSettings;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Results\StopwatchCardFacts;
use SpeedPuzzling\Web\Results\StopwatchCardWords;
use SpeedPuzzling\Web\Query\GetStopwatchPeople;
use SpeedPuzzling\Web\Results\StopwatchDetail;
use SpeedPuzzling\Web\Results\StopwatchPageCard;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\LiveCard;
use SpeedPuzzling\Web\Value\LiveCardEvent;
use SpeedPuzzling\Web\Value\LiveCardPush;
use SpeedPuzzling\Web\Value\LiveCardRevision;
use SpeedPuzzling\Web\Value\LiveCardSide;
use SpeedPuzzling\Web\Value\LockScreenSwitch;
use SpeedPuzzling\Web\Value\StopwatchCardId;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What the card of a stopwatch on the phone's lock screen may say (docs/features/mobile-apps/lock-screen.md). The page puts the
 * card together (assets/live_card.js), for a push StopwatchCardComposer does; the apps only draw it.
 *
 * The lock screen is read by whoever holds the phone: a puzzle a competition still keeps secret is never named there and has no
 * best time, not even for its organisers who see it on the page. The best time is the player's own best solo time that counts
 * (GetPlayerBestSoloTimes) - a result hidden until later is not among them before its release.
 */
readonly final class StopwatchCards
{
    public function __construct(
        private SecretPuzzleAccess $secretPuzzleAccess,
        private GetPlayerBestSoloTimes $getPlayerBestSoloTimes,
        private GetLockScreenSettings $getLockScreenSettings,
        private StopwatchCardAccess $stopwatchCardAccess,
        private GetStopwatchPeople $getStopwatchPeople,
        private UrlGeneratorInterface $urlGenerator,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array<StopwatchDetail> $stopwatches the player's, the page's own among them
     * @param null|PuzzleOverview $puzzle the page's: a stopwatch started here is on it
     * @param bool $isSoloTime whether that one's time is the player's alone
     */
    public function forPage(string $playerId, array $stopwatches, null|PuzzleOverview $puzzle, bool $isSoloTime = true): StopwatchPageCard
    {
        $settings = $this->getLockScreenSettings->ofPlayer($playerId);
        $now = (int) $this->clock->now()->format('Uv');

        if ($settings->isOn(LockScreenSwitch::Stopwatch) === false) {
            return new StopwatchPageCard(false, ['' => $this->facts(null, null, null, null, null)], $now);
        }

        $withoutCard = array_filter($stopwatches, fn (StopwatchDetail $stopwatch): bool => $this->stopwatchCardAccess->mayHaveCard($stopwatch) === false);

        return new StopwatchPageCard(
            true,
            $this->factsOf($playerId, $stopwatches, $puzzle, $settings, isSoloTime: $isSoloTime),
            $now,
            array_values(array_unique(array_map(static fn (StopwatchDetail $stopwatch): string => $stopwatch->stopwatchId, $withoutCard))),
        );
    }

    /**
     * What a push says about a stopwatch on this player's phone, in their language and by the rules of this moment: a puzzle that
     * became secret, a switch turned off or a stopwatch that is over since is in it.
     *
     * @param int $revision of the change the push is about
     * @return null|LiveCardPush null: it changed again since, so this push is old
     */
    public function push(string $stopwatchId, string $playerId, null|string $locale, int $revision, bool $isOver): null|LiveCardPush
    {
        $locale = in_array($locale, PushComposer::LOCALES, true) ? $locale : 'en';
        $stopwatch = $this->stopwatchCardAccess->openStopwatch($stopwatchId, $playerId);

        if ($stopwatch === null) {
            return new LiveCardPush(LiveCardEvent::End, $this->cardOfNothing($stopwatchId, $revision, $locale));
        }

        $isRunning = $stopwatch->status === StopwatchStatus::Running;

        if (LiveCardRevision::ofStopwatch($stopwatch->lapCount, $isRunning) > $revision) {
            return null;
        }

        $settings = $this->getLockScreenSettings->ofPlayer($playerId);

        if ($settings->isOn(LockScreenSwitch::Stopwatch) === false) {
            return new LiveCardPush(LiveCardEvent::End, $this->cardOfNothing($stopwatchId, $revision, $locale));
        }

        $facts = $this->factsOf($playerId, [$stopwatch], null, $settings, $locale)[$stopwatch->stopwatchId];

        $card = StopwatchCardComposer::compose(
            stopwatchId: $stopwatch->stopwatchId,
            laps: $stopwatch->lapCount,
            totalMs: $stopwatch->totalMilliseconds,
            lastStartAtMs: $isRunning ? (int) $stopwatch->lastStart->format('Uv') : null,
            stoppedAtMs: $facts->stoppedAtMs,
            facts: $facts,
            words: $this->words($locale),
            path: $this->path($stopwatchId, $locale),
        );

        $isGone = $card->goneAtMs !== null && $card->goneAtMs <= (int) $this->clock->now()->format('Uv');

        return new LiveCardPush($isOver || $isGone ? LiveCardEvent::End : LiveCardEvent::Update, $card);
    }

    /**
     * Apple wants a last state with every end, also of a stopwatch that is not there any more
     */
    private function cardOfNothing(string $stopwatchId, int $revision, string $locale): LiveCard
    {
        $title = $this->translator->trans('stopwatch.title', locale: $locale);
        $words = $this->words($locale);

        return new LiveCard(
            id: StopwatchCardId::of($stopwatchId),
            kind: LiveCard::STOPWATCH,
            rev: $revision,
            title: $title,
            left: LiveCardSide::text($words->stopped, ''),
            right: null,
            progressFromMs: null,
            progressToMs: null,
            button: $words->open,
            action: 'open',
            path: $this->path($stopwatchId, $locale),
            lineTitle: $title,
            lineText: $words->stopped,
            goneAtMs: (int) $this->clock->now()->format('Uv'),
        );
    }

    private function path(string $stopwatchId, string $locale): string
    {
        return $this->urlGenerator->generate('stopwatch', ['stopwatchId' => $stopwatchId, '_locale' => $locale]);
    }

    /**
     * @param array<StopwatchDetail> $stopwatches
     * @return non-empty-array<string, StopwatchCardFacts> by the stopwatch's id, '' = one that is started on $puzzle
     */
    private function factsOf(string $playerId, array $stopwatches, null|PuzzleOverview $puzzle, LockScreenSettings $settings, null|string $locale = null, bool $isSoloTime = true): array
    {
        $puzzleIds = array_filter(array_map(static fn (StopwatchDetail $stopwatch): null|string => $stopwatch->puzzleId, $stopwatches));
        $puzzleIds[] = $puzzle?->puzzleId;
        $puzzleIds = array_values(array_unique(array_filter($puzzleIds)));

        $secret = $this->secretPuzzleAccess->pendingRevealAmong($puzzleIds);
        $open = array_values(array_filter($puzzleIds, static fn (string $puzzleId): bool => isset($secret[$puzzleId]) === false));
        $best = $settings->isOn(LockScreenSwitch::BestTime) ? $this->getPlayerBestSoloTimes->forPuzzles($playerId, $open) : [];
        // The best time is a solo time: nothing to beat for several people with one result
        $people = $best === [] ? [] : $this->getStopwatchPeople->ofStopwatches(array_values(array_map(static fn (StopwatchDetail $stopwatch): string => $stopwatch->stopwatchId, $stopwatches)));
        $isOpen = static fn (null|string $puzzleId): bool => $puzzleId !== null && isset($secret[$puzzleId]) === false;

        $facts = [
            '' => $puzzle !== null && $isOpen($puzzle->puzzleId)
                ? $this->facts(null, $puzzle->puzzleName, $puzzle->piecesCount, $isSoloTime ? $best[$puzzle->puzzleId] ?? null : null, null, $locale)
                : $this->facts(null, null, null, null, null, $locale),
        ];

        foreach ($stopwatches as $stopwatch) {
            $isNamed = $isOpen($stopwatch->puzzleId);

            $facts[$stopwatch->stopwatchId] = $this->facts(
                $stopwatch->name,
                $isNamed ? $stopwatch->puzzleName : null,
                $isNamed ? $stopwatch->puzzlePiecesCount : null,
                $isNamed && $stopwatch->puzzleId !== null && $stopwatch->isSoloTime(hasPeople: isset($people[$stopwatch->stopwatchId])) ? $best[$stopwatch->puzzleId] ?? null : null,
                $stopwatch->status === StopwatchStatus::Paused && $stopwatch->lastEnd !== null ? (int) $stopwatch->lastEnd->format('Uv') : null,
                $locale,
            );
        }

        return $facts;
    }

    public function words(null|string $locale = null): StopwatchCardWords
    {
        $time = ['%time%' => '%time%'];

        return new StopwatchCardWords(
            running: $this->translator->trans('stopwatch.card.running', locale: $locale),
            stopped: $this->translator->trans('stopwatch.card.stopped', locale: $locale),
            stoppedLine: $this->translator->trans('stopwatch.card.stopped_line', $time, locale: $locale),
            best: $this->translator->trans('stopwatch.card.best', locale: $locale),
            bestLine: $this->translator->trans('stopwatch.card.best_line', $time, locale: $locale),
            open: $this->translator->trans('stopwatch.card.open', locale: $locale),
            continue: $this->translator->trans('stopwatch.continue', locale: $locale),
        );
    }

    private function facts(null|string $name, null|string $puzzleName, null|int $pieces, null|int $bestSeconds, null|int $stoppedAtMs, null|string $locale = null): StopwatchCardFacts
    {
        $shortTitle = $puzzleName ?? $this->translator->trans('stopwatch.title', locale: $locale);

        return new StopwatchCardFacts(
            name: $name,
            title: $puzzleName !== null && $pieces !== null
                ? $shortTitle . ', ' . $this->translator->trans('result_page.pieces', ['%count%' => $pieces], locale: $locale)
                : $shortTitle,
            shortTitle: $shortTitle,
            bestSeconds: $bestSeconds,
            stoppedAtMs: $stoppedAtMs,
        );
    }
}
