<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Organizations;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetPlayerOrganizing;
use SpeedPuzzling\Web\Results\PlayerOrganizing;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * What the signed-in player organizes (docs/features/leagues/README.md "The way to your leagues"): whether the account
 * menu shows "Manage events", the links from their own profile to their organizations, whether a league's public page
 * asks if they may manage it. **It takes no player id** - the answer is only ever about the viewer.
 *
 * The menu is on every page and few players organize anything, so the answer is remembered in the session (the pattern
 * of ViewerUnlistedPuzzles): "nothing" for two minutes, anything else for ten. Pages that read the player's events
 * anyway tell what they saw for free (remember()), and a remembered "nothing" is not believed on the league tools,
 * where the first league is made. It only decides what is shown - every page behind it asks its own voter.
 */
final class ViewerOrganizing implements ResetInterface
{
    private const string SESSION_KEY = 'organizing';
    private const int REMEMBER_NOTHING_SECONDS = 120;
    private const int REMEMBER_SOME_SECONDS = 600;

    private null|PlayerOrganizing $answer = null;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPlayerOrganizing $getPlayerOrganizing,
        readonly private RequestStack $requestStack,
        readonly private ClockInterface $clock,
    ) {
    }

    /**
     * Called by the menus' templates (`viewer_organizing.any`)
     */
    public function any(): bool
    {
        return $this->get()->isEmpty() === false;
    }

    public function leagues(): bool
    {
        return $this->get()->leagues;
    }

    /**
     * @return list<array{name: string, slug: string}>
     */
    public function organizations(): array
    {
        return $this->get()->organizations;
    }

    /**
     * A page that just read what the signed-in player organizes says what it saw - no statement
     */
    public function remember(PlayerOrganizing $organizing): void
    {
        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        if ($playerId !== null) {
            $this->store($playerId, $organizing);
            $this->answer = $organizing;
        }
    }

    public function reset(): void
    {
        $this->answer = null;
    }

    private function get(): PlayerOrganizing
    {
        if ($this->answer !== null) {
            return $this->answer;
        }

        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        if ($playerId === null) {
            return $this->answer = new PlayerOrganizing();
        }

        $remembered = $this->remembered($playerId);

        if ($remembered !== null) {
            return $this->answer = $remembered;
        }

        $this->answer = $this->getPlayerOrganizing->ofPlayer($playerId);
        $this->store($playerId, $this->answer);

        return $this->answer;
    }

    private function remembered(string $playerId): null|PlayerOrganizing
    {
        $memo = $this->session()?->get(self::SESSION_KEY);
        $now = $this->clock->now()->getTimestamp();

        if (
            is_array($memo) === false
            || ($memo['player'] ?? null) !== $playerId
            || is_bool($memo['leagues'] ?? null) === false
            || is_array($memo['organizations'] ?? null) === false
            || is_int($memo['until'] ?? null) === false
            || $memo['until'] <= $now
            // A clock that went back must not make the memo last
            || $memo['until'] > $now + self::REMEMBER_SOME_SECONDS
        ) {
            return null;
        }

        /** @var list<array{name: string, slug: string}> $organizations as store() wrote them */
        $organizations = $memo['organizations'];
        $organizing = new PlayerOrganizing($organizations, $memo['leagues'], ($memo['referees'] ?? false) === true);
        $route = $this->requestStack->getMainRequest()?->attributes->get('_route');

        if ($organizing->isEmpty() && is_string($route) && preg_match('/^league_(wizard|manage|list|new)/', $route) === 1) {
            return null;
        }

        return $organizing;
    }

    private function store(string $playerId, PlayerOrganizing $organizing): void
    {
        $this->session()?->set(self::SESSION_KEY, [
            'player' => $playerId,
            // Plain values: a session outlives a deploy, a class may not
            'organizations' => $organizing->organizations,
            'leagues' => $organizing->leagues,
            'referees' => $organizing->referees,
            'until' => $this->clock->now()->getTimestamp() + ($organizing->isEmpty() ? self::REMEMBER_NOTHING_SECONDS : self::REMEMBER_SOME_SECONDS),
        ]);
    }

    private function session(): null|SessionInterface
    {
        $request = $this->requestStack->getMainRequest();

        return $request !== null && $request->hasSession() ? $request->getSession() : null;
    }
}
