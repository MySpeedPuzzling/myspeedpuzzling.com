<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Exceptions\LeagueEntrantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Message\LinkLeagueEntry;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueTeamRefusals;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One entry of a night (LinkLeagueEntry): "Counts for team …" (`entrantId`), "Not in this league" (`entrantId` = none), "as a substitute", "counts for week …" (a make-up); `clear` = undo the override.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueTeamsEntryLinkController extends AbstractController
{
    // The "Not in this league" choice of the team select
    public const string NOT_IN_LEAGUE = 'none';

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
            'cs' => '/sprava-ligy/{leagueId}/tymy/zaznam',
            'en' => '/en/manage-league/{leagueId}/teams/entry',
            'es' => '/es/manage-league/{leagueId}/teams/entry',
            'ja' => '/ja/manage-league/{leagueId}/teams/entry',
            'fr' => '/fr/manage-league/{leagueId}/teams/entry',
            'de' => '/de/manage-league/{leagueId}/teams/entry',
        ],
        name: 'league_entry_link',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_MANAGE, $leagueId);

        if ($this->isCsrfTokenValid('league-entry-link-' . $leagueId, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        $entry = RoundEntryRef::tryFromString($request->request->getString('entry'));

        if ($entry === null) {
            throw $this->createNotFoundException();
        }

        $entrantId = $request->request->getString('entrantId');
        $weekId = $request->request->getString('weekId');

        try {
            $this->messageBus->dispatch(new LinkLeagueEntry(
                leagueId: $leagueId,
                entry: $entry,
                entrantId: $entrantId !== '' && $entrantId !== self::NOT_IN_LEAGUE ? $entrantId : null,
                substitute: $request->request->getBoolean('substitute'),
                weekId: $weekId !== '' ? $weekId : null,
                clear: $request->request->getBoolean('clear'),
                actingPlayerId: $playerId,
            ));
            $this->leagueLiveUpdates->changed($leagueId);
            $this->addFlash('success', $this->translator->trans('league_link.flash.entry_saved'));
        } catch (LeagueEntrantNotFound | LeagueInputRefused | LeagueLinkRefused $refused) {
            $this->addFlash('danger', $this->refusals->message($refused, $leagueId));
        }

        return $this->redirectToRoute('league_teams', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
    }
}
