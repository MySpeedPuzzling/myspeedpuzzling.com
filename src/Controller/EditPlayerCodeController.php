<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Exceptions\NonUniquePlayerCode;
use SpeedPuzzling\Web\FormData\PlayerCodeFormData;
use SpeedPuzzling\Web\FormType\PlayerCodeFormType;
use SpeedPuzzling\Web\Message\EditPlayerCode;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * "Change" next to "Your profile link" on Edit profile (docs/features/settings.md, docs/features/profile-link.md): the
 * player code in a small dialog with its own Save, so text typed on the page behind it stays. Saved: the dialog closes
 * and the link changes in place. Opened as a page (no script), the same form on a page. For members.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class EditPlayerCodeController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/upravit-kod-hrace',
            'en' => '/en/edit-player-code',
            'es' => '/es/editar-codigo-jugador',
            'ja' => '/ja/プレイヤーコード編集',
            'fr' => '/fr/editer-code-joueur',
            'de' => '/de/spieler-code-bearbeiten',
        ],
        name: 'edit_player_code',
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        if ($player->activeMembership !== true) {
            $this->addFlash('warning', $this->translator->trans('flashes.exclusive_membership_feature'));

            return $this->redirectToRoute('membership', status: Response::HTTP_SEE_OTHER);
        }

        $data = PlayerCodeFormData::fromPlayerProfile($player);
        $form = $this->createForm(PlayerCodeFormType::class, $data, ['action' => $this->generateUrl('edit_player_code')]);
        $form->handleRequest($request);
        $inModal = $request->headers->get('Turbo-Frame') === 'modal-frame';

        if ($form->isSubmitted() && $form->isValid() && $this->save($player->playerId, $data->code)) {
            $saved = $this->translator->trans('settings.profile_link.saved');

            if ($inModal && $request->getPreferredFormat() === TurboBundle::STREAM_FORMAT) {
                $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                return $this->render('settings/_player_code_saved.stream.html.twig', [
                    'player_id' => $player->playerId,
                    'code' => strtolower(trim($data->code)),
                    'message' => $saved,
                ]);
            }

            $this->addFlash('success', $saved);

            return $this->redirectToRoute('edit_profile', status: Response::HTTP_SEE_OTHER);
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $form->get('code')->addError(new FormError($this->translator->trans('settings.profile_link.taken')));
        }

        return $this->render($inModal ? 'settings/_player_code_modal.html.twig' : 'settings/player_code.html.twig', [
            'form' => $form,
        ]);
    }

    /**
     * @return bool false = somebody else has the code
     */
    private function save(string $playerId, string $code): bool
    {
        try {
            $this->messageBus->dispatch(new EditPlayerCode($playerId, $code));
        } catch (HandlerFailedException $exception) {
            if ($exception->getPrevious() instanceof NonUniquePlayerCode) {
                return false;
            }

            throw $exception;
        }

        return true;
    }
}
