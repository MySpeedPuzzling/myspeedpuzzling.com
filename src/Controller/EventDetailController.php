<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Exceptions\DraftNotVisible;
use SpeedPuzzling\Web\Query\CountCompetitionResults;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetCompetitionPageSections;
use SpeedPuzzling\Web\Query\GetEditionRounds;
use SpeedPuzzling\Web\Query\GetEventAttendance;
use SpeedPuzzling\Web\Query\GetEventOffers;
use SpeedPuzzling\Web\Query\GetOwnRoundsToday;
use SpeedPuzzling\Web\Query\GetEventUrlRedirect;
use SpeedPuzzling\Web\Query\GetPuzzleDifficulty;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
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
use SpeedPuzzling\Web\Value\EventUrlPath;
use SpeedPuzzling\Web\Value\FollowTarget;
use SpeedPuzzling\Web\Value\RoundTimezone;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class EventDetailController extends AbstractController
{
    public function __construct(
        readonly private GetEventUrlRedirect $getEventUrlRedirect,
        readonly private GetCompetitionEvents $getCompetitionEvents,
        readonly private GetEventAttendance $getEventAttendance,
        readonly private GetEventOffers $getEventOffers,
        readonly private GetOwnRoundsToday $getOwnRoundsToday,
        readonly private GetPuzzleDifficulty $getPuzzleDifficulty,
        readonly private GetEditionRounds $getEditionRounds,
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
            'cs' => '/eventy/{slug}',
            'en' => '/en/events/{slug}',
            'es' => '/es/eventos/{slug}',
            'ja' => '/ja/イベント/{slug}',
            'fr' => '/fr/evenements/{slug}',
            'de' => '/de/veranstaltungen/{slug}',
        ],
        name: 'event_detail',
    )]
    public function __invoke(
        // An edition's slug is unique only within its series - a standalone event holding the slug wins
        #[MapEntity(expr: 'repository.findOneBy({"slug": slug}, {"series": "DESC"})')] Competition $competition,
        #[CurrentUser] null|UserInterface $user,
        Request $request,
    ): Response {
        // A draft - its own flag, or an edition's series' - exists only for its team and admins
        // (docs/features/organizations/README.md "Drafts", P5). Checked before the edition redirect, which would tell the
        // draft's series URL; the voter is asked only for a draft, so a public page pays no statement for it
        if ($competition->isHiddenAsDraft() && $this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $competition->id->toString()) === false) {
            throw new DraftNotVisible();
        }

        if ($competition->series !== null && $competition->series->slug !== null && $competition->slug !== null) {
            // An event of this address that moved into a series wins over another series' edition of the same slug
            $moved = $this->getEventUrlRedirect->target(EventUrlPath::event($competition->slug));

            if ($moved !== null) {
                return $this->redirectToRoute($moved['route'], $moved['params'], Response::HTTP_MOVED_PERMANENTLY);
            }

            return $this->redirectToRoute('edition_detail', [
                'seriesSlug' => $competition->series->slug,
                'editionSlug' => $competition->slug,
            ], Response::HTTP_MOVED_PERMANENTLY);
        }

        $competitionId = $competition->id->toString();
        // Whether its Photos page has something to show rides on the same statement
        $competitionEvent = $this->getCompetitionEvents->byId($competitionId, withPhotos: true);
        $rounds = array_values($this->getEditionRounds->forCompetition($competitionId));
        $now = $this->clock->now();
        $eventTitle = EventTitle::forCompetition($competitionEvent, null, $rounds, $now);
        $isPubliclyVisible = $this->isCompetitionPubliclyVisible->check($competitionId);

        // Puzzles outside the rounds (tagged, else - without rounds - the ones people logged times for); a round's
        // puzzles are in its round on the timeline
        $puzzles = $this->eventPagePuzzles->resolve($competitionEvent, $rounds);

        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();

        $puzzleStatuses = $this->getUserPuzzleStatuses->byPlayerId($loggedPlayer?->playerId);

        // "Add a solve from this event" deep link: signed-in, the event is publicly visible (so the
        // add-time picker offers it) and it has already started — no times for an upcoming event.
        $canAddTime = $loggedPlayer !== null
            && $competitionEvent->startsAfter($now) === false
            && $isPubliclyVisible;

        // A draft reaches this line only for whoever may edit it (the check above): its round results pages are the team's
        // preview (docs/features/organizations/README.md "Drafts"), so are its results here - a public page reads nothing more
        $draftPreview = $competition->isHiddenAsDraft();

        // Round results pages of an event that is not public answer 404 (a draft's team excepted) - no links to them; only
        // rounds with something to show get one
        $resultsPerRound = ($isPubliclyVisible || $draftPreview) && array_any($rounds, static fn (EditionRoundDetail $round): bool => $round->slug !== null)
            ? $this->countCompetitionResults->perRound($competitionId, $competitionEvent->hasPublishedOfficialResults)
            : [];

        $reference = new CompetitionReference(name: $competitionEvent->name, slug: $competitionEvent->slug);

        $timeline = $this->roundsTimelineBuilder->build(
            event: $reference,
            competitionId: $competitionId,
            rounds: $rounds,
            isOnline: $competitionEvent->isOnline,
            isPublic: $isPubliclyVisible,
            resultsPerRound: $resultsPerRound,
            canAddTime: $canAddTime,
            dateFrom: $competitionEvent->dateFrom,
            dateTo: $competitionEvent->dateTo,
            now: $now,
            zone: RoundTimezone::resolve(null, $competitionEvent->locationCountryCode?->name),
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
        $eventResults = $this->eventPageResultsResolver->resolve($competitionEvent, $eventTitle, $rounds, $timeline, $competitionEvent->isOnline, $draftPreview);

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
            seriesSlug: null,
        );

        return $this->render('event_detail.html.twig', [
            'event' => $competitionEvent,
            'event_title' => $eventTitle,
            // Only a past event's meta description quotes the number of results
            'results_count' => $eventTitle->isPast ? $this->countCompetitionResults->forCompetition($competitionId, $competitionEvent->hasPublishedOfficialResults) : 0,
            'is_publicly_visible' => $isPubliclyVisible,
            'online' => $competitionEvent->isOnline,
            'event_place' => EventRowFactory::place($competitionEvent->isOnline, $competitionEvent->location, $competitionEvent->locationCountryCode, $request->getLocale()),
            // An anchor per round: the events page links a session (rounds on separate days) to #round-<id>
            'rounds' => $rounds,
            'timeline' => $timeline,
            'event_results' => $eventResults,
            'puzzles' => $puzzles,
            'difficulty_data' => $this->getPuzzleDifficulty->forPuzzleList(EventPagePuzzles::difficultyIds($rounds, $puzzles)),
            'puzzle_statuses' => $puzzleStatuses,
            'attendance' => $attendance,
            // "Add to my calendar": one statement, only for somebody going to an event that is not online and not over
            'own_calendar' => $this->ownEventCalendars->onPage($competitionId, $loggedPlayer?->playerId, $attendance, $isPubliclyVisible, $competitionEvent->isOnline, $eventTitle->isPast),
            'can_add_time' => $canAddTime,
            // "You're in it" on the viewer's own rounds of today, the running one as a card
            'own_rounds_today' => $this->getOwnRoundsToday->onEventPage($competitionId, $loggedPlayer?->playerId, $attendance, $timeline),
            // A competitor's online round is open: "Open my competition page" is the header's first and the page's one solid button
            'own_round_open' => $isPubliclyVisible && $this->competitorsOpenRound->onEventPage($competitionId, $attendance, $rounds),
            // A one-time event's star follows itself - not once it is over, only on a public page
            'follow_target' => $isPubliclyVisible && $eventTitle->isPast === false ? FollowTarget::competition($competitionId) : null,
            'following' => $attendance->isFollowing,
            'manage' => new ManageRef(ManageRef::KIND_COMPETITION, $competitionId, $competitionEvent->name),
            // Deleting the event from its ⋯ returns to the events page
            'delete_return' => $this->generateUrl('events'),
            // "Puzzles people bring": no statement on an event without a collection, two on one with it
            'event_collection' => $this->eventCollectionOnPage->ofEvent($competitionEvent, $loggedPlayer?->playerId),
            'event_offers' => $eventOffers,
            'event_offers_just_joined' => $justJoined,
            'partner_finder' => $partnerFinder,
            // "N of your times are not on your profile yet" (official-results.md): nothing is asked unless the viewer is
            // connected and results are published - null = not shown
            'own_times_to_add' => $this->ownOfficialTimes->countForEventPage($competitionEvent, $rounds, $competitionEvent->isOnline, $isPubliclyVisible, $attendance->isGoing, $loggedPlayer?->playerId),
            // "Were you there? Link my results" (creation-wizard.md "Backfill", entry points): no statement for a guest or
            // an event that has not started, one for a signed-in player - null = not shown
            'link_my_results' => $this->linkMyResultsEntry->count($competition, $competitionEvent, $rounds, $isPubliclyVisible, $loggedPlayer?->playerId, $now),
            // Organiser-written sections: queried only when one shows - a page without them runs what it ran before. Only
            // on a publicly visible event: nothing an organiser writes is published before the event is approved
            'page_sections' => $competitionEvent->hasPageSections && $isPubliclyVisible
                ? $this->getCompetitionPageSections->forCompetitionPage($competitionId)
                : [],
            // The byline (docs/features/organizations/README.md): "Organized by", "Who can enter"
            'organization' => $competitionEvent->organization,
            'eligibility' => $competitionEvent->eligibility,
            'event_types' => EventTypes::shownOf($competitionEvent->eventTypes),
            // The "Photos" card (docs/features/galleries.md §6.3) - its team also gets it on a page that is not public;
            // the voter is asked only then
            'photos_card' => $this->eventPhotosEntry->forEventPage(
                event: $competitionEvent,
                mayOpen: $isPubliclyVisible || $this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId),
                isPubliclyVisible: $isPubliclyVisible,
                photosUrl: $this->generateUrl('event_photos', ['slug' => (string) $competition->slug]),
                now: $now,
            ),
            'draft_state' => $competitionEvent->isDraft
                ? new DraftState(DraftState::KIND_COMPETITION, $competitionId, $competitionEvent->name, true)
                : null,
        ]);
    }
}
