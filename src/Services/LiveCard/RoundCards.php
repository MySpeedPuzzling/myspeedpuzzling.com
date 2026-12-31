<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveCard;

use DateTimeImmutable;
use DateTimeZone;
use NumberFormatter;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetRoundCard;
use SpeedPuzzling\Web\Query\OfficialEntrantsView;
use SpeedPuzzling\Web\Repository\RoundCardRepository;
use SpeedPuzzling\Web\Results\OfficialRoundEntrants;
use SpeedPuzzling\Web\Results\PublishedRoundEntry;
use SpeedPuzzling\Web\Results\RoundCardFacts;
use SpeedPuzzling\Web\Results\RoundCardPerson;
use SpeedPuzzling\Web\Services\CompetitorPageUrl;
use SpeedPuzzling\Web\Services\EventReminderWords;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Services\RoundNames;
use SpeedPuzzling\Web\Value\CompetitionTag;
use SpeedPuzzling\Web\Value\LiveCard;
use SpeedPuzzling\Web\Value\LiveCardEvent;
use SpeedPuzzling\Web\Value\LiveCardPush;
use SpeedPuzzling\Web\Value\LiveCardSide;
use SpeedPuzzling\Web\Value\RoundCardClock;
use SpeedPuzzling\Web\Value\RoundCardId;
use SpeedPuzzling\Web\Value\RoundCardNews;
use SpeedPuzzling\Web\Value\RoundCardPhase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What a competition round's card on the lock screen says to one person, in their language (docs/features/mobile-apps/lock-screen.md
 * "A round"). The lock screen is read by whoever holds the phone: the event, the round, their own table and their own result,
 * never a puzzle, a partner or anybody else, and no personal link of an online event.
 */
