<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\DraftNotVisible;
use SpeedPuzzling\Web\Query\CountCompetitionResults;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetCompetitionPageSections;
use SpeedPuzzling\Web\Query\GetCompetitionSeries;
use SpeedPuzzling\Web\Query\GetEditionRounds;
use SpeedPuzzling\Web\Query\GetEventAttendance;
use SpeedPuzzling\Web\Query\GetEventOffers;
use SpeedPuzzling\Web\Query\GetOwnRoundsToday;
use SpeedPuzzling\Web\Query\GetPuzzleDifficulty;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\CompetitionReference;
use SpeedPuzzling\Web\Results\DraftState;
use SpeedPuzzling\Web\Results\EditionRoundDetail;
use SpeedPuzzling\Web\Results\EventsPage\ManageRef;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\Calendar\OwnEventCalendars;
use SpeedPuzzling\Web\Services\EventDetail\EventPagePuzzles;
use SpeedPuzzling\Web\Services\EventDetail\EventPageResultsResolver;
use SpeedPuzzling\Web\Services\EventDetail\RoundsTimelineBuilder;
use SpeedPuzzling\Web\Services\EventJustJoinedFlash;
use SpeedPuzzling\Web\Services\EventCollection\EventCollectionOnPage;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosEntry;
use SpeedPuzzling\Web\Services\EventWizard\LinkMyResultsEntry;
use SpeedPuzzling\Web\Services\EventsPage\EventRowFactory;
use SpeedPuzzling\Web\Services\OnlineRounds\CompetitorsOpenRound;
use SpeedPuzzling\Web\Services\PartnerFinder\PartnerFinderCardResolver;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\RoundResults\OwnOfficialTimes;
use SpeedPuzzling\Web\Value\EventTitle;
use SpeedPuzzling\Web\Value\EventTypes;
use SpeedPuzzling\Web\Value\FollowTarget;
use SpeedPuzzling\Web\Value\RoundTimezone;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class EditionDetailController extends AbstractController
{
    public function __construct(
        readonly private CompetitionRepository $competitionRepository,
        readonly private GetCompetitionEvents $getCompetitionEvents,
        readonly private GetCompetitionSeries $getCompetitionSeries,
        readonly private GetEditionRounds $getEditionRounds,
        readonly private GetEventAttendance $getEventAttendance,
        readonly private GetEventOffers $getEventOffers,
        readonly private GetOwnRoundsToday $getOwnRoundsToday,
        readonly private GetPuzzleDifficulty $getPuzzleDifficulty,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        readonly private CountCompetitionResults $countCompetitionResults,
        readonly private GetCompetitionPageSections $getCompetitionPageSections,
        readonly private ClockInterface $clock,
        readonly private EventPagePuzzles $eventPagePuzzles,
        readonly private RoundsTimelineBuilder $roundsTimelineBuilder,
        readonly private PartnerFinderCardResolver $partnerFinderCardResolver,
        readonly private LinkMyResultsEntry $linkMyResultsEntry,
        readonly private OwnOfficialTimes $ownOfficialTimes,
        readonly private EventPageResultsResolver $eventPageResultsResolver,
        readonly private EventPhotosEntry $eventPhotosEntry,
        readonly private EventCollectionOnPage $eventCollectionOnPage,
        readonly private CompetitorsOpenRound $competitorsOpenRound,
        readonly private OwnEventCalendars $ownEventCalendars,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/serie/{seriesSlug}/{editionSlug}',
            'en' => '/en/series/{seriesSlug}/{editionSlug}',
            'es' => '/es/series/{seriesSlug}/{editionSlug}',
            'ja' => '/ja/series/{seriesSlug}/{editionSlug}',
            'fr' => '/fr/series/{seriesSlug}/{editionSlug}',
            'de' => '/de/series/{seriesSlug}/{editionSlug}',
        ],
        name: 'edition_detail',
    )]
    public function __invoke(
        string $seriesSlug,
        string $editionSlug,
        #[CurrentUser] null|UserInterface $user,
        Request $request,
    ): Response {
        $competition = $this->competitionRepository->getBySeriesAndEditionSlug($seriesSlug, $editionSlug);

        assert($competition->series !== null);

        $competitionId = $competition->id->toString();
        $seriesOverview = $this->getCompetitionSeries->byId($competition->series->id->toString());

        // A draft edition, or any edition of a draft series, exists only for its team and admins
        // (docs/features/organizations/README.md "Drafts", P5/P7) - before anything else is read. The series' flag comes
        // from the overview: the entity's series is a lazy proxy, reading it would cost a statement
        if (($competition->isDraft || $seriesOverview->isDraft) && $this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId) === false) {
            throw new DraftNotVisible();
        }

        // Whether its Photos page has something to show rides on the same statement
        $competitionEvent = $this->getCompetitionEvents->byId($competitionId, withPhotos: true);

        $rounds = array_values($this->getEditionRounds->forCompetition($competitionId));
        $now = $this->clock->now();
        $eventTitle = EventTitle::forCompetition($competitionEvent, $seriesOverview->name, $rounds, $now);

        // Puzzles outside the rounds (tagged, else - without rounds - the ones people logged times for)
        $puzzles = $this->eventPagePuzzles->resolve($competitionEvent, $rounds);

        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        $puzzleStatuses = $this->getUserPuzzleStatuses->byPlayerId($loggedPlayer?->playerId);

        // An edition of an unapproved or rejected series (or a rejected edition) is reachable at its URL,
        // but it is not public: no index, no "Add a solve" (the add-time picker would not offer it), no round results links
        $isPubliclyVisible = $this->isCompetitionPubliclyVisible->check($competitionId);

        // "Add a solve from this event" deep link: signed-in, the edition is publicly visible and it has
        // already started.
        $canAddTime = $loggedPlayer !== null
            && $competitionEvent->startsAfter($now) === false
            && $isPubliclyVisible;

        // A draft reaches this line only for whoever may edit it (the check above): its round results pages are the team's
        // preview (docs/features/organizations/README.md "Drafts"), so are its results here - a public page reads nothing more
        $draftPreview = $competition->isDraft || $seriesOverview->isDraft;

        // Round results links: only on a public page (or a draft's, for its team), only for rounds with something to show
        $resultsPerRound = ($isPubliclyVisible || $draftPreview) && array_any($rounds, static fn (EditionRoundDetail $round): bool => $round->slug !== null)
            ? $this->countCompetitionResults->perRound($competitionId, $competitionEvent->hasPublishedOfficialResults)
            : [];

        $reference = new CompetitionReference(
            name: $competitionEvent->name,
            slug: $competitionEvent->slug,
            seriesName: $seriesOverview->name,
            seriesSlug: $seriesOverview->slug,
        );

        $timeline = $this->roundsTimelineBuilder->build(
            event: $reference,
            competitionId: $competitionId,
            rounds: $rounds,
            isOnline: $seriesOverview->isOnline,
            isPublic: $isPubliclyVisible,
            resultsPerRound: $resultsPerRound,
            canAddTime: $canAddTime,
            dateFrom: $competitionEvent->dateFrom,
            dateTo: $competitionEvent->dateTo,
            now: $now,
            zone: RoundTimezone::resolve(null, $competitionEvent->locationCountryCode?->name, $seriesOverview->locationCountryCode?->name),
            standings: $competitionEvent->publishedStandings,
            hasBracket: $competitionEvent->hasBracket(),
            // The list answers outsiders only on a public event (CompetitorPageLoader::list()) - the voter is asked only
            // for an event that is not, so a public page pays no statement for it
            competitorPages: $competitionEvent->competitorPages
                && ($isPubliclyVisible || $this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId)),
            draftPreview: $draftPreview,
        );

        // One round with results: its whole table here; two or more: the latest finished round's top 3
        // (detail-pages.md "Results on the event page") - nothing is read before results exist
        $eventResults = $this->eventPageResultsResolver->resolve($competitionEvent, $eventTitle, $rounds, $timeline, $seriesOverview->isOnline, $draftPreview);

        // With the "Is this you?" card (participant-linking.md §6.1) - `?participant=` is a scanned name tag's (§6.4),
        // checked by the statement like any other candidate (+0 statements)
        $attendance = $this->getEventAttendance->forEvent(
            $competitionEvent,
            $loggedPlayer?->playerId,
            $isPubliclyVisible,
            withClaimMatch: true,
            focusParticipantId: $request->query->getString('participant') !== '' ? $request->query->getString('participant') : null,
        );

        // Marketplace card: one query on a marketplace event, none anywhere else (docs/features/marketplace/11-events.md)
        $eventOffers = $this->getEventOffers->forEventPage($competitionEvent, $isPubliclyVisible, $loggedPlayer?->playerId);
        // Right after "I'm going" - JoinCompetitionController::afterJoin() sets the flash on marketplace events only, and
        // every event with a partner finder is one: taken once, for both cards
        $justJoined = $eventOffers !== null && EventJustJoinedFlash::take($request, $competitionId);

        // Partner finder (docs/features/partner-finder.md "Part B"): no query where the event cannot have one, none for a
        // guest (a plain link), one for a signed-in player
        $partnerFinder = $this->partnerFinderCardResolver->forEventPage(
            event: $competitionEvent,
            rounds: $rounds,
            isPubliclyVisible: $isPubliclyVisible,
            viewerPlayerId: $loggedPlayer?->playerId,
            attendance: $attendance,
            justJoined: $justJoined,
            seriesSlug: $seriesOverview->slug,
        );

        return $this->render('edition_detail.html.twig', [
            'series' => $seriesOverview,
            'event' => $competitionEvent,
            'event_title' => $eventTitle,
            // Only a past edition's meta description quotes the number of results
            'results_count' => $eventTitle->isPast ? $this->countCompetitionResults->forCompetition($competitionId, $competitionEvent->hasPublishedOfficialResults) : 0,
            'is_publicly_visible' => $isPubliclyVisible,
            'online' => $seriesOverview->isOnline,
            'event_place' => EventRowFactory::place(
                $seriesOverview->isOnline,
                $competitionEvent->location ?? $seriesOverview->location,
                $competitionEvent->locationCountryCode ?? $seriesOverview->locationCountryCode,
                $request->getLocale(),
            ),
            'rounds' => $rounds,
            'timeline' => $timeline,
            'event_results' => $eventResults,
            'puzzles' => $puzzles,
            'difficulty_data' => $this->getPuzzleDifficulty->forPuzzleList(EventPagePuzzles::difficultyIds($rounds, $puzzles)),
            'puzzle_statuses' => $puzzleStatuses,
            'can_add_time' => $canAddTime,
            // "You're in it" on the viewer's own rounds of today, the running one as a card
            'own_rounds_today' => $this->getOwnRoundsToday->onEventPage($competitionId, $loggedPlayer?->playerId, $attendance, $timeline),
            // A competitor's online round is open: "Open my competition page" is the header's first and the page's one solid button
            'own_round_open' => $isPubliclyVisible && $this->competitorsOpenRound->onEventPage($competitionId, $attendance, $rounds),
            'attendance' => $attendance,
            // "Add to my calendar": one statement, only for somebody going to an event that is not online and not over
            'own_calendar' => $this->ownEventCalendars->onPage($competitionId, $loggedPlayer?->playerId, $attendance, $isPubliclyVisible, $seriesOverview->isOnline, $eventTitle->isPast),
            // An edition's star follows its series - only on a public page
            'follow_target' => $isPubliclyVisible ? FollowTarget::series($seriesOverview->id) : null,
            'following' => $attendance->isFollowing,
            'manage' => new ManageRef(ManageRef::KIND_COMPETITION, $competitionId, $reference->displayName()),
            // Deleting the edition from its ⋯ returns to the series page
            'delete_return' => $seriesOverview->slug !== null
                ? $this->generateUrl('competition_series_detail', ['slug' => $seriesOverview->slug])
                : $this->generateUrl('events'),
            // "Puzzles people bring": no statement on an event without a collection, two on one with it
            'event_collection' => $this->eventCollectionOnPage->ofEvent($competitionEvent, $loggedPlayer?->playerId),
            'event_offers' => $eventOffers,
            'event_offers_just_joined' => $justJoined,
            'partner_finder' => $partnerFinder,
            // "N of your times are not on your profile yet" (official-results.md): nothing is asked unless the viewer is
            // connected and results are published - null = not shown
            'own_times_to_add' => $this->ownOfficialTimes->countForEventPage($competitionEvent, $rounds, $seriesOverview->isOnline, $isPubliclyVisible, $attendance->isGoing, $loggedPlayer?->playerId),
            // "Were you there? Link my results" (creation-wizard.md "Backfill", entry points): no statement for a guest or
            // an event that has not started, one for a signed-in player - null = not shown
            'link_my_results' => $this->linkMyResultsEntry->count($competition, $competitionEvent, $rounds, $isPubliclyVisible, $loggedPlayer?->playerId, $now),
            // Organiser-written sections: queried only when one shows - a page without them runs what it ran before. Only
            // on a publicly visible event: nothing an organiser writes is published before the event is approved
            'page_sections' => $competitionEvent->hasPageSections && $isPubliclyVisible
                ? $this->getCompetitionPageSections->forCompetitionPage($competitionId)
                : [],
            // The byline (docs/features/organizations/README.md): an edition is organized by its series' organization,
            // "Who can enter" is its own, else its series'
            'organization' => $seriesOverview->organization,
            'eligibility' => $competitionEvent->eligibility ?? $seriesOverview->eligibility,
            'event_types' => EventTypes::shownOf($competitionEvent->eventTypes ?? $seriesOverview->eventTypes),
            // The edition is a draft and/or its series is one (P7)
            // The "Photos" card (docs/features/galleries.md §6.3) - its team also gets it on a page that is not public;
            // the voter is asked only then
            'photos_card' => $this->eventPhotosEntry->forEventPage(
                event: $competitionEvent,
                mayOpen: $isPubliclyVisible || $this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId),
                isPubliclyVisible: $isPubliclyVisible,
                photosUrl: $this->generateUrl('edition_photos', ['seriesSlug' => $seriesSlug, 'editionSlug' => $editionSlug]),
                now: $now,
            ),
            'draft_state' => $competition->isDraft || $seriesOverview->isDraft
                ? new DraftState(
                    kind: DraftState::KIND_COMPETITION,
                    id: $competitionId,
                    name: $competitionEvent->name,
                    isDraft: $competition->isDraft,
                    seriesId: $seriesOverview->isDraft ? $seriesOverview->id : null,
                    seriesName: $seriesOverview->isDraft ? $seriesOverview->name : null,
                )
                : null,
        ]);
    }
}
