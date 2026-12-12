<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\HiddenResults;

use SpeedPuzzling\Web\Message\DeleteHiddenResult;
use SpeedPuzzling\Web\Services\HiddenResults\HiddenResultReturn;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Delete - the hidden result never becomes a result (docs/features/hidden-results.md §6). Its tracker only.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class DeleteHiddenResultController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private HiddenResultReturn $hiddenResultReturn,
    ) {
    }

    #[Route(
        path: '/{_locale}/hidden-results/{hiddenResultId}/delete',
        name: 'hidden_result_delete',
        requirements: ['hiddenResultId' => '[0-9a-fA-F-]{36}'],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $hiddenResultId): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        assert($profile !== null);

        if ($this->isCsrfTokenValid('hidden_results', $request->request->getString('_token')) === false) {
            $this->addFlash('danger', $this->translator->trans('hidden_results.flash.invalid'));
        } else {
            // HiddenResultNotFound (somebody else's, gone) bubbles as 404
            $this->messageBus->dispatch(new DeleteHiddenResult($hiddenResultId, $profile->playerId));
            $this->addFlash('success', $this->translator->trans('hidden_results.flash.deleted'));
        }

        return $this->hiddenResultReturn->redirect($request);
    }
}