readonly final class RoundCards
{
    public function __construct(
        private GetRoundCard $getRoundCard,
        private RoundCardRepository $roundCardRepository,
        private OfficialEntrantsView $officialEntrantsView,
        private RoundNames $roundNames,
        private EventReminderWords $eventReminderWords,
        private CompetitorPageUrl $competitorPageUrl,
        private LiveCardPushSwitch $switch,
        private UrlGeneratorInterface $urlGenerator,
        private TranslatorInterface $translator,
        private LocaleSwitcher $localeSwitcher,
        private ClockInterface $clock,
    ) {
    }

    /**
     * "May this phone keep the card of this round?" - asked when it registers the card's token
     */
    public function mayHave(string $roundId, string $playerId): bool
    {
        return $this->switch->isOn
            && $this->roundCardRepository->findOfRound($roundId)?->isLive() === true
            && $this->getRoundCard->people($roundId, [$playerId]) !== [];
    }

    /**
     * The card an open page of theirs may show, for a phone the push did not reach
     */
    public function ofPlayer(string $playerId): null|LiveCard
    {
        $roundId = $this->switch->isOn ? $this->getRoundCard->liveRoundOf($playerId) : null;
        $card = $roundId !== null ? $this->roundCardRepository->findOfRound($roundId) : null;

        if ($roundId === null || $card === null) {
            return null;
        }

        $facts = $this->getRoundCard->facts($roundId);
        $person = $this->getRoundCard->people($roundId, [$playerId])[strtolower($playerId)] ?? null;

        return $facts !== null && $person !== null ? $this->compose($facts, $person, $this->official($facts), $card->revision) : null;
    }

    /**
     * The official places, once they are out - as a guest sees them: nobody is named on a card
     */
    public function official(RoundCardFacts $facts): null|OfficialRoundEntrants
    {
        return $facts->clock?->isPublished === true
            ? $this->officialEntrantsView->forRounds([$facts->roundId => $facts->category], null)[$facts->roundId] ?? null
            : null;
    }

    /**
     * @return null|LiveCard null: there is nothing (more) to say to them
     */
    public function compose(RoundCardFacts $facts, RoundCardPerson $person, null|OfficialRoundEntrants $official, int $revision): null|LiveCard
    {
        $clock = $facts->clock;

        if ($clock === null || $clock->isGoneAt($this->nowMs())) {
            return null;
        }

        $locale = self::locale($person);
        $round = $this->roundName($facts, $locale);
        $entry = $official !== null && $person->entry !== null ? self::entryOf($official, $person) : null;
        $seconds = match (true) {
            $clock->isPublished => $entry?->result->seconds,
            // Before that only where they see it on their competitor page, and not while the round runs
            $facts->isOnline || $facts->hasCompetitorPages === false => null,
            default => in_array($clock->phase, [RoundCardPhase::Paused, RoundCardPhase::Over], true) ? $person->resultSeconds : null,
        };

        if ($seconds !== null) {
            return $this->result($facts, $clock, $person, $seconds, $entry, $official, $revision, $locale);
        }

        return match (true) {
            // Published without a time of theirs: pieces left, or they were not there. Nothing for a lock screen
            $clock->isPublished => null,
            $clock->startsAtMs !== null => $this->waiting($facts, $clock, $clock->startsAtMs, $person, $round, $revision, $locale),
            default => $this->running($facts, $clock, $person, $round, $revision, $locale),
        };
    }

    /**
     * Apple wants a last state with every end; Android takes a card away whose time is over
     */
    public function gone(string $roundId, null|RoundCardFacts $facts, null|string $locale, int $revision): LiveCard
    {
        $locale = in_array($locale, PushComposer::LOCALES, true) ? $locale : 'en';
        $title = $facts !== null ? LiveCardText::shortened($facts->event->displayName()) : 'MySpeedPuzzling';

        return new LiveCard(
            id: RoundCardId::of($roundId),
            kind: LiveCard::ROUND,
            rev: $revision,
            title: $title,
            left: LiveCardSide::text($facts !== null ? $this->roundName($facts, $locale) : '', ''),
            right: null,
            progressFromMs: null,
            progressToMs: null,
            button: $this->word('open_round', $locale),
            action: 'open',
            path: $facts !== null ? $this->eventPath($facts, $locale) : $this->urlGenerator->generate('homepage', ['_locale' => $locale]),
            lineTitle: $title,
            lineText: '',
            goneAtMs: $this->nowMs(),
        );
    }

    /**
     * The card as it goes to a phone: $isNew = there is none of this round there
     */
    public function push(LiveCard $card, RoundCardFacts $facts, RoundCardPerson $person, RoundCardNews $news, bool $isNew): LiveCardPush
    {
        $event = $isNew ? LiveCardEvent::Start : LiveCardEvent::Update;
        $locale = self::locale($person);

        if ($news === RoundCardNews::Reminder && $facts->clock?->phase === RoundCardPhase::Waiting) {
            return new LiveCardPush(
                $event,
                $card,
                $this->translator->trans('native_app.push.title.round_soon', locale: $locale),
                $this->reminder($facts, $person, $locale),
                hasSound: $person->hearsReminders,
            );
        }

        if ($isNew) {
            // Apple wants words with every start: no sound, their reminder had it
            return new LiveCardPush($event, $card, $card->lineTitle, $this->word('round_running', $locale, ['%round%' => $this->roundName($facts, $locale)]));
        }

        return new LiveCardPush($event, $card, isUrgent: $news !== RoundCardNews::Details);
    }

    private function waiting(RoundCardFacts $facts, RoundCardClock $clock, int $startsAtMs, RoundCardPerson $person, string $round, int $revision, string $locale): LiveCard
    {
        $event = $facts->event->displayName();
        $countdown = LiveCardSide::countingDown($this->word('starts_in', $locale, ['%round%' => $round]), $startsAtMs);
        $format = $this->format($facts, $locale);
        [$lineTitle, $lineText] = $this->linesBeforeTheStart($person, $round, $format, $locale);

        return $this->card(
            $facts,
            $clock,
            $revision,
            title: $event,
            left: $person->table !== null ? LiveCardSide::text($this->word('your_table', $locale), $person->table) : $countdown,
            right: $person->table !== null ? $countdown : null,
            button: $this->word(match (true) {
                $facts->isOnline => 'get_ready',
                $person->table !== null => 'find_table',
                default => 'open_round',
            }, $locale),
            path: $this->path($facts, $person, $locale),
            lineTitle: $lineTitle,
            lineText: $lineText,
            note: $format,
        );
    }

    /**
     * Android's two lines before the start, the only place that decides them. Its title is the one large line there: the table alone
     * in it, with the event and the round below, would be `your_table` + table and event + `starts_soon`
     *
     * @return array{string, string} title, text
     */
    private function linesBeforeTheStart(RoundCardPerson $person, string $round, string $format, string $locale): array
    {
        return [
            $person->table !== null
                ? $this->word('round_with_table', $locale, ['%round%' => $round, '%table%' => $person->table])
                : $this->word('starts_soon', $locale, ['%round%' => $round]),
            $format,
        ];
    }

    private function running(RoundCardFacts $facts, RoundCardClock $clock, RoundCardPerson $person, string $round, int $revision, string $locale): LiveCard
    {
        $title = match (true) {
            $facts->isOnline => self::joined($locale, $facts->event->displayName(), $round),
            $person->table !== null => $this->word('round_at_table', $locale, ['%round%' => $round, '%table%' => $person->table]),
            default => $round,
        };
        // Only a number the site shows everybody too, and no zero: wrong at an event that writes its results down afterwards
        $counts = $facts->showsResultsNow && $facts->finished > 0 && $facts->isOnline === false ? ['%done%' => (string) $facts->finished, '%total%' => (string) $facts->entries, '%count%' => $facts->entries] : null;
        $limit = $facts->minutesLimit !== null && $facts->minutesLimit > 0 ? LiveCardText::time($facts->minutesLimit * 60) : null;
        $stands = $clock->standsAtMs !== null ? LiveCardText::time(intdiv($clock->standsAtMs, 1000)) : null;
        $isOver = $clock->phase === RoundCardPhase::Over;
        // It has to say that it stands, or it looks broken
        $paused = $stands !== null ? ($limit !== null ? $this->word('left', $locale, ['%time%' => $stands]) : $stands) : null;

        [$left, $right] = match (true) {
            $paused !== null => [LiveCardSide::text($this->word('paused', $locale), $paused), null],
            // Online everybody's clock counts up. Over, it stands at the limit until the result comes
            $facts->isOnline && $isOver && $limit !== null => [LiveCardSide::text($this->word('limit', $locale), $limit), null],
            $limit === null || $facts->isOnline => [
                LiveCardSide::countingUp($this->word('running', $locale), $clock->runsFromMs ?? 0),
                $limit !== null ? LiveCardSide::text($this->word('limit', $locale), $limit) : null,
            ],
            default => [$isOver ? LiveCardSide::text($this->word('time_left', $locale), '0:00') : LiveCardSide::countingDown($this->word('time_left', $locale), $clock->limitAtMs ?? 0), null],
        };

        if ($counts !== null) {
            $right = LiveCardSide::text($this->word('finished', $locale), $this->word('done_of_total', $locale, $counts));
        }

        return $this->card(
            $facts,
            $clock,
            $revision,
            title: $title,
            left: $left,
            right: $right,
            button: $this->word('open_round', $locale),
            path: $this->path($facts, $person, $locale),
            lineTitle: match (true) {
                $facts->isOnline === false => $title,
                $isOver => $round,
                default => $this->word('round_running', $locale, ['%round%' => $round]),
            },
            lineText: match (true) {
                $paused !== null => self::joined($locale, $this->word('paused', $locale), $paused),
                $counts !== null => $this->word('have_finished.' . $facts->category->value, $locale, $counts),
                $facts->isOnline && $limit !== null => $this->word('limit', $locale) . ' ' . $limit,
                default => $this->format($facts, $locale),
            },
            progress: $clock->phase === RoundCardPhase::Running && $clock->runsFromMs !== null && $clock->limitAtMs !== null ? [$clock->runsFromMs, $clock->limitAtMs] : null,
        );
    }

    private function result(
        RoundCardFacts $facts,
        RoundCardClock $clock,
        RoundCardPerson $person,
        int $seconds,
        null|PublishedRoundEntry $entry,
        null|OfficialRoundEntrants $official,
        int $revision,
        string $locale,
    ): LiveCard {
        $time = LiveCardText::time($seconds);
        $place = $entry !== null && $official !== null ? $this->word('place_of_total', $locale, [
            '%place%' => self::ordinal($entry->rank, $locale),
            '%total%' => (string) $official->rankedCount,
        ]) : null;

        return $this->card(
            $facts,
            $clock,
            $revision,
            title: $facts->event->displayName(),
            left: LiveCardSide::text($this->word('your_time', $locale), $time),
            right: $place !== null ? LiveCardSide::text($this->word('place', $locale), $place) : null,
            button: $this->word($clock->isPublished ? 'open_results' : 'open_round', $locale),
            path: $clock->isPublished ? $this->resultsPath($facts, $locale) : $this->path($facts, $person, $locale),
            lineTitle: $place !== null ? self::joined($locale, $time, $place) : $this->word('your_time', $locale) . ' ' . $time,
            lineText: $facts->event->displayName(),
        );
    }

    /**
     * @param null|array{int, int} $progress
     */
    private function card(
        RoundCardFacts $facts,
        RoundCardClock $clock,
        int $revision,
        string $title,
        LiveCardSide $left,
        null|LiveCardSide $right,
        string $button,
        string $path,
        string $lineTitle,
        string $lineText,
        null|string $note = null,
        null|array $progress = null,
    ): LiveCard {
        return new LiveCard(
            id: RoundCardId::of($facts->roundId),
            kind: LiveCard::ROUND,
            rev: $revision,
            title: LiveCardText::shortened($title),
            left: $left,
            right: $right,
            progressFromMs: $progress[0] ?? null,
            progressToMs: $progress[1] ?? null,
            button: $button,
            action: 'open',
            path: $path,
            lineTitle: LiveCardText::shortened($lineTitle),
            lineText: LiveCardText::shortened($lineText),
            goneAtMs: $clock->goneAtMs,
            note: $note,
        );
    }

    /**
     * "Your round starts soon" as the ordinary push says it
     */
    private function reminder(RoundCardFacts $facts, RoundCardPerson $person, string $locale): string
    {
        $startsAt = $facts->isOnline || $facts->clock?->startsAtMs === null
            ? null
            : new DateTimeImmutable('@' . intdiv($facts->clock->startsAtMs, 1000))->setTimezone(new DateTimeZone('UTC'));

        return $this->localeSwitcher->runWithLocale($locale, fn (): string => $this->eventReminderWords->ofRound(
            $facts->event->displayName(),
            $facts->name,
            $facts->generatedName,
            $startsAt,
            $facts->timezone,
            $person->table,
        ));
    }

    /**
     * "Pairs, 90 minutes"
     */
    private function format(RoundCardFacts $facts, string $locale): string
    {
        $category = $this->translator->trans('event_wizard.round_name.' . $facts->category->value, locale: $locale);

        return $facts->minutesLimit === null || $facts->minutesLimit < 1
            ? $category
            : $this->word('format', $locale, ['%category%' => $category, '%count%' => $facts->minutesLimit]);
    }

    private function path(RoundCardFacts $facts, RoundCardPerson $person, string $locale): string
    {
        return match (true) {
            $facts->isOnline => $this->urlGenerator->generate('own_round', ['roundId' => $facts->roundId, '_locale' => $locale]),
            $facts->hasCompetitorPages => $this->competitorPageUrl->of($facts->competitionId, CompetitionTag::participant($person->participantId), $locale),
            default => $this->eventPath($facts, $locale),
        };
    }

    private function resultsPath(RoundCardFacts $facts, string $locale): string
    {
        $route = $facts->event->roundResultsRouteName();

        return $route !== null && $facts->slug !== null
            ? $this->urlGenerator->generate($route, [...$facts->event->routeParameters(), 'roundSlug' => $facts->slug, '_locale' => $locale])
            : $this->eventPath($facts, $locale);
    }

    private function eventPath(RoundCardFacts $facts, string $locale): string
    {
        $route = $facts->event->routeName();

        return $route !== null
            ? $this->urlGenerator->generate($route, [...$facts->event->routeParameters(), '_locale' => $locale]) . '#round-' . $facts->roundId
            : $this->urlGenerator->generate('events', ['_locale' => $locale]);
    }

    private function roundName(RoundCardFacts $facts, string $locale): string
    {
        return $this->roundNames->shown($facts->name, $facts->generatedName, $locale);
    }

    /**
     * @param array<string, string|int> $parameters
     */
    private function word(string $key, string $locale, array $parameters = []): string
    {
        return $this->translator->trans('round_card.' . $key, $parameters, locale: $locale);
    }

    private static function entryOf(OfficialRoundEntrants $official, RoundCardPerson $person): null|PublishedRoundEntry
    {
        return array_find($official->entries, static fn (PublishedRoundEntry $entry): bool => $entry->ref->toString() === $person->entry?->toString());
    }

    private static function joined(string $locale, string $first, string $second): string
    {
        return $first . ($locale === 'ja' ? '、' : ', ') . $second;
    }

    /**
     * 7th, 7., 7e - Japanese has a word of its own around the number
     */
    private static function ordinal(int $place, string $locale): string
    {
        $written = $locale === 'ja' ? false : new NumberFormatter($locale, NumberFormatter::ORDINAL)->format($place);

        return is_string($written) ? $written : (string) $place;
    }

    private static function locale(RoundCardPerson $person): string
    {
        return in_array($person->locale, PushComposer::LOCALES, true) ? $person->locale : 'en';
    }

    private function nowMs(): int
    {
        return (int) $this->clock->now()->format('Uv');
    }
}
