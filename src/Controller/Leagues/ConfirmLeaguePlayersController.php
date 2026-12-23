<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\ParticipantImportPreviewStale;
use SpeedPuzzling\Web\Message\ApplyParticipantSheetChanges;
use SpeedPuzzling\Web\Message\ConfirmParticipantLinks;
use SpeedPuzzling\Web\Query\GetParticipantsToConfirm;
use SpeedPuzzling\Web\Results\AppliedParticipantSheetChanges;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\ParticipantsSheetLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\SheetChangeGroup;
use SpeedPuzzling\Web\Value\SheetChangeStatus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A player who picked their own name from an event's list, judged by the organiser (docs/features/leagues/puzzle-plan.md
 * "Confirming a picked name"): "Confirm" (ConfirmParticipantLinks) or "Not this person" - the participants sheet's own
 * unlink, a refused pair. The form names the people as `people[]` = "participant id:key" (ParticipantToConfirm::formValue()), so only the
 * link the organiser saw is decided; each one's event must be theirs to edit. From the puzzle plan, or with `entrantId` from the teams page.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ConfirmLeaguePlayersController extends AbstractController
{
    // Where the plan's page lands after it
    public const string LIST = 'names-to-confirm';
    public const string NOT_THIS_PERSON = 'not_this_person';

    public function __construct(
        private readonly GetParticipantsToConfirm $getParticipantsToConfirm,
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly ParticipantsSheetLiveUpdates $sheetLiveUpdates,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/tymy/potvrdit-hrace',
            'en' => '/en/manage-league/{leagueId}/teams/confirm-players',
            'es' => '/es/manage-league/{leagueId}/teams/confirm-players',
            'ja' => '/ja/manage-league/{leagueId}/teams/confirm-players',
            'fr' => '/fr/manage-league/{leagueId}/teams/confirm-players',
            'de' => '/de/manage-league/{leagueId}/teams/confirm-players',
        ],
        name: 'league_confirm_players',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_MANAGE, $leagueId);
        $actingPlayerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        if ($actingPlayerId === null || $this->isCsrfTokenValid('league-confirm-players-' . $leagueId, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $asked = [];

        foreach ($request->request->all('people') as $pair) {
            [$participantId, $key] = explode(':', strtolower(is_string($pair) ? $pair : ''), 2) + ['', ''];

            if (Uuid::isValid($participantId)) {
                $asked[$participantId] = $key;
            }
        }

        $byEvent = [];
        $playerOf = [];

        foreach ($this->getParticipantsToConfirm->byIds(array_keys($asked)) as $participantId => $person) {
            $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $person->competitionId);

            if (hash_equals($person->key, $asked[$participantId])) {
                $byEvent[$person->competitionId][] = ['participantId' => $participantId, 'playerId' => $person->playerId];
                $playerOf[$participantId] = $person->playerId;
            }
        }

        $notThem = $request->request->getString('answer') === self::NOT_THIS_PERSON;
        $done = [];

        foreach ($byEvent as $competitionId => $people) {
            $changed = $notThem ? $this->unlink($competitionId, $people, $actingPlayerId) : $this->confirm($competitionId, $people, $actingPlayerId);
            $done = [...$done, ...$changed];

            if ($changed !== []) {
                $this->sheetLiveUpdates->changedAfterResponse($competitionId);
            }
        }

        if ($notThem && $done !== []) {
            // The public table links the player no more
            $this->leagueLiveUpdates->changed($leagueId);
        }

        $players = count(array_unique(array_intersect_key($playerOf, array_flip($done))));

        if ($players > 0) {
            $this->addFlash('success', $this->translator->trans('league_link.confirm.flash.' . ($notThem ? 'not_them' : 'confirmed'), ['%count%' => $players]));
        }

        $teamId = strtolower($request->request->getString('entrantId'));

        if (count($done) < count($asked) || $asked === []) {
            // Read at the top of the page: no landing
            $this->addFlash('warning', $this->translator->trans('league_link.confirm.flash.changed'));
        } else {
            $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, Uuid::isValid($teamId) ? 'team-' . $teamId : self::LIST);
        }

        return $this->redirectToRoute(Uuid::isValid($teamId) ? 'league_teams' : 'league_puzzle_plan', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
    }

    /**
     * @param list<array{participantId: string, playerId: string}> $people
     * @return list<string> the participants confirmed
     */
    private function confirm(string $competitionId, array $people, string $actingPlayerId): array
    {
        /** @var list<string> $confirmed */
        $confirmed = $this->messageBus->dispatch(new ConfirmParticipantLinks($competitionId, $actingPlayerId, $people))->last(HandledStamp::class)?->getResult();

        return $confirmed;
    }

    /**
     * @param list<array{participantId: string, playerId: string}> $people
     * @return list<string> the participants unlinked
     */
    private function unlink(string $competitionId, array $people, string $actingPlayerId): array
    {
        try {
            $applied = $this->messageBus->dispatch(new ApplyParticipantSheetChanges(
                competitionId: $competitionId,
                actingPlayerId: $actingPlayerId,
                changesetId: Uuid::uuid7()->toString(),
                // A group each: one changed meanwhile keeps nobody else back
                groups: array_map(static fn (array $person): SheetChangeGroup => new SheetChangeGroup($person['participantId'], [
                    SheetChange::player($person['participantId'], $person['playerId'], null, notThem: true),
                ]), $people),
            ))->last(HandledStamp::class)?->getResult();
        } catch (ParticipantImportPreviewStale) {
            return [];
        }

        assert($applied instanceof AppliedParticipantSheetChanges);
        $unlinked = [];

        foreach ($applied->groups as $group) {
            if ($group->status === SheetChangeStatus::Applied) {
                $unlinked[] = $group->id;
            }
        }

        return $unlinked;
    }
}
