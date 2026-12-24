<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineLinkNotFound;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Value\OnlineAccessLightContext;
use SpeedPuzzling\Web\Value\OnlineParticipantSettings;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The heartbeat's view of a personal link (`POST /api/compete/{token}/heartbeat`) - what OnlineAccess knows, reduced
 * to ids and kept in the shared cache (`cache.app`), so a phone beating every 3 s before the start and every 15 s
 * after it costs no statement:
 * - per token, for TTL_SECONDS under CACHE_KEY_PREFIX + the hash of the token (the cache logs its keys, hashOf()): the participant, their competition, their current
 *   round, their entry in it and its active device. A new link forgets the old token's lookup once RegenerateOnlineToken
 *   is committed (forget(), from online_link_regenerate - contract §6: this class holds the one definition of the key);
 *   a `device.ready` that hands the entry to another device forgets it too (ApiEventsController) - the old device
 *   learns it was taken over on its next beat. A round of the event that started, was scheduled, stopped or reset
 *   makes every link of the event read again (roundClockChanged(), the event's generation below): the page
 *   may be about that round now, and a phone must hear of its start from its next beat even when the push got lost.
 *   Somebody who came into a round or left one likewise (eventPeopleChanged()).
 *   A state read with another round forgets it as well (roundIs(), ApiStateController) - the next beat counts for that
 *   round. Anything else (a round that becomes the current one by itself, a removed participant) shows within TTL_SECONDS - for a page held on a round's open end (OnlineAccess::roundWithOpenEnd())
 *   within HELD_FOR_END_TTL_SECONDS: the countdown of their next round must reach it in time.
 * - the link's and the event's generation (SharedAnswers) after a forget() or a changed clock: a heartbeat that read the link
 *   while another device's `device.ready` was committing stores its (old) answer only after the forget - without them it
 *   would stay for TTL_SECONDS and the newly claiming device would be told to give way. Costs two cache reads per
 *   heartbeat, never a statement.
 * - per round, for ROUND_HASH_TTL_SECONDS: the round clock's state hash (RoundClock::stateHash()) and the hash of its
 *   online timing settings the phones use (OnlineParticipantSettings::hash()), shared by every phone of the round - the
 *   heartbeat's hint to fetch the state again is at most that much late, and the round's rows are read once per that
 *   time whatever the number of phones (a link looked up anew fills it from what it read anyway). A saved settings
 *   change deletes it once committed (forgetRound(), OnlineRoundSettingsLiveUpdates) - the next heartbeat names the new
 *   hash; a changed clock likewise (roundClockChanged(), RoundStopwatchLiveUpdates). With the hashes goes the clock itself
 *   (`clock`, the stopwatch push's fields): the heartbeat's answer carries it, so a phone the push did not reach counts
 *   down from its next beat without another request. A lookup that read the rows before the commit and stores its
 *   hashes after the delete keeps the old ones for at most ROUND_HASH_TTL_SECONDS: a phone that already read the new state fetches it once more, one that did not hears of
 *   the change from the push (or its next heartbeat) - never a wrong state, so no generation as for the links.
 * - per unknown token, for UNKNOWN_TTL_SECONDS: that a lookup found nothing (isUnknown() / rememberUnknown(), also
 *   used by OnlineParticipantApi for the other endpoints) - a link asked for again and again costs no statement.
 *
 * @phpstan-type OnlineHeartbeatClock array{roundId: string, status: null|string, startedAtMs: null|int, stoppedAtMs: null|int, minutesLimit: int, asOfMs: int}
 */
final readonly class OnlineAccessLight
{
    // v2: kept as SharedAnswers does - never read a lookup of the release before
    public const string CACHE_KEY_PREFIX = 'online_access_light.v2.';
    public const int TTL_SECONDS = 60;
    // A link whose page is held on a round's open end - read again this often (a few statements, only in that window)
    public const int HELD_FOR_END_TTL_SECONDS = 5;
    // Both hashes of a round ({stateHash, settingsHash}) - not the old key of the state hash alone: during a blue-green
    // deploy the previous release still reads that one as a string
    public const string ROUND_HASH_KEY_PREFIX = 'online_round_hashes.';
    public const int ROUND_HASH_TTL_SECONDS = 2;
    // A token a lookup found nothing for: answered without the database for a few seconds (every endpoint)
    public const string UNKNOWN_KEY_PREFIX = 'online_access_unknown.';
    public const int UNKNOWN_TTL_SECONDS = 10;
    // A link a lookup found (isKnown()) - longer than a beat is remembered, so a page that is open never counts as a guess
    public const string KNOWN_KEY_PREFIX = 'online_access_known.';
    public const int KNOWN_TTL_SECONDS = 6 * 3600;
    // The link's generation, after a forget() (SharedAnswers)
    public const string GENERATION_KEY_PREFIX = 'online_access_light_generation.';

    // The event's generation after a clock of one of its rounds (roundClockChanged()) or its people changed (eventPeopleChanged())
    public const string EVENT_GENERATION_KEY_PREFIX = 'online_access_light_event.';

    public function __construct(
        private CacheInterface $cache,
        private SharedAnswers $sharedAnswers,
        // Cleared before every read: only the heartbeat reads through this class - stateless, nothing to keep or save
        private EntityManagerInterface $entityManager,
        private OnlineAccess $onlineAccess,
        private OnlineEntryRepository $onlineEntryRepository,
        private CompetitionRoundRepository $competitionRoundRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private ClockInterface $clock,
        private OnlineRoundPuzzle $onlineRoundPuzzle,
        private OnlineStageSettingsRepository $onlineStageSettingsRepository,
    ) {
    }

    /**
     * @throws OnlineLinkNotFound
     */
    public function forToken(string $token): OnlineAccessLightContext
    {
        if (OnlineToken::looksValid($token) === false) {
            throw new OnlineLinkNotFound();
        }

        try {
            $context = $this->lookup($token, fn (array $generationKeys): mixed => $this->sharedAnswers->get(
                self::cacheKey($token),
                self::TTL_SECONDS,
                $generationKeys,
                fn (null|ItemInterface $item): array => $this->compute($token, $item),
            ));
        } catch (OnlineLinkNotFound $exception) {
            $this->rememberUnknown($token);

            throw $exception;
        }

        return $context ?? throw new OnlineLinkNotFound();
    }

    /**
     * The link's lookup by its two generations (SharedAnswers): the link's own - and the event's, known only once the link
     * says which event it is of. While that one exists (a clock of the event changed lately), the first answer says
     * no more than the event, and the link is asked for again by both.
     *
     * @param Closure(list<string>): mixed $ask by the keys of these generations
     */
    private function lookup(string $token, Closure $ask): null|OnlineAccessLightContext
    {
        $context = OnlineAccessLightContext::fromArray($ask([self::generationKey($token)]));

        if ($context === null) {
            return null;
        }

        $eventKey = self::EVENT_GENERATION_KEY_PREFIX . strtolower($context->competitionId);

        return $this->sharedAnswers->generation($eventKey) === null
            ? $context
            : OnlineAccessLightContext::fromArray($ask([self::generationKey($token), $eventKey]));
    }

    /**
     * A lookup found this link within KNOWN_TTL_SECONDS: whoever sends it guesses nothing (OnlineParticipantApi::admitHeartbeat())
     */
    public function isKnown(string $token): bool
    {
        // A peek: nothing is stored on a miss
        return $this->cache->get(self::KNOWN_KEY_PREFIX . self::hashOf($token), static function (ItemInterface $item, bool &$save): bool {
            $save = false;

            return false;
        }) === true;
    }

    private function rememberKnown(string $token): void
    {
        $key = self::KNOWN_KEY_PREFIX . self::hashOf($token);

        $this->cache->delete($key);
        $this->cache->get($key, static function (ItemInterface $item): bool {
            $item->expiresAfter(self::KNOWN_TTL_SECONDS);

            return true;
        });
    }

    /**
     * A lookup found nothing for this token within UNKNOWN_TTL_SECONDS - answered without the database
     */
    public function isUnknown(string $token): bool
    {
        if (OnlineToken::looksValid($token) === false) {
            return true;
        }

        // A peek: nothing is stored on a miss
        return $this->cache->get(self::unknownKey($token), static function (ItemInterface $item, bool &$save): bool {
            $save = false;

            return false;
        }) === true;
    }

    public function rememberUnknown(string $token): void
    {
        if (OnlineToken::looksValid($token) === false) {
            return;
        }

        $this->cache->delete(self::unknownKey($token));
        $this->cache->get(self::unknownKey($token), static function (ItemInterface $item): bool {
            $item->expiresAfter(self::UNKNOWN_TTL_SECONDS);

            return true;
        });
    }

    /**
     * The next heartbeat of this link reads everything again - no lookup read before now is used any more, even one stored
     * after this (SharedAnswers). Called once the change is committed.
     */
    public function forget(string $token): void
    {
        if (OnlineToken::looksValid($token) === false) {
            return;
        }

        $this->sharedAnswers->changed(self::generationKey($token));
    }

    /**
     * A round's clock changed (start, countdown, cancel, stop, reset) - called once it is committed
     * (RoundStopwatchLiveUpdates): the next heartbeat of every phone of the event carries the new clock, whatever happens
     * to the push - the round's hashes are read again, and every link of the event, whose page may be about this round now.
     */
    public function roundClockChanged(string $roundId, string $competitionId): void
    {
        $this->forgetRound($roundId);
        $this->sharedAnswers->changed(self::EVENT_GENERATION_KEY_PREFIX . strtolower($competitionId));
    }

    /**
     * Somebody came into a round of the event or left one - called once it is committed (SignalOnlinePeopleChangedHandler):
     * their next heartbeat names the round their page is about now, not the one kept for TTL_SECONDS. Every link of the
     * event is looked up once more, each with its own next beat (spread over the 15 s between two) - as after a changed clock.
     */
    public function eventPeopleChanged(string $competitionId): void
    {
        $this->sharedAnswers->changed(self::EVENT_GENERATION_KEY_PREFIX . strtolower($competitionId));
    }

    /**
     * The link's state was just read with this round: a cached heartbeat view naming another one is forgotten. Without it
     * a page that moved to another round of the event (its start came by push) kept beating for the round before for up to
     * TTL_SECONDS - absent from the new round's control room, and every beat told it to fetch its state again. One cache
     * read, never a statement.
     */
    public function roundIs(string $token, null|string $roundId): void
    {
        $context = $this->lookup($token, fn (array $generationKeys): mixed => $this->sharedAnswers->peek(self::cacheKey($token), $generationKeys));

        if ($context !== null && $context->roundId !== $roundId) {
            $this->forget($token);
        }
    }

    public static function cacheKey(string $token): string
    {
        return self::CACHE_KEY_PREFIX . self::hashOf($token);
    }

    public static function generationKey(string $token): string
    {
        return self::GENERATION_KEY_PREFIX . self::hashOf($token);
    }

    public static function unknownKey(string $token): string
    {
        return self::UNKNOWN_KEY_PREFIX . self::hashOf($token);
    }

    /**
     * The cache logs its keys ("Lock acquired, now computing item …"), so a key never holds the personal link itself.
     * During a blue-green deploy the previous release still uses the plain ones: what one release forgets reaches the
     * other's phones within TTL_SECONDS.
     */
    private static function hashOf(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The round clock's state hash and its settings hash, at most ROUND_HASH_TTL_SECONDS old - null for a round deleted
     * meanwhile; `settingsHash` null for a round without online timing
     *
     * @return null|array{stateHash: string, settingsHash: null|string, clock: null|OnlineHeartbeatClock}
     */
    public function roundHashes(string $roundId): null|array
    {
        $key = self::roundHashKey($roundId);

        try {
            $hashes = self::readHashes($this->cache->get($key, $this->computeHashes($roundId)));

            if ($hashes === null) {
                // Written by another version of this code - read again
                $this->cache->delete($key);
                $hashes = self::readHashes($this->cache->get($key, $this->computeHashes($roundId)));
            }
        } catch (CompetitionRoundNotFound) {
            return null;
        }

        return $hashes;
    }

    /**
     * The next heartbeat of the round's phones reads its hashes again - called once a change of its settings is
     * committed (OnlineRoundSettingsLiveUpdates)
     */
    public function forgetRound(string $roundId): void
    {
        $this->cache->delete(self::roundHashKey($roundId));
    }

    public static function roundHashKey(string $roundId): string
    {
        return self::ROUND_HASH_KEY_PREFIX . strtolower($roundId);
    }

    /**
     * @return callable(ItemInterface): array{stateHash: string, settingsHash: null|string, clock: OnlineHeartbeatClock}
     */
    private function computeHashes(string $roundId): callable
    {
        return function (ItemInterface $item) use ($roundId): array {
            $item->expiresAfter(self::ROUND_HASH_TTL_SECONDS);
            // Before the round is read: a read from before a start must never look newer than the start's push (asOfMs)
            $asOf = $this->clock->now();
            // Never from what this request read earlier (the link's lookup): an old clock would get a new `asOfMs` and win over
            // the start's push on every phone of the round
            $this->entityManager->clear();
            // One statement: the online round with its round - and one for its puzzle as the public sees it (hashes())
            $onlineRound = $this->onlineRoundRepository->ofRound($roundId);

            if ($onlineRound !== null) {
                return $this->hashes($onlineRound->round, $onlineRound, $asOf);
            }

            return $this->hashes($this->competitionRoundRepository->get($roundId), null, $asOf);
        };
    }

    /**
     * @return null|array{stateHash: string, settingsHash: null|string, clock: null|OnlineHeartbeatClock}
     */
    private static function readHashes(mixed $cached): null|array
    {
        if (!is_array($cached) || !is_string($cached['stateHash'] ?? null)) {
            return null;
        }

        $settingsHash = $cached['settingsHash'] ?? null;

        return [
            'stateHash' => $cached['stateHash'],
            'settingsHash' => is_string($settingsHash) ? $settingsHash : null,
            'clock' => self::readClock($cached['clock'] ?? null),
        ];
    }

    /**
     * The clock back from the cache - null for anything this version did not write (the phone then fetches its state)
     *
     * @return null|OnlineHeartbeatClock
     */
    private static function readClock(mixed $clock): null|array
    {
        if (!is_array($clock) || !is_string($clock['roundId'] ?? null) || !is_int($clock['minutesLimit'] ?? null) || !is_int($clock['asOfMs'] ?? null)) {
            return null;
        }

        $status = $clock['status'] ?? null;
        $startedAtMs = $clock['startedAtMs'] ?? null;
        $stoppedAtMs = $clock['stoppedAtMs'] ?? null;

        return [
            'roundId' => $clock['roundId'],
            'status' => is_string($status) ? $status : null,
            'startedAtMs' => is_int($startedAtMs) ? $startedAtMs : null,
            'stoppedAtMs' => is_int($stoppedAtMs) ? $stoppedAtMs : null,
            'minutesLimit' => $clock['minutesLimit'],
            'asOfMs' => $clock['asOfMs'],
        ];
    }

    /**
     * $now: a moment before the round was read - the clock's `asOfMs`
     *
     * @return array{stateHash: string, settingsHash: null|string, clock: OnlineHeartbeatClock}
     */
    private function hashes(CompetitionRound $round, null|OnlineRound $onlineRound, DateTimeImmutable $now): array
    {
        $clock = RoundClock::fromRound($round, $now);
        $clockHash = $clock->stateHash();

        return [
            // Of the stored values only - the moment does not change it (RoundClock::stateHash()) - but for a puzzle a
            // reveal still keeps back: the same hash as the participant state's (OnlineRoundPuzzleNow::stateHash(), one
            // statement), so it turns over at the reveal and every phone fetches its state (join-link.md §3.5)
            'stateHash' => $onlineRound === null ? $clockHash : $this->onlineRoundPuzzle->forRound($round->id->toString(), $now)->stateHash($clockHash),
            // `studio` = the event's "Allow spectators" - one statement more per round and window (venue-parts.md §3 "As built: S")
            'settingsHash' => $onlineRound === null ? null : OnlineParticipantSettings::of($onlineRound, $this->onlineStageSettingsRepository->switchesOf($round->competition->id->toString())->spectatorsAllowed)->hash(),
            // What the stopwatch push carries, for the phone the push did not reach: a late phone counts down at once
            'clock' => [
                'roundId' => strtolower($round->id->toString()),
                'status' => $clock->stopwatchStatus,
                'startedAtMs' => $clock->startedAtMs,
                'stoppedAtMs' => $clock->stoppedAtMs,
                'minutesLimit' => $round->minutesLimit ?? 0,
                'asOfMs' => RoundClock::milliseconds($now),
            ],
        ];
    }

    /**
     * @return array<string, null|string>
     */
    private function compute(string $token, null|ItemInterface $item): array
    {
        // Unknown and removed links throw - nothing is cached for them, only that they are unknown (forToken())
        if ($this->isUnknown($token)) {
            throw new OnlineLinkNotFound();
        }

        // Never from what this request read before (a lookup a moment ago): the answer is kept as of now (SharedAnswers)
        $this->entityManager->clear();
        // Before the round is read (computeHashes())
        $asOf = $this->clock->now();
        $access = $this->onlineAccess->forToken($token);
        $this->rememberKnown($token);

        // A page held on a round's open end (OnlineAccess::roundWithOpenEnd()) moves on as soon as the end is answered
        // or the countdown of their next round begins - its heartbeat must not wait TTL_SECONDS to name the next round
        if ($access->heldForEnd) {
            $item?->expiresAfter(self::HELD_FOR_END_TTL_SECONDS);
        }

        // ... and one that stays with the round that ended goes on at its moment (OnlineAccess::roundToStayOn())
        if ($access->staysUntilMs !== null) {
            $item?->expiresAfter(max(1, min(self::TTL_SECONDS, intdiv($access->staysUntilMs - $access->asOfMs + 999, 1000))));
        }

        $onlineEntry = $access->entry === null ? null : $this->onlineEntryRepository->ofEntry($access->entry->id->toString());

        // The round's hashes from the rows just read - the heartbeat asking for them next costs no statement
        if ($access->round !== null && $access->onlineRound !== null) {
            $round = $access->round;
            $onlineRound = $access->onlineRound;
            $this->cache->get(self::roundHashKey($round->id->toString()), function (ItemInterface $item) use ($round, $onlineRound, $asOf): array {
                $item->expiresAfter(self::ROUND_HASH_TTL_SECONDS);

                return $this->hashes($round, $onlineRound, $asOf);
            });
        }

        return (new OnlineAccessLightContext(
            participantId: $access->participant->id->toString(),
            competitionId: $access->competition->id->toString(),
            roundId: $access->round?->id->toString(),
            entryId: $access->entry?->id->toString(),
            activeDeviceId: $onlineEntry?->activeDeviceId,
            // One control-room row per pair/team (join-link.md §3.3) - whichever member's phone beats
            presenceKey: $access->team?->id->toString(),
            nextRoundId: $access->nextRound?->id->toString(),
        ))->toArray();
    }
}
