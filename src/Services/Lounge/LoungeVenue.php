<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use SpeedPuzzling\Web\Value\LoungeDay;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineRaisedHand;
use SpeedPuzzling\Web\Repository\OnlineRaisedHandRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoVoices;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The lounge of an event day as every page sees it (docs/features/online-competitions/venue-parts.md §0 "New reads",
 * §4) - `GET /api/compete/{token}/venue`, **the same answer for everybody of the day**, kept TTL_SECONDS in the shared
 * cache with a generation (forget() after every write - LoungeSignal - so an answer computed before a commit is not
 * believed after it):
 *
 * `{open, opensAtMs, closesAtMs, chat, handsForced, maxVoices, voices, hands, heard}`:
 * - `voices`: the participant ids whose microphone is open, the first opened first; `hands`: those in line, the first
 *   raised first - **participant ids only, never a name** (names come from each viewer's `people`, which leaves out whom
 *   the viewer blocked);
 * - `heard`: the hall's voices list for the video (LiveVideoVoices::of(): `h:*` and the numbers of the open voices) -
 *   the page hands it to its session's setVoices(), the server's decision of who may be heard.
 * Tables (F3) and the stage (E) come here too.
 *
 * @phpstan-type LoungeVenueAnswer array{open: bool, opensAtMs: int, closesAtMs: int, chat: string, handsForced: bool, maxVoices: int, voices: list<string>, hands: list<string>, heard: list<string>}
 */
final readonly class LoungeVenue
{
    public const string KEY_PREFIX = 'online_lounge.v1.';
    public const string GENERATION_KEY_PREFIX = 'online_lounge_generation.';
    public const int TTL_SECONDS = 1;
    public const int GENERATION_TTL_SECONDS = 60;

    public function __construct(
        private CacheInterface $cache,
        private LiveVideoVoices $liveVideoVoices,
        private OnlineRaisedHandRepository $onlineRaisedHandRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return LoungeVenueAnswer
     */
    public function of(LoungeDay $day): array
    {
        $key = self::KEY_PREFIX . self::cacheKey($day->scope);
        $generation = $this->generation($day->scope);
        $compute = function (ItemInterface $item) use ($day, $generation): array {
            $item->expiresAfter(self::TTL_SECONDS);

            return ['generation' => $generation, 'venue' => $this->compute($day)];
        };

        /** @var array{generation: null|string, venue: LoungeVenueAnswer} $cached */
        $cached = $this->cache->get($key, $compute);

        if ($cached['generation'] !== $generation) {
            $this->cache->delete($key);
            /** @var array{generation: null|string, venue: LoungeVenueAnswer} $cached */
            $cached = $this->cache->get($key, $compute);
        }

        return $cached['venue'];
    }

    /**
     * The shared answer as one viewer may have it: **a voice or hand of somebody whose player the viewer blocked is left
     * out** - neither listed nor in `heard`, so the blocker's page never subscribes to their microphone (venue-parts.md
     * §4 "Chat": "a blocked person is neither seen nor heard"). They are never told. Read only when the viewer blocked
     * somebody; the shared answer stays the same for everybody else.
     *
     * @param list<string> $blocked player ids the viewer blocked
     * @return LoungeVenueAnswer
     */
    public function forViewer(LoungeDay $day, array $blocked): array
    {
        $venue = $this->of($day);
        $blocked = array_map(strtolower(...), $blocked);

        if ($blocked === []) {
            return $venue;
        }

        $isBlocked = static fn (null|CompetitionParticipant $participant): bool => $participant?->player !== null
            && in_array(strtolower($participant->player->id->toString()), $blocked, true);
        $participants = [];
        $identities = [];

        foreach ($this->liveVideoVoices->open($day->scope) as $voice) {
            if ($isBlocked($voice->participant)) {
                $identities[] = $voice->customParticipantId;
                $participants[] = strtolower((string) $voice->participant?->id->toString());
            }
        }

        foreach ($this->onlineRaisedHandRepository->inLine($day->scope) as $hand) {
            if ($isBlocked($hand->participant)) {
                $participants[] = strtolower($hand->participant->id->toString());
            }
        }

        if ($participants === []) {
            return $venue;
        }

        $venue['voices'] = array_values(array_diff($venue['voices'], $participants));
        $venue['hands'] = array_values(array_diff($venue['hands'], $participants));
        $venue['heard'] = array_values(array_diff($venue['heard'], $identities));

        return $venue;
    }

    /**
     * @return LoungeVenueAnswer
     */
    public function compute(LoungeDay $day): array
    {
        $voices = [];

        foreach ($this->liveVideoVoices->open($day->scope) as $voice) {
            if ($voice->participant !== null) {
                $voices[] = strtolower($voice->participant->id->toString());
            }
        }

        return [
            'open' => $day->isOpenAt($this->clock->now()),
            'opensAtMs' => RoundClock::milliseconds($day->opensAt),
            'closesAtMs' => RoundClock::milliseconds($day->closesAt()),
            'chat' => $day->chat()->value,
            'handsForced' => $day->handsForced(),
            'maxVoices' => LoungeVoices::MAX_OPEN,
            'voices' => array_values(array_unique($voices)),
            'hands' => array_map(
                static fn (OnlineRaisedHand $hand): string => strtolower($hand->participant->id->toString()),
                $this->onlineRaisedHandRepository->inLine($day->scope),
            ),
            'heard' => $this->liveVideoVoices->of(LiveVideoScope::fromValue($day->scope)),
        ];
    }

    public function forget(string $scope): void
    {
        $generationKey = self::GENERATION_KEY_PREFIX . self::cacheKey($scope);
        $generation = Uuid::uuid7()->toString();

        $this->cache->delete($generationKey);
        $this->cache->get($generationKey, static function (ItemInterface $item) use ($generation): string {
            $item->expiresAfter(self::GENERATION_TTL_SECONDS);

            return $generation;
        });
        $this->cache->delete(self::KEY_PREFIX . self::cacheKey($scope));
    }

    private function generation(string $scope): null|string
    {
        /** @var mixed $generation */
        $generation = $this->cache->get(
            self::GENERATION_KEY_PREFIX . self::cacheKey($scope),
            static function (ItemInterface $item, bool &$save): null {
                $save = false;

                return null;
            },
        );

        return is_string($generation) ? $generation : null;
    }

    /**
     * A cache key may not hold `:` (PSR-6's reserved characters)
     */
    private static function cacheKey(string $scope): string
    {
        return str_replace(':', '.', strtolower($scope));
    }
}
