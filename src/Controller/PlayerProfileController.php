<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Component\RecentActivity;
use SpeedPuzzling\Web\Services\WhatStandsAboveTheContent;
use SpeedPuzzling\Web\Query\GetAffiliateSupporters;
use SpeedPuzzling\Web\Query\GetGettingStartedProgress;
use SpeedPuzzling\Web\Query\GetPlayerGalleries;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetHiddenResults;
use SpeedPuzzling\Web\Query\GetPlayerReviewCounts;
use SpeedPuzzling\Web\Query\GetProfileCardFacts;
use SpeedPuzzling\Web\Query\GetRecentActivity;
use SpeedPuzzling\Web\Query\GetSharedResultPhotos;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\SharedResultPhotosStrip;
use SpeedPuzzling\Web\Services\ProfileLink\ProfileLinkPreview;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Xp\AchievementsToReveal;
use SpeedPuzzling\Web\Services\Xp\XpFeatureGate;
use SpeedPuzzling\Web\Value\PlayerResultsAddress;
use SpeedPuzzling\Web\Value\SharedResultPhotosPage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class PlayerProfileController extends AbstractController
{
    public function __construct(
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetAffiliateSupporters $getAffiliateSupporters,
        readonly private GetGettingStartedProgress $getGettingStartedProgress,
        readonly private GetPlayerReviewCounts $getPlayerReviewCounts,
        readonly private GetSharedResultPhotos $getSharedResultPhotos,
        readonly private GetPlayerGalleries $getPlayerGalleries,
        readonly private GetHiddenResults $getHiddenResults,
        readonly private GetProfileCardFacts $getProfileCardFacts,
        readonly private ProfileLinkPreview $profileLinkPreview,
        readonly private WhatStandsAboveTheContent $whatStandsAboveTheContent,
        readonly private GetRecentActivity $getRecentActivity,
        readonly private XpFeatureGate $xpFeatureGate,
        readonly private AchievementsToReveal $achievementsToReveal,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/profil-hrace/{playerId}',
            'en' => '/en/player-profile/{playerId}',
            'es' => '/es/perfil-jugador/{playerId}',
            'ja' => '/ja/プレイヤー-プロフィール/{playerId}',
            'fr' => '/fr/profil-joueur/{playerId}',
            'de' => '/de/spieler-profil/{playerId}',
        ],
        name: 'player_profile',
    )]
    public function __invoke(Request $request, string $playerId, #[CurrentUser] null|UserInterface $user): Response
    {
        // PlayerNotFound extends NotFoundHttpException and bubbles up as 404
        $player = $this->getPlayerProfile->byId($playerId);

        // The list of results stood here until December 2026: its saved and shared addresses keep their filters. Not for ever
        // (302): the plain address is this page
        if (PlayerResultsAddress::isAskedForBy($request)) {
            return $this->redirect($this->generateUrl('player_results', ['playerId' => $playerId]) . '?' . http_build_query($request->query->all()));
        }

        $loggedProfile = $this->retrieveLoggedUserProfile->getProfile();

        $affiliateSupporters = null;
        if ($player->isInReferralProgram()) {
            $affiliateSupporters = $this->getAffiliateSupporters->byPlayerId($player->playerId);
        }

        // A newcomer's own profile is mostly empty - the same "Getting started" card as on the Hub
        // gives it somewhere to go (docs/features/getting-started-guide.md)
        $gettingStarted = null;
        $reviewCounts = null;
        $ownNotice = null;
        if ($loggedProfile !== null && $loggedProfile->playerId === $player->playerId) {
            // "Review your results" banner (docs/features/duplicate-results.md) - only the owner pays for it
            $reviewCounts = $this->getPlayerReviewCounts->forPlayer($player->playerId);

            $progress = $this->getGettingStartedProgress->forPlayer($loggedProfile);

            if ($progress->shouldBeShown() && $progress->isComplete() === false) {
                $gettingStarted = $progress;
            }

            // One notice above the content
            $ownNotice = $this->whatStandsAboveTheContent->onOwnProfile($loggedProfile, $reviewCounts, $gettingStarted);
        }

        $isOwnProfile = $loggedProfile !== null && $loggedProfile->playerId === $player->playerId;

        // A hidden private profile says only that it is one: nothing of it is read
        $isHidden = $player->isPrivate && $isOwnProfile === false;
        $latestResults = $isHidden ? [] : $this->getRecentActivity->forPlayer($player->playerId, RecentActivity::ON_PROFILE);

        // The profile's photo row (docs/features/result-photos.md "As built: phase 3"): its first photos and the count in
        // one statement, none spent where it can show nothing: a profile shown masked has no results to show, and the row
        // is what others are shown - a private player's photos are shown to their allow list only, so their own view of
        // the profile has none
        $resultPhotos = $isHidden || ($isOwnProfile && $player->isPrivateProfile)
            ? SharedResultPhotosStrip::none()
            : $this->getSharedResultPhotos->stripOfPlayer($player->playerId, SharedResultPhotosPage::STRIP_LIMIT);

        // The galleries row (docs/features/galleries.md §6.3): read only when the profile's own statement found one for
        // this viewer (PlayerProfile::$hasProfileGalleries) - +0 statements otherwise; the owner's row with "New gallery"
        // and "My galleries" needs none
        $profileGalleries = $player->hasProfileGalleries ? $this->getPlayerGalleries->onProfile($player->playerId) : [];

        // "Hidden for now" (docs/features/hidden-results.md §6): the owner's own page only, and only when their own
        // profile row says one waits - +0 statements otherwise
        $hiddenResults = $isOwnProfile && $loggedProfile->hasHiddenResults ? $this->getHiddenResults->forPlayer($player->playerId) : [];

        // The link preview (docs/features/profile-link.md): the player's own privacy setting, never the viewer's
        $cardFacts = $this->getProfileCardFacts->ofProfile($player);

        return $this->render('player_profile.html.twig', [
            'link_description' => $this->profileLinkPreview->description($cardFacts, $request->getLocale()),
            'link_card_url' => $this->profileLinkPreview->cardUrl($cardFacts, $request->getLocale()),
            'result_photos' => $resultPhotos,
            'profile_galleries' => $profileGalleries,
            'own_notice' => $ownNotice?->name,
            'page_notice_first' => $ownNotice?->goesBeforeConfirmingTheEmail() === true,
            'getting_started' => $gettingStarted,
            'review_counts' => $reviewCounts,
            'hidden_results' => $hiddenResults,
            'player' => $player,
            'latest_results' => $latestResults,
            'has_achievements_row' => $isHidden === false && $this->hasAchievementsRow($player, $loggedProfile),
            'affiliate_supporters' => $affiliateSupporters,
        ]);
    }

    /**
     * The achievements page has no tab: AchievementsShowcase leads there with "Show all", and where it does not (the owner
     * without a membership, a member without any achievement yet) a row does. Same request, same achievements: no query more
     */
    private function hasAchievementsRow(PlayerProfile $player, null|PlayerProfile $viewer): bool
    {
        if ($this->xpFeatureGate->showsAchievementsOf($player, $viewer) === false) {
            return false;
        }

        return $player->activeMembership === false
            || ($viewer?->playerId !== $player->playerId && $this->achievementsToReveal->achievementsOf($player->playerId) === []);
    }
}
