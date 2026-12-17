<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Settings;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\PlayerAvatarUnreadable;
use SpeedPuzzling\Web\Message\ChangePlayerAvatar;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Twig\ImageThumbnailTwigExtension;
use SpeedPuzzling\Web\Value\FinishedPuzzlePhoto;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Save photo" in the "Position your photo" window of Edit profile (profile_photo_controller.js, docs/features/settings.md
 * "The photo"): saves the photo alone - text typed on the page stays typed. Answers `{"saved": true, "picture": url}` or
 * `{"saved": false, "error": "…"}`. Without a script the photo is sent with the profile's own form.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ChangePlayerAvatarController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'change_player_avatar';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private ValidatorInterface $validator,
        readonly private TranslatorInterface $translator,
        readonly private ImageThumbnailTwigExtension $thumbnails,
        readonly private LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: '/{_locale}/profile-photo',
        name: 'change_player_avatar',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['POST'],
    )]
    public function __invoke(Request $request): JsonResponse
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null || !$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            return $this->refuse('settings.photo.error_expired', Response::HTTP_FORBIDDEN);
        }

        $photo = $request->files->get('photo');

        if (!$photo instanceof UploadedFile || !$photo->isValid() || count($this->validator->validate($photo, FinishedPuzzlePhoto::constraint())) > 0) {
            return $this->refuse('settings.photo.error_unreadable', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $envelope = $this->messageBus->dispatch(new ChangePlayerAvatar($player->playerId, $photo));
        } catch (PlayerAvatarUnreadable) {
            return $this->refuse('settings.photo.error_unreadable', Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (HandlerFailedException $exception) {
            // The object storage failing - nothing changed, the window stays open for another try
            $this->logger->warning('A player\'s photo could not be stored', [
                'exception' => $exception,
            ]);

            return $this->refuse('settings.photo.error_failed', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $path = $envelope->last(HandledStamp::class)?->getResult();

        return new JsonResponse([
            'saved' => true,
            'picture' => is_string($path) ? $this->thumbnails->thumbnailUrl($path, 'puzzle_small') : null,
        ]);
    }

    private function refuse(string $error, int $status): JsonResponse
    {
        return new JsonResponse(['saved' => false, 'error' => $this->translator->trans($error)], $status);
    }
}
