<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineAdvancePermission;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Query\CountOnlineJoiners;
use SpeedPuzzling\Web\Query\EventIsOnline;
use SpeedPuzzling\Web\Query\GetOnlineLinks;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvancePermissionRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Results\OnlineLinkRow;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineJoinLinks;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineLinkUrl;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimingRounds;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueDoor;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\OnlineAdvanceAccess;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The personal links of an online event (docs/features/online-competitions/README.md §5.4, contract §5 `online_links`):
 * its rounds with where each stands and the one thing to do there (OnlineTimingRounds), and one row per participant who
 * is going - name, linked profile, the link with a copy button, its QR code (the QR sheet of just that card), "New link"
 * (online_link_regenerate) - plus the CSV and the printable QR sheet of everybody. The join link's card is the Overview's
 * (OnlineJoinLinks, one QR code); no personal link's QR is drawn: the page stays light for hundreds of participants (one
 * statement for the rows, URLs built in PHP). **A reader only** - opening it never gives a link: people get theirs when online timing is turned on and when the organiser adds them (participants
 * sheet, import - OnlinePersonalLinks); anybody going still without one (e.g. a new person typed in at the results desk)
 * is counted, with "Create the missing links" (online_links_generate, POST) next to it. The partners of a join-link
 * pair/team compete on their captain's link and lack nothing. Organisers (ONLINE_ROUNDS_MANAGE). The links are secrets:
 * never cached.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineLinksController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly OnlineTimingRounds $onlineTimingRounds,
        private readonly OnlineRoundRepository $onlineRoundRepository,
        private readonly GetOnlineLinks $getOnlineLinks,
        private readonly OnlineLinkUrl $onlineLinkUrl,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly OnlineVenueRepository $venueRepository,
        private readonly CountOnlineJoiners $countOnlineJoiners,
        private readonly OnlineAdvancePermissionRepository $advancePermissionRepository,
        private readonly CompetitionParticipantRoundRepository $participantRoundRepository,
        private readonly VenueDoor $venueDoor,
        private readonly OnlineJoinLinks $onlineJoinLinks,
        private readonly OnlineStageSettingsRepository $stageSettingsRepository,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/odkazy',
            'en' => '/en/online-competitions/{competitionId}/links',
            'es' => '/es/online-competitions/{competitionId}/links',
            'ja' => '/ja/online-competitions/{competitionId}/links',
            'fr' => '/fr/online-competitions/{competitionId}/links',
            'de' => '/de/online-competitions/{competitionId}/links',
        ],
        name: 'online_links',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $competitionId): Response
    {
        // Loaded before the access check: a missing event (a deleted draft) is 404, not 403
        $competition = $this->competitionRepository->get($competitionId);
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);

        $competitionId = $competition->id->toString();

        $onlineRounds = $this->onlineRoundRepository->ofCompetition($competitionId);
        $onlineRoundIds = array_map(
            static fn (OnlineRound $onlineRound): string => $onlineRound->round->id->toString(),
            $onlineRounds,
        );
        // The intro names the camera only when a round films the puzzle (simple-timer rounds have none)
        $usesCamera = array_any($onlineRounds, static fn (OnlineRound $onlineRound): bool => $onlineRound->cameraMode !== OnlineCameraMode::None);
        $usesOnlineTiming = $onlineRoundIds !== [];
        // The one rule - an edition by its series
        $isOnline = EventIsOnline::of($competition);

        $rows = $this->getOnlineLinks->ofCompetition($competitionId, $this->retrieveLoggedUserProfile->getProfile()?->playerId);
        $going = array_values(array_filter($rows, static fn (OnlineLinkRow $row): bool => $row->waitlisted === false));

        // The organisation's online venue checks people in to this event (docs/features/online-competitions/venue.md §3)
        $organization = $competition->organization ?? $competition->series?->organization;
        $venue = $usesOnlineTiming && $organization !== null ? $this->venueRepository->findOfOrganization($organization->id->toString()) : null;

        $response = $this->render('online_rounds/links.html.twig', [
            'venue' => $venue,
            'competition' => $competition,
            // Its card's "Online timing settings": which rounds the join link offers and until when
            'join_link_round' => $onlineRoundIds[0] ?? null,
            'join_link' => $usesOnlineTiming ? $this->onlineJoinLinks->of(
                $competition->onlineJoinToken,
                joined: $competition->onlineJoinToken !== null ? $this->countOnlineJoiners->of($competitionId) : 0,
                // The venue's door rules the join link too (`online_rounds.join_link.<note>`)
                doorNote: $venue !== null && $competition->onlineJoinToken !== null ? $this->venueDoor->joinLinkNote($competition) : null,
            ) : null,
            'event_is_online' => $isOnline,
            'rounds' => $isOnline ? $this->onlineTimingRounds->of($competition, $onlineRoundIds) : [],
            'uses_online_timing' => $usesOnlineTiming,
            'uses_camera' => $usesCamera,
            'links' => array_map(fn (OnlineLinkRow $row): array => [
                'row' => $row,
                'url' => $row->token !== null ? $this->onlineLinkUrl->of($row->token) : null,
            ], $usesOnlineTiming ? $going : []),
            'waitlisted_count' => count($rows) - count($going),
            'missing_count' => $usesOnlineTiming ? count(array_filter($going, static fn (OnlineLinkRow $row): bool => $row->lacksLink())) : 0,
            'advance_rounds' => $this->advanceRounds($onlineRounds),
            'csrf_token_id' => RegenerateOnlineLinkController::CSRF_TOKEN_ID,
            // The "Stage and spectators" card (venue-parts.md §3 "As built: A0") - one read, only where online timing is used
            'stage_switches' => $usesOnlineTiming ? $this->stageSettingsRepository->switchesOf($competitionId) : null,
        ]);

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    /**
     * The rounds whose hosts tick who may solve them in advance (venue-parts.md §7) - ticked here, at the personal links
     *
     * @param list<OnlineRound> $onlineRounds
     * @return list<array{round: CompetitionRound, entered: list<string>, chosen: list<string>}>
     */
    private function advanceRounds(array $onlineRounds): array
    {
        $rounds = [];

        foreach ($onlineRounds as $onlineRound) {
            if ($onlineRound->advanceAccess !== OnlineAdvanceAccess::Chosen) {
                continue;
            }

            $rounds[] = [
                'round' => $onlineRound->round,
                'entered' => array_map(
                    static fn (CompetitionParticipantRound $entry): string => $entry->participant->id->toString(),
                    $this->participantRoundRepository->findByRound($onlineRound->round),
                ),
                'chosen' => array_map(
                    static fn (OnlineAdvancePermission $permission): string => $permission->participant->id->toString(),
                    $this->advancePermissionRepository->ofRound($onlineRound->round->id->toString()),
                ),
            ];
        }

        return $rounds;
    }
}
