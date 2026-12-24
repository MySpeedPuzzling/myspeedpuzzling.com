<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Message\DismissHint;
use SpeedPuzzling\Web\Query\GetGettingStartedProgress;
use SpeedPuzzling\Web\Query\GetPlayerReviewCounts;
use SpeedPuzzling\Web\Results\AboveTheContent;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedView;
use SpeedPuzzling\Web\Services\WhatStandsAboveTheContent;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\HintType;
use SpeedPuzzling\Web\Value\PlayerNotice;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

final class HubController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetGettingStartedProgress $getGettingStartedProgress,
        readonly private GetPlayerReviewCounts $getPlayerReviewCounts,
        readonly private MessageBusInterface $messageBus,
        readonly private HomeFeedView $homeFeedView,
        readonly private WhatStandsAboveTheContent $whatStandsAboveTheContent,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/hub',
            'en' => '/en/hub',
            'es' => '/es/centro',
            'ja' => '/ja/ハブ',
            'fr' => '/fr/hub',
            'de' => '/de/zentrale',
        ],
        name: 'hub',
    )]
    public function __invoke(Request $request): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $gettingStarted = null;
        $reviewCounts = null;
        $above = new AboveTheContent();

        if ($profile !== null) {
            // "Review your results" banner (docs/features/duplicate-results.md) - one query, signed-in players only;
            // without the first-try conflicts, which cost a pass over all the player's results (the profile has them)
            $reviewCounts = $this->getPlayerReviewCounts->forPlayer($profile->playerId, withFirstTryConflicts: false);

            $progress = $this->getGettingStartedProgress->forPlayer($profile);

            if ($progress->shouldBeShown()) {
                $gettingStarted = $progress;
            }

            // One notice above the feed, and in its season one card under it
            $above = $this->whatStandsAboveTheContent->onHome($profile, $reviewCounts, $gettingStarted);
        }

        $parameters = [
            'home_notice' => $above->notice?->name,
            'season_card' => $above->seasonCard?->name,
            'page_notice_first' => $above->notice?->goesBeforeConfirmingTheEmail() === true,
            'getting_started' => $gettingStarted,
            'review_counts' => $reviewCounts,
            // Open while the core action is still ahead of them; once the first puzzle is logged the
            // card steps back to one line, so it does not keep pushing the Hub off a phone screen
            'getting_started_folded' => $gettingStarted !== null && $gettingStarted->hasLoggedPuzzle,
        ];

        // Home is the catch-up feed (docs/features/home-feed/phase-2-feed.md), for everybody since 2026-12-09
        $response = $this->render('home_feed/feed.html.twig', [...$parameters, ...$this->homeFeedView->firstPage($request, $profile)]);

        if ($above->notice === PlayerNotice::GettingStartedRest && $gettingStarted?->isComplete() === true) {
            // Everything ticked: this render shows the "all set" state, and it is the last one
            $this->messageBus->dispatch(new DismissHint($profile->playerId, HintType::GettingStartedChecklist));
        }

        return $response;
    }
}
