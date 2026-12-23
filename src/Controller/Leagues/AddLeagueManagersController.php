<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\FormData\AddLeagueManagersFormData;
use SpeedPuzzling\Web\FormType\AddLeagueManagersFormType;
use SpeedPuzzling\Web\Message\AddLeagueManager;
use SpeedPuzzling\Web\MessageHandler\AddLeagueManagerHandler;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\League\LeagueManagerAddition;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Add as managers" of the league's settings (docs/features/leagues/managers.md) - the home's team only (LEAGUE_EDIT): a
 * manager never adds another.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AddLeagueManagersController extends AbstractController
{
    public const string SECTION = 'managed-by';
    // What adding or removing did, said in the section itself: {tone, title}
    public const string NOTICE_FLASH = 'league_managers_notice';
    // Nobody was chosen: said at the field, its form open
    public const string NOBODY_FLASH = 'league_managers_nobody';
    public const string FORM = 'add-manager';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/spravci',
            'en' => '/en/manage-league/{leagueId}/managers',
            'es' => '/es/manage-league/{leagueId}/managers',
            'ja' => '/ja/manage-league/{leagueId}/managers',
            'fr' => '/fr/manage-league/{leagueId}/managers',
            'de' => '/de/manage-league/{leagueId}/managers',
        ],
        name: 'league_managers_add',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_EDIT, $leagueId);

        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        assert($playerId !== null);

        $data = new AddLeagueManagersFormData();
        $form = $this->createForm(AddLeagueManagersFormType::class, $data);
        $form->handleRequest($request);

        $chosen = $form->isSubmitted() && $form->isValid();

        if ($chosen) {
            $outcomes = [];

            foreach ($data->players as $managerId) {
                $outcome = $this->messageBus->dispatch(new AddLeagueManager($leagueId, $managerId, $playerId))->last(HandledStamp::class)?->getResult();
                assert($outcome instanceof LeagueManagerAddition);
                $outcomes[] = $outcome->value;
            }

            foreach (array_count_values($outcomes) as $outcome => $count) {
                $this->addFlash(self::NOTICE_FLASH, [
                    'tone' => $outcome === LeagueManagerAddition::Added->value ? 'success' : 'attention',
                    'title' => $this->translator->trans('league_manage.managers.outcome.' . $outcome, [
                        '%count%' => $count,
                        '%limit%' => AddLeagueManagerHandler::MAX_MANAGERS,
                        // Where they find it, by the names it has there
                        '%events%' => $this->translator->trans('menu.events'),
                        '%list%' => $this->translator->trans('league_manage.list.title'),
                    ]),
                ]);
            }
        } else {
            $this->addFlash(self::NOBODY_FLASH, $this->translator->trans('league_manage.managers.nothing_added'));
        }

        $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, $chosen ? self::SECTION : self::FORM);

        return $this->redirectToRoute('league_settings', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
    }
}
