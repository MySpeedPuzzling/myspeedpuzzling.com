<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Settings;

use SpeedPuzzling\Web\Services\StopwatchTogether;
use SpeedPuzzling\Web\FormData\PlayerVisibilityFormData;
use SpeedPuzzling\Web\FormType\PlayerVisibilityFormType;
use SpeedPuzzling\Web\Message\EditPlayerVisibility;
use SpeedPuzzling\Web\Query\GetGallery;
use SpeedPuzzling\Web\Query\GetOlderPrivateResultPhotos;
use SpeedPuzzling\Web\Query\GetPrivateProfileViewers;
use SpeedPuzzling\Web\Query\GetResultComments;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\MessagingSettingsForms;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SettingsAutosave;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Settings → Privacy (docs/features/settings.md): who sees me, who can contact me, photos of my results, what I wrote.
 *
 * The private profile is for members. A membership that ended leaves the profile private, and the player may always make
 * it public again - only turning it on needs a membership. Turning it on asks first (settings_ask_controller.js).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class PrivacySettingsController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private MessagingSettingsForms $messagingSettingsForms,
        readonly private GetUserBlocks $getUserBlocks,
        readonly private GetPrivateProfileViewers $getPrivateProfileViewers,
        readonly private GetGallery $getGallery,
        readonly private GetOlderPrivateResultPhotos $getOlderPrivateResultPhotos,
        readonly private GetResultComments $getResultComments,
        readonly private StopwatchTogether $stopwatchTogether,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/nastaveni/soukromi',
            'en' => '/en/settings/privacy',
            'es' => '/es/ajustes/privacidad',
            'ja' => '/ja/設定/プライバシー',
            'fr' => '/fr/parametres/confidentialite',
            'de' => '/de/einstellungen/privatsphaere',
        ],
        name: 'settings_privacy',
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        $autosave = SettingsAutosave::isAskedBy($request);

        $visibility = PlayerVisibilityFormData::fromPlayerProfile($player);
        $visibilityForm = $this->createForm(PlayerVisibilityFormType::class, $visibility);
        $visibilityForm->handleRequest($request);

        if ($visibilityForm->isSubmitted() && $visibilityForm->isValid()) {
            return $this->saveVisibility($player, $visibility->isPrivate, $autosave);
        }

        // "Messages from others" and who may send an invitation - the bell's and the e-mails' switches live on Notifications
        $messagingForm = $this->messagingSettingsForms->create(
            $player,
            $this->stopwatchTogether->isOn() ? ['allowDirectMessages', 'allowStopwatchInvitations'] : ['allowDirectMessages'],
            'messaging_settings_form',
        );
        $messagingForm->handleRequest($request);

        if ($messagingForm->isSubmitted() && $messagingForm->isValid()) {
            // A page that was open before a switch came does not send it, and that must not switch it off
            $this->messagingSettingsForms->save($player, $messagingForm, SettingsAutosave::changedNames($request));

            return $this->saved($autosave);
        }

        if ($autosave) {
            return SettingsAutosave::answer(false);
        }

        return $this->render('settings/privacy.html.twig', [
            'player' => $player,
            'visibility_form' => $visibilityForm,
            'messaging_form' => $messagingForm,
            'can_turn_private' => $player->activeMembership === true,
            'viewers_count' => count($this->getPrivateProfileViewers->ofOwner($player->playerId)),
            'blocked_count' => count($this->getUserBlocks->forPlayer($player->playerId)),
            // docs/features/galleries.md §3.2: links that stop working / are Paused while the profile is private
            'unconfirmed_gallery_links' => $this->getGallery->linksWithoutPrivateConfirmationOf($player->playerId),
            // docs/features/result-photos.md §1: the opt-in for the photos from before the "Show to others" switch
            'older_private_result_photos' => $this->getOlderPrivateResultPhotos->countFor($player->playerId),
            // docs/features/home-feed/phase-4-comments.md D-own-earlier: linked only once the player wrote one - also while
            // comments are switched off, so an author always reaches their words
            'has_own_comments' => $this->getResultComments->hasAnyOf($player->playerId),
        ]);
    }

    private function saveVisibility(PlayerProfile $player, bool $isPrivate, bool $autosave): Response
    {
        if ($isPrivate && $player->activeMembership !== true) {
            // Still private since a membership that ended: nothing to change
            if ($player->isPrivate) {
                return $this->saved($autosave);
            }

            if ($autosave) {
                return SettingsAutosave::answer(false);
            }

            $this->addFlash('warning', $this->translator->trans('flashes.exclusive_membership_feature'));

            return $this->redirectToRoute('membership', status: Response::HTTP_SEE_OTHER);
        }

        $this->messageBus->dispatch(new EditPlayerVisibility($player->playerId, $isPrivate));

        return $this->saved($autosave);
    }

    private function saved(bool $autosave): Response
    {
        if ($autosave) {
            return SettingsAutosave::answer(true);
        }

        $this->addFlash('success', $this->translator->trans('settings.saved_flash'));

        return $this->redirectToRoute('settings_privacy', status: Response::HTTP_SEE_OTHER);
    }
}
