<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\HiddenResults;

use SpeedPuzzling\Web\Exceptions\InvalidHiddenUntil;
use SpeedPuzzling\Web\Message\ChangeHiddenResultRelease;
use SpeedPuzzling\Web\Query\GetHiddenResults;
use SpeedPuzzling\Web\Results\HiddenUntilFormState;
use SpeedPuzzling\Web\Services\HiddenResults\AddFormHiddenUntil;
use SpeedPuzzling\Web\Services\HiddenResults\HiddenUntilLabel;
use SpeedPuzzling\Web\Services\HiddenResults\HiddenResultReturn;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\RoundNames;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Change time" of a hidden result (docs/features/hidden-results.md §6) - its tracker only; a page of its own (also in
 * the modal frame, with an explicit action). A refused moment = 422 with what was typed.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ChangeHiddenResultTimeController extends AbstractController
{
    public function __construct(
        readonly private GetHiddenResults $getHiddenResults,
        readonly private AddFormHiddenUntil $addFormHiddenUntil,
        readonly private HiddenUntilLabel $hiddenUntilLabel,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private HiddenResultReturn $hiddenResultReturn,
        readonly private RoundNames $roundNames,
    ) {
    }

    #[Route(
        path: '/{_locale}/hidden-results/{hiddenResultId}/change-time',
        name: 'hidden_result_change_time',
        requirements: ['hiddenResultId' => '[0-9a-fA-F-]{36}'],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $hiddenResultId): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        assert($profile !== null);

        $row = null;

        foreach ($this->getHiddenResults->forPlayer($profile->playerId) as $candidate) {
            if ($candidate->isTracker && $candidate->id === strtolower($hiddenResultId)) {
                $row = $candidate;
            }
        }

        if ($row === null) {
            throw new NotFoundHttpException();
        }

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('hidden_results', $request->request->getString('_token')) === false) {
                $error = 'hidden_results.flash.invalid';
            } else {
                $moment = $this->addFormHiddenUntil->moment($request, $profile->playerId);
                $error = $moment->error;

                if ($moment->hiddenUntil !== null) {
                    try {
                        $this->messageBus->dispatch(new ChangeHiddenResultRelease($row->id, $profile->playerId, $moment->hiddenUntil));
                        $this->addFlash('success', $this->translator->trans('hidden_results.flash.changed'));

                        return $this->hiddenResultReturn->redirect($request);
                    } catch (HandlerFailedException $exception) {
                        $refusal = $exception->getPrevious();

                        if (!$refusal instanceof InvalidHiddenUntil) {
                            throw $exception;
                        }

                        $error = 'hidden_results.form.error.' . $refusal->reason;
                    }
                }
            }

            $state = $this->addFormHiddenUntil->forForm($request, $profile->timezone, $error)
                ?? new HiddenUntilFormState(true, HiddenUntilFormState::MODE_TIME, null, '', $profile->timezone ?? '', $error);
        } else {
            $local = $row->releaseAt->setTimezone(new \DateTimeZone($row->timezone));
            $state = new HiddenUntilFormState(
                on: true,
                mode: $row->roundId !== null ? HiddenUntilFormState::MODE_ROUND : HiddenUntilFormState::MODE_TIME,
                roundId: $row->roundId,
                at: $row->roundId !== null ? '' : $local->format('Y-m-d\TH:i'),
                timezone: $row->roundId !== null ? ($profile->timezone ?? '') : $row->timezone,
                roundLabel: $row->roundId !== null ? $row->competitionName . ' – ' . $this->roundNames->shown((string) $row->roundName, $row->roundGeneratedName) . ' · ' . $this->hiddenUntilLabel->format($row->releaseAt, $row->timezone) : null,
            );
        }

        $state = new HiddenUntilFormState(true, $state->mode, $state->roundId, $state->at, $state->timezone, $state->error, $state->roundLabel);

        return $this->render('hidden_results/change_time.html.twig', [
            'row' => $row,
            'hidden_until' => $state,
            'back_url' => $this->hiddenResultReturn->back($request),
            'return_url' => $this->hiddenResultReturn->of($request),
        ], new Response(status: $request->isMethod('POST') ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
