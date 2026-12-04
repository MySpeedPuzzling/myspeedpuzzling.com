<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Query\GetLeaguePublicHead;
use SpeedPuzzling\Web\Services\AfterResponse;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionStandingsLiveUpdates;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionStandingsPresence;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The after-commit hook of every league write (docs/features/leagues/README.md "Contract"): each league write controller
 * (organiser pages, links, internal API, roster import, wizard) calls changed() once its message was dispatched.
 *
 * - A new league generation (LeagueSnapshots::changed()): no guest reads the earlier cached page, fragment, embed or JSON.
 * - Every member event's standings presence is forgotten (CompetitionStandingsPresence::changed()): publishing the
 *   league or mapping rounds into it changes whether a round "counts in a published standing" - the live signal of the
 *   rounds' results (GetCompetitionStandingsPresence::ofRound() counts rounds of published leagues). The hook cannot
 *   tell which kind of write happened, so it forgets on every call (1 statement - the member events - on a write path).
 * - One public, data-free Mercure update on `/leagues/{leagueId}` (topic()) once the answer went out - `{"type":
 *   "standing.signal"}`, the signal assets/standing_live.js already answers; one per league and request, and only for a
 *   league that is public now (published, its home public).
 *
 * Never throws (a deleted league has no member events any more; a hub that does not answer is logged): the snapshots
 * heal within LeagueSnapshots::SNAPSHOT_LIFETIME, an open page on its safety poll.
 */
final class LeagueLiveUpdates implements ResetInterface
{
    /**
     * Leagues whose signal waits for the end of the request.
     *
     * @var array<string, true>
     */
    private array $pending = [];

    public function __construct(
        readonly private LeagueSnapshots $leagueSnapshots,
        readonly private GetLeaguePublicHead $getLeaguePublicHead,
        readonly private CompetitionStandingsPresence $competitionStandingsPresence,
        readonly private HubInterface $hub,
        readonly private AfterResponse $afterResponse,
        readonly private LoggerInterface $logger,
    ) {
    }

    /**
     * The public, data-free topic of a league.
     */
    public static function topic(string $leagueId): string
    {
        return '/leagues/' . strtolower($leagueId);
    }

    public function reset(): void
    {
        $this->pending = [];
    }

    public function changed(string $leagueId): void
    {
        $key = strtolower($leagueId);
        $this->leagueSnapshots->changed($key);

        // An open public page exists only for a published league with a public home: no signal for the others (the whole
        // organiser setup). One just unpublished: its open pages find the 404 on their safety poll.
        try {
            $head = $this->getLeaguePublicHead->byId($key);
            $public = $head->isPublic();

            foreach ($head->memberCompetitionIds as $competitionId) {
                $this->competitionStandingsPresence->changed($competitionId);
            }
        } catch (LeagueNotFound) {
            // Deleted - nothing of it is shown any more
            return;
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not forget the standings presence of a league\'s events', [
                'league_id' => $key,
                'exception' => $exception,
            ]);
            $public = true;
        }

        if ($public === false || isset($this->pending[$key])) {
            return;
        }

        $this->pending[$key] = true;
        $this->afterResponse->defer(function () use ($key): void {
            unset($this->pending[$key]);
            $this->signal($key);
        });
    }

    private function signal(string $leagueId): void
    {
        try {
            $this->hub->publish(new Update(
                self::topic($leagueId),
                json_encode(['type' => CompetitionStandingsLiveUpdates::TYPE], JSON_THROW_ON_ERROR),
                private: false,
            ));
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not publish a public league signal', [
                'league_id' => $leagueId,
                'exception' => $exception,
            ]);
        }
    }
}
