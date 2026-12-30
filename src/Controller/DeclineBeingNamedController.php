<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\DeclineBeingNamed;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Services\ParticipantsSheetLiveUpdates;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "This is not me" on "Your registration" (docs/features/competitions-management/registration.md "Named as a teammate"). It answers the same
 * whether there was anything to take off or not.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class DeclineBeingNamedController extends AbstractController
{
    /** Per event */
    public const string CSRF_PREFIX = 'not-me-named-';

    /** In the address they come back to: where the focus goes, the button they pressed is gone */
    public const string DONE = 'not-me';

    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly ParticipantsSheetLiveUpdates $sheetLiveUpdates,
        private readonly TranslatorInterface $translator,
        private readonly IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/moje-registrace/{competitionId}/nejsem-to-ja',
            'en' => '/en/my-registration/{competitionId}/not-me',
            'es' => '/es/my-registration/{competitionId}/not-me',
            'ja' => '/ja/my-registration/{competitionId}/not-me',
            'fr' => '/fr/my-registration/{competitionId}/not-me',
            'de' => '/de/my-registration/{competitionId}/not-me',
        ],
        name: 'decline_being_named',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(string $competitionId, Request $request): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $participantId = $request->request->getString('participant');

        if ($profile === null || Uuid::isValid($participantId) === false || $this->isCsrfTokenValid(self::CSRF_PREFIX . $competitionId, $request->request->getString('_token')) === false) {
            $this->addFlash('warning', $this->translator->trans('competition_registration.flash.form_expired'));
        } else {
            $this->messageBus->dispatch(new DeclineBeingNamed($competitionId, $profile->playerId, $participantId));
            $this->sheetLiveUpdates->changedAfterResponse($competitionId);
            $this->addFlash('success', $this->translator->trans('round_registration.named.declined'));
        }

        if ($this->isCompetitionPubliclyVisible->check($competitionId) === false) {
            // Hidden or gone while the page was open: none of its pages is found
            return $this->redirectToRoute('events', status: Response::HTTP_SEE_OTHER);
        }

        return $this->redirectToRoute('my_registration', ['competitionId' => $competitionId, self::DONE => 1], Response::HTTP_SEE_OTHER);
    }
}
