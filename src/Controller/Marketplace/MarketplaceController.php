<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Marketplace;

use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Query\GetMarketplaceEventsHintState;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\IsHintDismissed;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\HintType;
use SpeedPuzzling\Web\Value\MarketplaceEventsBanner;
use SpeedPuzzling\Web\Value\MissingSellSwapSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class MarketplaceController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private IsHintDismissed $isHintDismissed,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private GetMarketplaceEventsHintState $getMarketplaceEventsHintState,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/marketplace',
            'en' => '/en/marketplace',
            'es' => '/es/marketplace',
            'ja' => '/ja/marketplace',
            'fr' => '/fr/marketplace',
            'de' => '/de/marketplace',
        ],
        name: 'marketplace',
        methods: ['GET'],
    )]
    #[Route(
        path: [
            'cs' => '/marketplace/puzzle/{puzzleId}',
            'en' => '/en/marketplace/puzzle/{puzzleId}',
            'es' => '/es/marketplace/puzzle/{puzzleId}',
            'ja' => '/ja/marketplace/puzzle/{puzzleId}',
            'fr' => '/fr/marketplace/puzzle/{puzzleId}',
            'de' => '/de/marketplace/puzzle/{puzzleId}',
        ],
        name: 'marketplace_puzzle',
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $puzzleId = ''): Response
    {
        // One notice on the page (DESIGN.md "The One Notice Rule"), each once the one before is closed or done: an address our
        // e-mails don't reach, be careful, "Confirm your e-mail", the member's missing settings, the events
        $notice = HintType::MarketplaceDisclaimer;
        $missingSettings = null;
        $eventsHintState = null;
        $eventsBanner = null;
        // "Pick up at an event" is a filtered view of the marketplace - kept out of the index, links followed
        $eventFilter = $request->query->all()['event'] ?? '';

        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        if ($loggedPlayer !== null) {
            $dismissed = $this->isHintDismissed->dismissedAmong(
                $loggedPlayer->playerId,
                HintType::MarketplaceDisclaimer,
                HintType::MarketplaceSettingsChecklist,
                HintType::MarketplaceAtEvents,
            );
            $missingSettings = $loggedPlayer->activeMembership ? MissingSellSwapSettings::in($loggedPlayer->sellSwapListSettings) : null;

            $notice = match (true) {
                $loggedPlayer->emailUndeliverable !== null => null,
                in_array(HintType::MarketplaceDisclaimer, $dismissed, true) === false => HintType::MarketplaceDisclaimer,
                $loggedPlayer->emailNeedsAttention() => null,
                $missingSettings !== null && in_array(HintType::MarketplaceSettingsChecklist, $dismissed, true) === false => HintType::MarketplaceSettingsChecklist,
                in_array(HintType::MarketplaceAtEvents, $dismissed, true) === false => HintType::MarketplaceAtEvents,
                default => null,
            };

            // The events' state is asked for only when it is their turn
            if ($notice === HintType::MarketplaceAtEvents) {
                $eventsHintState = $this->getMarketplaceEventsHintState->forPlayer($loggedPlayer->playerId);
                $eventsBanner = $eventsHintState->banner($loggedPlayer->activeMembership);

                // "See what's coming" while already looking at it
                if (
                    $eventsBanner === MarketplaceEventsBanner::Buyer
                    && is_string($eventFilter)
                    && strtolower($eventFilter) === $eventsHintState->nearestEvent?->competitionId
                ) {
                    $eventsBanner = null;
                }
            }
        }

        $puzzleOverview = null;
        if ($puzzleId !== '' && Uuid::isValid($puzzleId)) {
            // A puzzle a competition keeps secret answers 404 to everybody but its organisers (SecretPuzzleAccess)
            $this->secretPuzzleAccess->assertVisible($puzzleId);

            try {
                $puzzleOverview = $this->getPuzzleOverview->byId($puzzleId);
            } catch (PuzzleNotFound) {
                // Puzzle not found, show generic marketplace
            }
        }

        if ($puzzleId !== '' && !Uuid::isValid($puzzleId)) {
            $puzzleId = '';
        }

        return $this->render('marketplace/index.html.twig', [
            'notice' => $notice,
            'page_notice_first' => $loggedPlayer !== null && $notice === HintType::MarketplaceDisclaimer,
            'missing_settings' => $missingSettings,
            'puzzle_id' => $puzzleId,
            'puzzle_overview' => $puzzleOverview,
            'events_banner' => $eventsBanner,
            'events_hint_state' => $eventsHintState,
            'noindex' => $eventFilter !== '',
        ]);
    }
}
