<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Settings;

use SpeedPuzzling\Web\FormData\FeatureSwitchesFormData;
use SpeedPuzzling\Web\FormType\FeatureSwitchesFormType;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SettingsAutosave;
use SpeedPuzzling\Web\Services\Xp\XpFeatureGate;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Settings → Features (docs/features/settings.md, docs/features/opt-out.md): a switch per feature, on = shown, saved as it
 * is flipped. Every row has an id other pages link to ("Change in settings").
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class FeatureSettingsController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private XpFeatureGate $xpFeatureGate,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/nastaveni/funkce',
            'en' => '/en/settings/features',
            'es' => '/es/ajustes/funciones',
            'ja' => '/ja/設定/機能',
            'fr' => '/fr/parametres/fonctionnalites',
            'de' => '/de/einstellungen/funktionen',
        ],
        name: 'settings_features',
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        $experienceShown = $this->xpFeatureGate->isVisibleFor($player);
        $data = FeatureSwitchesFormData::fromPlayerProfile($player);
        $form = $this->createForm(FeatureSwitchesFormType::class, $data, ['show_experience_system' => $experienceShown]);
        $form->handleRequest($request);
        $autosave = SettingsAutosave::isAskedBy($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->messageBus->dispatch($data->toMessage($player->playerId, $experienceShown, $this->changedSwitches($request, $form)));

            if ($autosave) {
                return SettingsAutosave::answer(true);
            }

            $this->addFlash('success', $this->translator->trans('settings.saved_flash'));

            return $this->redirectToRoute('settings_features', status: Response::HTTP_SEE_OTHER);
        }

        if ($autosave) {
            return SettingsAutosave::answer(false);
        }

        return $this->render('settings/features.html.twig', [
            'form' => $form,
        ]);
    }

    /**
     * @param FormInterface<FeatureSwitchesFormData> $form
     * @return null|list<string>
     */
    private function changedSwitches(Request $request, FormInterface $form): null|array
    {
        $changed = $request->request->all()['changed'] ?? null;

        if (!is_array($changed)) {
            return null;
        }

        return array_values(array_filter(
            array_map(static fn (int|string $name): string => (string) $name, array_keys($form->all())),
            static fn (string $name): bool => in_array("{$form->getName()}[{$name}]", $changed, true),
        ));
    }
}
