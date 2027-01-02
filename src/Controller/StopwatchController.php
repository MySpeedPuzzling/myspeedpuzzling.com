<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\GetStopwatchInvitations;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\SecretPuzzleRefusalMessage;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetResultSavedFromStopwatch;
use SpeedPuzzling\Web\Query\GetSharedStopwatch;
use SpeedPuzzling\Web\Query\GetStopwatch;
use SpeedPuzzling\Web\Query\GetStopwatchMilestones;
use SpeedPuzzling\Web\Query\GetStopwatchParty;
use SpeedPuzzling\Web\Query\GetStopwatchPeople;
use SpeedPuzzling\Web\Query\GetStopwatchToJoin;
use SpeedPuzzling\Web\Results\JoinedStopwatch;
use SpeedPuzzling\Web\Results\StopwatchDetail;
use SpeedPuzzling\Web\Results\StopwatchPartyGoingOn;
use SpeedPuzzling\Web\Services\LiveCard\StopwatchCards;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SharedStopwatchViews;
use SpeedPuzzling\Web\Services\StopwatchJoinPage;
use SpeedPuzzling\Web\Services\StopwatchSameClock;
use SpeedPuzzling\Web\Services\StopwatchTogether;
use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class StopwatchController extends AbstractController
{
    public function __construct(
        readonly private GetStopwatch $getStopwatch,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private GetStopwatchMilestones $getStopwatchMilestones,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private SecretPuzzleRefusalMessage $secretPuzzleRefusalMessage,
        readonly private PlatformDetector $platformDetector,
        readonly private StopwatchCards $stopwatchCards,
        readonly private GetStopwatchPeople $getStopwatchPeople,
        readonly private StopwatchTogether $stopwatchTogether,
        readonly private GetStopwatchToJoin $getStopwatchToJoin,
        readonly private StopwatchJoinPage $stopwatchJoinPage,
        readonly private GetStopwatchParty $getStopwatchParty,
        readonly private GetStopwatchInvitations $getStopwatchInvitations,
        readonly private GetResultSavedFromStopwatch $getResultSavedFromStopwatch,
        readonly private GetSharedStopwatch $getSharedStopwatch,
        readonly private SharedStopwatchViews $sharedStopwatchViews,
        readonly private StopwatchSameClock $stopwatchSameClock,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/stopky/{stopwatchId}',
            'en' => '/en/stopwatch/{stopwatchId}',
            'es' => '/es/cronometro/{stopwatchId}',
            'ja' => '/ja/ストップウォッチ/{stopwatchId}',
            'fr' => '/fr/chronometre/{stopwatchId}',
            'de' => '/de/stoppuhr/{stopwatchId}',
        ],
        name: 'stopwatch',
    )]
    #[Route(
        path: [
            'cs' => '/puzzle-stopky/{puzzleId}',
            'en' => '/en/puzzle-stopwatch/{puzzleId}',
            'es' => '/es/cronometro-puzzle/{puzzleId}',
            'ja' => '/ja/パズル-ストップウォッチ/{puzzleId}',
            'fr' => '/fr/puzzle-chronometre/{puzzleId}',
            'de' => '/de/puzzle-stoppuhr/{puzzleId}',
        ],
        name: 'stopwatch_puzzle',
    )]
    public function __invoke(Request $request, #[CurrentUser] UserInterface $user, null|string $stopwatchId = null, null|string $puzzleId = null): Response
    {
        // A puzzle a competition keeps secret answers 404 to everybody but its organisers (SecretPuzzleAccess)
        if ($puzzleId !== null) {
            $this->secretPuzzleAccess->assertVisible($puzzleId);
        }

        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        $activePuzzle = null;
        $activeStopwatch = null;
        $milestones = [];
        $soloTimes = [];

        if ($stopwatchId !== null) {
            try {
                $activeStopwatch = $this->getStopwatch->usedBy($stopwatchId, $player->playerId);
                $puzzleId = $activeStopwatch->puzzleId;

                // A stopwatch on a puzzle a competition keeps secret from this player shows no puzzle
                if ($puzzleId !== null && $this->secretPuzzleAccess->isHiddenFromViewer($puzzleId)) {
                    $puzzleId = null;
                }
            } catch (StopwatchNotFound) {
                // Asked only now: the page of one's own stopwatch does not wait for it
                $toJoin = $this->getStopwatchToJoin->byId($stopwatchId, $player->playerId);

                // It runs and everybody has their own clock: the address the code led to leads on to theirs
                if ($toJoin?->ownStopwatchId !== null) {
                    return $this->redirectToRoute('stopwatch', ['stopwatchId' => $toJoin->ownStopwatchId]);
                }

                if ($toJoin !== null) {
                    return $this->stopwatchJoinPage->show($toJoin);
                }

                // Deleted, taken off its list, a block, never there: one sentence for all of them, it must not say which
                if ($this->stopwatchTogether->isOn()) {
                    $this->addFlash('info', $this->translator->trans('stopwatch_people.gone'));
                }

                return $this->redirectToRoute('stopwatch');
            }
        }

        // Everybody at their own pace: the others under this player's clock
        $party = $activeStopwatch?->partyId !== null
            ? $this->getStopwatchParty->ofPlayer($activeStopwatch->partyId, $player->playerId, $user->getUserIdentifier())
            : null;

        // One clock on several phones: what it says now, and the others under it as this player may see them
        $shared = $activeStopwatch?->kind === StopwatchKind::Together
            ? $this->sharedStopwatchViews->ofPlayer($activeStopwatch->stopwatchId, $player->playerId, $user->getUserIdentifier())
            : null;

        // They left it, or were taken out, in this very moment
        if ($activeStopwatch?->kind === StopwatchKind::Together && $shared === null) {
            return $this->redirectToRoute('stopwatch');
        }

        $stopwatches = $this->getStopwatch->allForPlayer($player->playerId);
        $joined = $this->stopwatchSameClock->isOnForSomebody() ? $this->getStopwatch->joinedBy($player->playerId) : [];

        // Who solves with the player, of this stopwatch and of every other one of theirs on the page (one query). Not of one they joined:
        // these are the names its owner sees
        $people = $this->getStopwatchPeople->ofStopwatches(array_values(array_unique(array_filter([
            $shared === null ? $activeStopwatch?->stopwatchId : null,
            ...array_map(static fn (StopwatchDetail $stopwatch): string => $stopwatch->stopwatchId, $stopwatches),
        ]))));
        $isAlone = $shared !== null
            ? $shared->others() === []
            : $activeStopwatch === null || isset($people[$activeStopwatch->stopwatchId]) === false;
        $isSoloTime = $activeStopwatch === null || $activeStopwatch->isSoloTime(hasPeople: $isAlone === false);

        $secretPuzzleNotice = null;

        if ($puzzleId !== null) {
            // Its organisers may time a secret puzzle, but save the time only after the reveal - told before they start
            try {
                $this->secretPuzzleAccess->assertWritableByViewer($puzzleId);
            } catch (PuzzleNotRevealedYet $refusal) {
                $secretPuzzleNotice = $this->secretPuzzleRefusalMessage->timesAfterReveal($refusal);
            }

            $activePuzzle = $this->getPuzzleOverview->byId($puzzleId);

            // The rank and the names to catch up with are for members: nobody else gets them, not even in the page's source.
            // They are solo times, so a stopwatch with one result for several people has none
            if ($player->activeMembership && $isSoloTime) {
                $milestones = $this->getStopwatchMilestones->forPuzzleAndPlayer($puzzleId, $player->playerId);
                $soloTimes = $this->getStopwatchMilestones->allSoloTimesForPuzzle($puzzleId);
            }
        }

        // Their own part is saved: no clock any more, the list stays. Its puzzle may be secret from them by now: then it is not named
        if ($party !== null && $activeStopwatch->status === StopwatchStatus::Finished) {
            return $this->render('stopwatch_people/party_saved.html.twig', [
                'stopwatch' => $activeStopwatch,
                'puzzle' => $activePuzzle,
                'party' => $party,
                'result_id' => $puzzleId !== null ? $this->getResultSavedFromStopwatch->idOf($player->playerId, $puzzleId, $activeStopwatch->day()) : null,
            ]);
        }

        // Somebody saved the result of the one clock: for everybody in it there is only the way to that result
        if ($shared !== null && $activeStopwatch->status === StopwatchStatus::Finished) {
            return $this->render('stopwatch_people/together_saved.html.twig', [
                'stopwatch' => $activeStopwatch,
                'puzzle' => $activePuzzle,
                'shared' => $shared,
                'result' => $this->getSharedStopwatch->savedResult($activeStopwatch->stopwatchId),
            ]);
        }

        // Only beside a fresh one: there nothing else says that the others still puzzle, and nobody's clock waits for it
        $goingOn = $stopwatchId === null && $this->stopwatchTogether->isOn() ? $this->getStopwatchParty->goingOnWithout($player->playerId) : [];

        $joinedStopwatches = array_map(static fn (JoinedStopwatch $one): StopwatchDetail => $one->stopwatch, $joined);

        // The list names each stopwatch's puzzle - never one a competition keeps secret from this player (one query)
        $hiddenPuzzleIds = $this->secretPuzzleAccess->hiddenFromViewerAmong(array_values(array_filter(
            array_map(static fn (StopwatchDetail|StopwatchPartyGoingOn $stopwatch): null|string => $stopwatch->puzzleId, [...$stopwatches, ...$joinedStopwatches, ...$goingOn]),
        )));

        // The Stopwatch tab opens the running stopwatch, a puzzle's stopwatch the one running for that puzzle. "New
        // stopwatch" (?new=1) and another puzzle's Start show a fresh one: puzzlers time several puzzles side by side. One they only
        // joined comes after their own
        if ($stopwatchId === null && $request->query->has('new') === false) {
            foreach ([...$stopwatches, ...$joinedStopwatches] as $stopwatch) {
                if ($stopwatch->status === StopwatchStatus::Running && ($puzzleId === null || $stopwatch->puzzleId === $puzzleId)) {
                    return $this->redirectToRoute('stopwatch', [
                        'stopwatchId' => $stopwatch->stopwatchId,
                    ]);
                }
            }
        }

        return $this->render('stopwatch.html.twig', [
            'invitations' => $stopwatchId === null && $this->stopwatchTogether->isOn() ? $this->getStopwatchInvitations->ofPlayer($player->playerId) : [],
            'active_stopwatch' => $activeStopwatch,
            'stopwatches' => $joined === [] ? $stopwatches : self::runningFirst(array_values([...$stopwatches, ...$joinedStopwatches])),
            'joined' => array_combine(array_map(static fn (JoinedStopwatch $one): string => $one->stopwatch->stopwatchId, $joined), $joined),
            'active_puzzle' => $activePuzzle,
            'milestones' => $milestones,
            'solo_times' => $soloTimes,
            'secret_puzzle_notice' => $secretPuzzleNotice,
            'hidden_puzzle_ids' => $hiddenPuzzleIds,
            'people' => $people,
            'is_alone' => $isAlone,
            'is_solo_time' => $isSoloTime,
            'together' => $this->stopwatchTogether->isOn(),
            'party' => $party,
            'shared' => $shared,
            // Somebody may join the player's own one at any moment: its page then goes on as that of a shared clock
            'may_be_joined' => $activeStopwatch?->kind === StopwatchKind::Own && $this->stopwatchSameClock->isOnForPlayer($player),
            'going_on' => $goingOn,
            'live_card' => $this->platformDetector->hasBridgeComponent(PlatformDetector::LIVE_CARD_COMPONENT)
                ? $this->stopwatchCards->forPage($player->playerId, $activeStopwatch !== null ? [...$stopwatches, ...$joinedStopwatches, $activeStopwatch] : [...$stopwatches, ...$joinedStopwatches], $activePuzzle, $isSoloTime)
                : null,
        ]);
    }

    /**
     * The order of the shelf (GetStopwatch), for two lists in one
     *
     * @param list<StopwatchDetail> $stopwatches
     * @return list<StopwatchDetail>
     */
    private static function runningFirst(array $stopwatches): array
    {
        usort($stopwatches, static fn (StopwatchDetail $one, StopwatchDetail $other): int => [$other->status === StopwatchStatus::Running, $other->lastActivity()]
            <=> [$one->status === StopwatchStatus::Running, $one->lastActivity()]);

        return $stopwatches;
    }
}
