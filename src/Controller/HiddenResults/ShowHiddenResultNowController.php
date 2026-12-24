<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\HiddenResults;

use SpeedPuzzling\Web\Message\ReleaseHiddenResult;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Services\HiddenResults\HiddenResultReturn;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\HiddenResultReleaseOutcome;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Show now" - the tracker shows a hidden result before its moment (docs/features/hidden-results.md §6): exactly the
 * release its moment would do.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ShowHiddenResultNowController extends AbstractController
{
    public function __construct(
        readonly private HiddenResultRepository $hiddenResultRepository,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private HiddenResultReturn $hiddenResultReturn,
    ) {
    }

    #[Route(
        path: '/{_locale}/hidden-results/{hiddenResultId}/show-now',
        name: 'hidden_result_show_now',
        requirements: ['hiddenResultId' => '[0-9a-fA-F-]{36}'],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $hiddenResultId): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        assert($profile !== null);

        // Somebody else's (or none) = 404, never "not yours"
        $this->hiddenResultRepository->getTrackedBy($hiddenResultId, $profile->playerId);

        if ($this->isCsrfTokenValid('hidden_results', $request->request->getString('_token')) === false) {
            $this->addFlash('danger', $this->translator->trans('hidden_results.flash.invalid'));

            return $this->hiddenResultReturn->redirect($request);
        }

        $outcome = $this->messageBus->dispatch(new ReleaseHiddenResult($hiddenResultId, evenIfNotDue: true))
            ->last(HandledStamp::class)?->getResult();

        match ($outcome) {
            HiddenResultReleaseOutcome::Released => $this->addFlash('success', $this->translator->trans('hidden_results.flash.shown')),
            HiddenResultReleaseOutcome::NeedsAttention => $this->addFlash('warning', $this->translator->trans('hidden_results.flash.needs_attention')),
            // A secret round puzzle not revealed yet (docs/features/hidden-results.md §8) - shown right after the reveal
            HiddenResultReleaseOutcome::WaitingForReveal => $this->addFlash('waiting', $this->translator->trans('hidden_results.flash.waiting_for_reveal')),
            default => $this->addFlash('warning', $this->translator->trans('hidden_results.flash.still_waiting')),
        };

        return $this->hiddenResultReturn->redirect($request);
    }
}
