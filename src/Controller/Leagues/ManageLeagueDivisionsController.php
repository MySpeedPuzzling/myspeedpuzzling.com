<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Exceptions\LeagueDivisionsInUse;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Message\SetLeagueDivisions;
use SpeedPuzzling\Web\Message\SetLeagueGroups;
use SpeedPuzzling\Web\Query\GetLeagueParticipantNames;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueGroupRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Value\League\LeagueNamedItem;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A league's divisions and sides (plan v2 ORG `league_divisions_groups`): two lists on one page, each saved whole
 * (`list` = divisions → SetLeagueDivisions, sides → SetLeagueGroups); an emptied name removes the row. Removing a
 * division that teams or week nights use asks first (LeagueDivisionsInUse → 422 with a confirmation), and the people
 * whose second team link the save removed (one person, one team per division) are named in the flash. Which side a team
 * plays for is set on the teams page; how sides score is a rule on the settings page.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageLeagueDivisionsController extends AbstractController
{
    // Empty rows offered for new divisions or sides
    private const int NEW_ROWS = 2;

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueRepository $leagueRepository,
        private readonly LeagueDivisionRepository $leagueDivisionRepository,
        private readonly LeagueGroupRepository $leagueGroupRepository,
        private readonly GetLeagueParticipantNames $getLeagueParticipantNames,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/divize',
            'en' => '/en/manage-league/{leagueId}/divisions',
            'es' => '/es/manage-league/{leagueId}/divisions',
            'ja' => '/ja/manage-league/{leagueId}/divisions',
            'fr' => '/fr/manage-league/{leagueId}/divisions',
            'de' => '/de/manage-league/{leagueId}/divisions',
        ],
        name: 'league_divisions_groups',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_EDIT, $leagueId);

        $league = $this->leagueRepository->get($leagueId);
        $lists = [
            'divisions' => array_map(static fn (object $item): array => ['id' => $item->id->toString(), 'name' => $item->name], $this->leagueDivisionRepository->ofLeague($league)),
            'sides' => array_map(static fn (object $item): array => ['id' => $item->id->toString(), 'name' => $item->name], $this->leagueGroupRepository->ofLeague($league)),
        ];
        $errors = ['divisions' => null, 'sides' => null];
        $inUse = null;

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('league-divisions-' . $leagueId, $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            $list = $request->request->getString('list') === 'sides' ? 'sides' : 'divisions';
            $known = array_fill_keys(array_column($lists[$list], 'id'), true);
            $lists[$list] = self::submitted($request, $known);
            $items = array_values(array_map(
                static fn (array $row): LeagueNamedItem => new LeagueNamedItem($row['id'], $row['name']),
                array_filter($lists[$list], static fn (array $row): bool => trim($row['name']) !== ''),
            ));

            try {
                if ($list === 'divisions') {
                    $envelope = $this->messageBus->dispatch(new SetLeagueDivisions($leagueId, $items, $request->request->getBoolean('confirm_clearing')));
                    /** @var list<string> $unlinked */
                    $unlinked = $envelope->last(HandledStamp::class)?->getResult() ?? [];
                } else {
                    $this->messageBus->dispatch(new SetLeagueGroups($leagueId, $items));
                    $unlinked = [];
                }

                $this->leagueLiveUpdates->changed($leagueId);
                $this->addFlash('success', $this->translator->trans('league_manage.divisions.saved_' . $list));

                if ($unlinked !== []) {
                    $this->addFlash('warning', $this->translator->trans('league_manage.divisions.unlinked', [
                        '%count%' => count($unlinked),
                        '%names%' => implode(', ', $this->getLeagueParticipantNames->byIds($unlinked)),
                    ]));
                }

                return $this->redirectToRoute('league_divisions_groups', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
            } catch (LeagueInputRefused $refused) {
                $errors[$list] = $this->translator->trans('league_manage.errors.' . $refused->reason, ['%max%' => $list === 'divisions' ? League::MAX_DIVISIONS : League::MAX_GROUPS]);
            } catch (LeagueDivisionsInUse $refused) {
                $inUse = $refused;
            }
        }

        foreach (['divisions' => League::MAX_DIVISIONS, 'sides' => League::MAX_GROUPS] as $list => $max) {
            for ($added = 0; $added < self::NEW_ROWS && count($lists[$list]) < $max; $added++) {
                $lists[$list][] = ['id' => null, 'name' => ''];
            }
        }

        $response = $this->render('league_manage/divisions.html.twig', [
            'league' => $league,
            'lists' => $lists,
            'errors' => $errors,
            'in_use' => $inUse,
        ], new Response(status: $errors['divisions'] !== null || $errors['sides'] !== null || $inUse !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    /**
     * The posted rows in their order; an id is kept only for one of the league's own.
     *
     * @param array<string, true> $known
     *
     * @return list<array{id: null|string, name: string}>
     */
    private static function submitted(Request $request, array $known): array
    {
        $rows = [];

        foreach ($request->request->all('items') as $row) {
            if (!is_array($row)) {
                continue;
            }

            $id = is_string($row['id'] ?? null) ? strtolower($row['id']) : '';
            $rows[] = [
                'id' => isset($known[$id]) ? $id : null,
                'name' => is_string($row['name'] ?? null) ? $row['name'] : '',
            ];
        }

        return $rows;
    }
}
