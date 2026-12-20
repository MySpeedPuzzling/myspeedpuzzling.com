<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Mercure\Jwt\Grant;

/**
 * The live updates subscription of one organiser page (docs/features/competitions-management/official-results.md
 * "Live updates"): a short-lived subscriber JWT for exactly the topics that page follows, which the page sends as
 * `Authorization: Bearer` on its own stream (assets/official_results_events.js) - never in a URL, never in the
 * subscriber cookie (`__Secure-mercure_access_token`). The cookie is rewritten by every signed-in response with that
 * request's topics only, so a round topic kept there was lost on the next reconnect; a token passed per connection
 * beats the cookie.
 *
 * Issue it only after the voter allowed the page (organiser, or a referee for the live entry's round state). Topics
 * are always listed one by one - never a URI template, which would grant every round. Signed with the hub's key
 * (MercureBundle's token factory, like the cookie), subscribe only, an hour long: the pages fetch a new one with their
 * state well before it ends (the hub closes a stream ~7 s before `exp` and answers 401 after it).
 *
 * Null (logged) when no token can be made - the page then lives on its periodic state fetch.
 */
final readonly class OfficialResultsSubscription
{
    public const int LIFETIME_SECONDS = 3600;

    public function __construct(
        private HubRegistry $hubRegistry,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public static function stopwatchTopic(string $roundId): string
    {
        return '/round-stopwatch/' . strtolower($roundId);
    }

    /**
     * One round's private results topic and its public stopwatch topic - the live entry, the results desk, seating.
     * A referee (not an organiser) gets the referees' results topic instead: its updates withhold private players
     * (OfficialResultsLiveUpdates::refereesTopic()).
     *
     * @return null|array{url: string, topics: list<string>, token: string, expiresAt: string, expiresIn: int}
     */
    public function forRound(string $roundId, bool $organiser = true): null|array
    {
        return $this->forTopics([
            $organiser ? OfficialResultsLiveUpdates::topic($roundId) : OfficialResultsLiveUpdates::refereesTopic($roundId),
            self::stopwatchTopic($roundId),
        ]);
    }

    /**
     * Every listed round's private results topic - the results overview.
     *
     * @param list<string> $roundIds
     * @return null|array{url: string, topics: list<string>, token: string, expiresAt: string, expiresIn: int}
     */
    public function forRounds(array $roundIds): null|array
    {
        return $this->forTopics(array_values(array_unique(array_map(OfficialResultsLiveUpdates::topic(...), $roundIds))));
    }

    /**
     * The participants spreadsheet of an event: its participants topic (ParticipantsSheetLiveUpdates) and every round's
     * private results topic - the sheet shows results, table numbers and qualified marks of all rounds.
     *
     * @param list<string> $roundIds
     * @return null|array{url: string, topics: list<string>, token: string, expiresAt: string, expiresIn: int}
     */
    public function forParticipantsSheet(string $competitionId, array $roundIds): null|array
    {
        return $this->forTopics(array_values(array_unique([
            ParticipantsSheetLiveUpdates::topic($competitionId),
            ...array_map(OfficialResultsLiveUpdates::topic(...), $roundIds),
        ])));
    }

    /**
     * One online round (docs/features/online-competitions/README.md §5.3): the round's public stopwatch topic only -
     * start, countdown, cancel and end - never a results topic (the control room). A participant's page follows every
     * round of its event: forOnlineParticipantOfEvent().
     *
     * @return null|array{url: string, topics: list<string>, token: string, expiresAt: string, expiresIn: int}
     */
    public function forOnlineParticipant(string $roundId): null|array
    {
        return $this->forTopics([self::stopwatchTopic($roundId)]);
    }

    /**
     * A participant's personal link in an event (README.md §5.3): the public stopwatch topic of every round with online
     * timing, the round the page shows first - never a results topic. All of them, not only the rounds the person is
     * entered in: which round the page is about follows from every round's clock (OnlineAccess), so a start of any of
     * them can change it - a page following only the round it shows learned of its own next round's start by its slowest
     * poll, 30-50 s late. Issue it only after the personal link was checked.
     *
     * With `entryId` (OnlineEntryLiveSignal::keyOf() of the round entry the link opens in the shown round; only of a
     * pair/team or while its devices compete in a pairing, so one person's link on one device keeps exactly the topics it
     * had) also the entry's private signal topic (venue.md §4: two devices of one entry), listed last - a signal only, no
     * data.
     *
     * @param list<string> $roundIds every round of the event with online timing
     * @return null|array{url: string, topics: list<string>, token: string, expiresAt: string, expiresIn: int}
     */
    public function forOnlineParticipantOfEvent(string $shownRoundId, array $roundIds, null|string $entryId = null): null|array
    {
        $topics = array_values(array_unique(array_map(self::stopwatchTopic(...), [$shownRoundId, ...$roundIds])));

        if ($entryId !== null) {
            $topics[] = OnlineRounds\OnlineEntryLiveSignal::topic($entryId);
        }

        return $this->forTopics($topics);
    }

    /**
     * The private, signal-only topic of an event's displays (D-displays-overlays.md §7.3): `display.signal` messages
     * that carry no data, only that something changed - a leaked token learns nothing more.
     */
    public static function displayTopic(string $competitionId): string
    {
        return '/competition-display/' . strtolower($competitionId);
    }

    /**
     * A competition display (timer screen / stream overlay, D-displays-overlays.md §7.3): the event's display signal
     * topic and the public stopwatch topic of every round it may show. Issue it only after the display's token was found
     * (GetCompetitionDisplayState) - the page has no account and no cookie.
     *
     * @param list<string> $roundIds
     * @return null|array{url: string, topics: list<string>, token: string, expiresAt: string, expiresIn: int}
     */
    public function forDisplay(string $competitionId, array $roundIds): null|array
    {
        return $this->forTopics(array_values(array_unique([
            self::displayTopic($competitionId),
            ...array_map(self::stopwatchTopic(...), $roundIds),
        ])));
    }

    /**
     * @param list<string> $topics
     * @return null|array{url: string, topics: list<string>, token: string, expiresAt: string, expiresIn: int}
     */
    private function forTopics(array $topics): null|array
    {
        if ($topics === []) {
            return null;
        }

        try {
            $hub = $this->hubRegistry->getHub();
            $factory = $hub->getFactory();

            if ($factory === null) {
                $this->logger->warning('The Mercure hub has no token factory - official results pages follow no live updates');

                return null;
            }

            // Whole seconds: `exp` is a plain NumericDate
            $expiresAt = new \DateTimeImmutable('@' . ($this->clock->now()->getTimestamp() + self::LIFETIME_SECONDS));

            return [
                'url' => $hub->getPublicUrl(),
                'topics' => $topics,
                'token' => $factory->create([new Grant([Grant::ACTION_SUBSCRIBE], $topics)], ['exp' => $expiresAt]),
                'expiresAt' => $expiresAt->format(\DateTimeInterface::ATOM),
                // The page counts from when it got the token - a device's clock may be off, the lifetime is not
                'expiresIn' => self::LIFETIME_SECONDS,
            ];
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not create an official results subscriber token', [
                'topics' => $topics,
                'exception' => $exception,
            ]);

            return null;
        }
    }
}
