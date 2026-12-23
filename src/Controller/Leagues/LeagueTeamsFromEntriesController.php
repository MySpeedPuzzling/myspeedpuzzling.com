<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Message\AddLeagueEntrantsFromEntries;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueTeamRefusals;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\League\LeagueEntrantFromEntry;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Add as a new team" from the entries no team takes yet (AddLeagueEntrantsFromEntries, #28): one ticked entry or all
 * of a division at once (`entries[<ref>][add]`, its name, division and `also[]` - the entries grouped into the same
 * team). All or nothing; sending it twice adds nothing.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueTeamsFromEntriesController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly LeagueTeamRefusals $refusals,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/tymy/ze-zaznamu',
            'en' => '/en/manage-league/{leagueId}/teams/from-entries',
            'es' => '/es/manage-league/{leagueId}/teams/from-entries',
            'ja' => '/ja/manage-league/{leagueId}/teams/from-entries',
            'fr' => '/fr/manage-league/{leagueId}/teams/from-entries',
            'de' => '/de/manage-league/{leagueId}/teams/from-entries',
        ],
        name: 'league_teams_from_entries',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_MANAGE, $leagueId);

        if ($this->isCsrfTokenValid('league-teams-from-entries-' . $leagueId, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $teams = [];

        foreach ($request->request->all('entries') as $ref => $entry) {
            $entryRef = RoundEntryRef::tryFromString((string) $ref);

            if ($entryRef === null || !is_array($entry) || ($entry['add'] ?? '') !== '1') {
                continue;
            }

            $division = is_string($entry['divisionId'] ?? null) && $entry['divisionId'] !== '' ? $entry['divisionId'] : null;
            // "Add all": the entries grouped with this one (the same people, or the same name) join the same team
            $also = array_values(array_filter(array_map(
                static fn (mixed $value): null|RoundEntryRef => RoundEntryRef::tryFromString($value),
                is_array($entry['also'] ?? null) ? $entry['also'] : [],
            )));
            $teams[] = new LeagueEntrantFromEntry(Uuid::uuid7(), $entryRef, is_string($entry['name'] ?? null) ? $entry['name'] : '', $division, alsoEntries: $also);
        }

        if ($teams === []) {
            $this->addFlash('warning', $this->translator->trans('league_link.flash.nothing_ticked'));
        } else {
            try {
                $envelope = $this->messageBus->dispatch(new AddLeagueEntrantsFromEntries($leagueId, $teams, $this->retrieveLoggedUserProfile->getProfile()?->playerId));
                $this->leagueLiveUpdates->changed($leagueId);
                $added = $envelope->last(HandledStamp::class)?->getResult();
                $this->addFlash('success', $this->translator->trans('league_link.flash.teams_added', ['%count%' => is_int($added) ? $added : count($teams)]));
            } catch (LeagueInputRefused | LeagueLinkRefused $refused) {
                $this->addFlash('danger', $this->refusals->message($refused, $leagueId));
            }
        }

        return $this->redirectToRoute('league_teams', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
    }
}
