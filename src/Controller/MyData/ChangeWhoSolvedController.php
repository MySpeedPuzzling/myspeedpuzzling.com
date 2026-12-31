<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\MyData;

use SpeedPuzzling\Web\Exceptions\CanNotAssembleEmptyGroup;
use SpeedPuzzling\Web\Exceptions\PlayerCanNotBeAddedToResults;
use SpeedPuzzling\Web\Message\ChangeWhoSolvedResults;
use SpeedPuzzling\Web\Results\MyData\WhoSolvedOutcome;
use SpeedPuzzling\Web\Services\CoPuzzlerPicker;
use SpeedPuzzling\Web\Services\PuzzlersGrouping;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\MyDataCriteria;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * "Who solved these?" for the results ticked on My data (docs/features/my-data.md "Many at once: who solved them"):
 * the bar's post opens the picker in the modal, its own post (`confirm`) saves.
 */
final class ChangeWhoSolvedController extends AbstractController
{
    // What one page of the table can tick
    public const int MAX_RESULTS = MyDataCriteria::PAGE_SIZE;

    // Puzzles named in the answer - the rest is a number
    private const int NAMED = 5;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private CoPuzzlerPicker $coPuzzlerPicker,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/my-data/results/who-solved',
        name: 'my_data_who_solved',
        requirements: ['_locale' => MyDataController::LOCALES],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        if ($this->isCsrfTokenValid(MyDataResultRowController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        assert($viewer !== null);

        $timeIds = self::timeIds($request);
        $return = ReturnUrl::tryFrom($request->request->getString('return'));
        $returnUrl = $return !== null ? (string) $return : $this->generateUrl('my_data');
        $groupPlayers = PuzzlersGrouping::splitInputs($request->request->all('group_players'));
        // "I solved them alone" is said, never guessed from nobody being picked
        $alone = $request->request->getBoolean('alone');
        $problem = null;

        if ($request->request->getBoolean('confirm') && $timeIds !== []) {
            if ($alone === false && $groupPlayers === []) {
                $problem = 'nobody';
            } elseif ($alone === false && PuzzlersGrouping::hasTooLongName($groupPlayers)) {
                $problem = 'name_too_long';
            } else {
                try {
                    $outcome = $this->messageBus
                        ->dispatch(new ChangeWhoSolvedResults(
                            playerId: $viewer->playerId,
                            timeIds: $timeIds,
                            groupPlayers: $alone ? [] : $groupPlayers,
                            teamName: $alone ? null : $request->request->getString('team_name'),
                        ))
                        ->last(HandledStamp::class)
                        ?->getResult();
                    assert($outcome instanceof WhoSolvedOutcome);

                    return $this->done($request, $outcome, $returnUrl);
                } catch (HandlerFailedException $exception) {
                    $problem = match (true) {
                        $exception->getPrevious() instanceof CanNotAssembleEmptyGroup => 'nobody',
                        $exception->getPrevious() instanceof PlayerCanNotBeAddedToResults => 'not_possible',
                        default => throw $exception,
                    };
                }
            }
        }

        $response = $this->render('my_data/_who_solved_modal.html.twig', [
            'time_ids' => $timeIds,
            'return_url' => $returnUrl,
            'copuzzler_picker' => $this->coPuzzlerPicker->formState($groupPlayers),
            'filled_team_name' => $request->request->getString('team_name'),
            'problem' => $problem,
        ]);

        if ($problem !== null) {
            $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function done(Request $request, WhoSolvedOutcome $outcome, string $returnUrl): Response
    {
        if ($outcome->changed() > 0) {
            $this->addFlash('success', $this->translator->trans('my_data.who_solved.done', ['%count%' => $outcome->changed()]));
        } elseif ($outcome->skipped === []) {
            $this->addFlash('info', $this->translator->trans($outcome->alreadySo > 0 ? 'my_data.who_solved.already_so' : 'my_data.who_solved.gone'));
        }

        if ($outcome->skipped !== []) {
            $named = array_map(
                fn (array $skipped): string => sprintf(
                    '%s (%s)',
                    $skipped['puzzleName'],
                    $this->translator->trans('my_data.who_solved.skipped.' . $skipped['reason']->value),
                ),
                array_slice($outcome->skipped, 0, self::NAMED),
            );
            $more = count($outcome->skipped) - count($named);

            if ($more > 0) {
                $named[] = $this->translator->trans('my_data.who_solved.skipped_more', ['%count%' => $more]);
            }

            $this->addFlash('warning', $this->translator->trans('my_data.who_solved.skipped_intro', [
                '%count%' => count($outcome->skipped),
                '%puzzles%' => implode(', ', $named),
            ]));
        }

        if ($request->headers->get('Turbo-Frame') === 'modal-frame' && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('my_data/_row_saved_stream.html.twig');
        }

        return $this->redirect($returnUrl, Response::HTTP_SEE_OTHER);
    }

    /**
     * @return list<string>
     */
    private static function timeIds(Request $request): array
    {
        $timeIds = [];

        foreach ($request->request->all('timeIds') as $timeId) {
            if (is_string($timeId) && preg_match('~^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$~i', $timeId) === 1) {
                $timeIds[strtolower($timeId)] = true;
            }
        }

        return array_slice(array_keys($timeIds), 0, self::MAX_RESULTS);
    }
}
