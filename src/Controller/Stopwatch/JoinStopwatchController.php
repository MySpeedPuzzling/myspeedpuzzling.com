<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Stopwatch;

use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Query\GetStopwatchToJoin;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\StopwatchJoinAttempts;
use SpeedPuzzling\Web\Services\StopwatchJoinCode;
use SpeedPuzzling\Web\Services\StopwatchJoinPage;
use SpeedPuzzling\Web\Services\StopwatchTogether;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The address of a shared stopwatch's QR code (docs/features/stopwatch.md "The join address"): one for all languages, a
 * token of 32 lower-case hex characters. It shows what one would join and changes nothing, JoinStopwatchByCodeController does.
 *
 * Whoever has a code may join: the address is private like an account link's (OnlineTokenRedactor, PrivateAddress by the
 * name `{token}`), never cached (NativeAuthPageSubscriber) and never sent to another site. A code that opens nothing for this
 * person gets one and the same page, whatever the reason.
 */
final class JoinStopwatchController extends AbstractController
{
    /** Looser than a token on purpose: a link cut short or with something behind it gets the page of a dead code, not a bare 404 */
    public const string TOKEN = '[0-9a-zA-Z]{1,128}';

    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly GetStopwatchToJoin $getStopwatchToJoin,
        private readonly StopwatchJoinAttempts $attempts,
        private readonly StopwatchJoinPage $page,
        private readonly StopwatchTogether $stopwatchTogether,
    ) {
    }

    #[Route(
        path: '/s/{token}',
        name: 'stopwatch_join',
        requirements: ['token' => self::TOKEN],
        defaults: [NativeAuthPageSubscriber::ROUTE_DEFAULT => true, UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET'],
    )]
    public function __invoke(string $token, Request $request): Response
    {
        if ($this->stopwatchTogether->isOnForSomebody() === false || StopwatchJoinCode::looksLikeOne($token) === false || $this->attempts->areUsedUp($request)) {
            return $this->page->deadCode();
        }

        $codeHash = StopwatchJoinCode::hashOf($token);
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null && $this->getStopwatchToJoin->isCodeValid($codeHash)) {
            return $this->page->signInFirst($token);
        }

        $stopwatch = $player !== null ? $this->getStopwatchToJoin->byCode($codeHash, $player->playerId) : null;

        if ($stopwatch === null) {
            $this->attempts->countOne($request);

            return $this->page->deadCode();
        }

        if ($stopwatch->isOwner) {
            return $this->redirectToRoute('stopwatch', ['stopwatchId' => $stopwatch->stopwatchId]);
        }

        // Never sent on: an app asks for this address again on Back, and the same stopwatch would come back
        if ($stopwatch->isJoined) {
            return $this->page->joinedAlready($stopwatch);
        }

        return $this->page->show($stopwatch, $token);
    }
}
