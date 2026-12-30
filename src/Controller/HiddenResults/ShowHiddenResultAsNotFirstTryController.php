<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\HiddenResults;

use SpeedPuzzling\Web\Message\ReleaseHiddenResult;
use SpeedPuzzling\Web\Message\ShowHiddenResultAsNotFirstTry;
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
 * "Show it as not a first try" - the release was refused because a first try of the puzzle was saved meanwhile
 * (docs/features/hidden-results.md §5): the tag goes, and it is shown now when its moment has come (else it waits).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ShowHiddenResultAsNotFirstTryController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private HiddenResultReturn $hiddenResultReturn,
    ) {
    }

    #[Route(
        path: '/{_locale}/hidden-results/{hiddenResultId}/not-first-try',
        name: 'hidden_result_not_first_try',
        requirements: ['hiddenResultId' => '[0-9a-fA-F-]{36}'],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $hiddenResultId): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        assert($profile !== null);

        if ($this->isCsrfTokenValid('hidden_results', $request->request->getString('_token')) === false) {
            $this->addFlash('danger', $this->translator->trans('hidden_results.flash.invalid'));

            return $this->hiddenResultReturn->redirect($request);
        }

        // HiddenResultNotFound (somebody else's, gone) bubbles as 404
        $this->messageBus->dispatch(new ShowHiddenResultAsNotFirstTry($hiddenResultId, $profile->playerId));

        // A dispatch of its own: the change above is committed whatever the release does
        $outcome = $this->messageBus->dispatch(new ReleaseHiddenResult($hiddenResultId))
            ->last(HandledStamp::class)?->getResult();

        match ($outcome) {
            HiddenResultReleaseOutcome::Released => $this->addFlash('success', $this->translator->trans('hidden_results.flash.shown')),
            HiddenResultReleaseOutcome::NeedsAttention => $this->addFlash('warning', $this->translator->trans('hidden_results.flash.needs_attention')),
            // A secret round puzzle not revealed yet (docs/features/hidden-results.md §8) - shown right after the reveal
            HiddenResultReleaseOutcome::WaitingForReveal => $this->addFlash('waiting', $this->translator->trans('hidden_results.flash.waiting_for_reveal')),
            default => $this->addFlash('success', $this->translator->trans('hidden_results.flash.not_first_try')),
        };

        return $this->hiddenResultReturn->redirect($request);
    }
}
