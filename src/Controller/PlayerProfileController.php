<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Component\RecentActivity;
use SpeedPuzzling\Web\Services\WhatStandsAboveTheContent;
use SpeedPuzzling\Web\Query\CountEventsOfPlayer;
use SpeedPuzzling\Web\Query\GetAffiliateSupporters;
use SpeedPuzzling\Web\Query\GetGettingStartedProgress;
use SpeedPuzzling\Web\Query\GetPlayerCard;
use SpeedPuzzling\Web\Query\GetPlayerGalleries;
use SpeedPuzzling\Web\Query\GetPlayerMonths;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetProfileNumbers;
use SpeedPuzzling\Web\Query\GetProfilePeople;
use SpeedPuzzling\Web\Query\GetHiddenResults;
use SpeedPuzzling\Web\Query\GetPlayerReviewCounts;
use SpeedPuzzling\Web\Query\GetProfileCardFacts;
use SpeedPuzzling\Web\Query\GetRecentActivity;
use SpeedPuzzling\Web\Query\GetSharedResultPhotos;
use SpeedPuzzling\Web\Results\ProfileNumbers;
use SpeedPuzzling\Web\Results\SharedResultPhotosStrip;
use SpeedPuzzling\Web\Services\NewestResultFact;
use SpeedPuzzling\Web\Services\ProfileLink\ProfileLinkPreview;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Xp\AchievementsOfProfile;
use SpeedPuzzling\Web\Value\PlayerCardActions;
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
        readonly private GetPlayerCard $getPlayerCard,
        readonly private GetPlayerMonths $getPlayerMonths,
        readonly private CountEventsOfPlayer $countEventsOfPlayer,
        readonly private GetProfileNumbers $getProfileNumbers,
        readonly private GetProfilePeople $getProfilePeople,
        readonly private NewestResultFact $newestResultFact,
        readonly private AchievementsOfProfile $achievementsOfProfile,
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

        $isOwnProfile = $loggedProfile !== null && $loggedProfile->playerId === $player->playerId;

        // Who came through somebody's link; one's own are on the referral page
        $affiliateSupporters = null;
        if ($isOwnProfile === false && $player->isInReferralProgram()) {
            $affiliateSupporters = $this->getAffiliateSupporters->byPlayerId($player->playerId);
        }

        // A newcomer's own profile is mostly empty - the same "Getting started" card as on the Hub
        // gives it somewhere to go (docs/features/getting-started-guide.md)
        $gettingStarted = null;
        $reviewCounts = null;
        $ownNotice = null;
        if ($isOwnProfile) {
            // "Review your results" banner (docs/features/duplicate-results.md) - only the owner pays for it
            $reviewCounts = $this->getPlayerReviewCounts->forPlayer($player->playerId);

            $progress = $this->getGettingStartedProgress->forPlayer($loggedProfile);

            if ($progress->shouldBeShown() && $progress->isComplete() === false) {
                $gettingStarted = $progress;
            }

            // One notice above the content
            $ownNotice = $this->whatStandsAboveTheContent->onOwnProfile($loggedProfile, $reviewCounts, $gettingStarted);
        }

        // A hidden private profile says only that it is one: nothing of it is read
        $isHidden = $player->isPrivate && $isOwnProfile === false;
        // The owner's go by the day of saving, the proof that it worked; others read them by the day they were solved
        $latestResults = $isHidden ? [] : $this->getRecentActivity->forPlayer($player->playerId, RecentActivity::ON_PROFILE, byDaySolved: $isOwnProfile === false);

        // The profile's photo row (docs/features/result-photos.md "As built: phase 3"): its first photos and the count in
        // one statement, none spent where it can show nothing: a profile shown masked has no results to show, and the row
        // is what others are shown - a private player's photos are shown to their allow list only, so their own view of
        // the profile has none
        $resultPhotos = $isHidden || ($isOwnProfile && $player->isPrivateProfile)
            ? SharedResultPhotosStrip::none()
            : $this->getSharedResultPhotos->stripOfPlayer($player->playerId, SharedResultPhotosPage::STRIP_LIMIT);

        // The galleries row (docs/features/galleries.md §6.3): read only when the profile's own statement found one for
        // this viewer (PlayerProfile::$hasProfileGalleries) - +0 statements otherwise
        $profileGalleries = $player->hasProfileGalleries ? $this->getPlayerGalleries->onProfile($player->playerId) : [];

        // "Hidden for now" (docs/features/hidden-results.md §6): the owner's own page only, and only when their own
        // profile row says one waits - +0 statements otherwise
        $hiddenResults = $isOwnProfile && $loggedProfile->hasHiddenResults ? $this->getHiddenResults->forPlayer($player->playerId) : [];

        // Read fresh (docs/features/player-profile.md). With one result the owner has nothing to count people for yet
        $numbers = $latestResults !== [] ? $this->getProfileNumbers->of($player->playerId) : new ProfileNumbers([]);
        $people = $isOwnProfile && count($latestResults) > 1 ? $this->getProfilePeople->ofOwner($player->playerId) : null;
        $fact = $isOwnProfile && $latestResults !== []
            ? $this->newestResultFact->of($player->playerId, $latestResults[array_key_first($latestResults)], $numbers->all())
            : null;
        $bothSolved = $loggedProfile !== null && $isOwnProfile === false && $latestResults !== []
            ? $this->getPlayerCard->byPlayerId($player->playerId, withActivity: false, viewerId: $loggedProfile->playerId)->bothSolvedCount
            : 0;

        $achievements = $isHidden ? null : $this->achievementsOfProfile->rowFor($player, $loggedProfile);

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
            'numbers' => $numbers,
            'people' => $people,
            'months' => $isOwnProfile && count($latestResults) > 1 ? $this->getPlayerMonths->latest($player->playerId) : [],
            'fact' => $fact,
            'achievements' => $achievements,
            // "Add a time" up to the first result, "Reveal them" while new achievements wait: the header's Share is white then
            'has_coral_button' => $isOwnProfile && (count($latestResults) < 2 || ($achievements !== null && $achievements->toReveal > 0)),
            'events' => $isOwnProfile === false && $latestResults !== [] ? $this->countEventsOfPlayer->attended($player->playerId) : 0,
            'both_solved' => $bothSolved,
            'compared_with' => $bothSolved > 0 ? PlayerCardActions::decide($player, $loggedProfile)->comparedWith : null,
            'affiliate_supporters' => $affiliateSupporters,
        ]);
    }
}
