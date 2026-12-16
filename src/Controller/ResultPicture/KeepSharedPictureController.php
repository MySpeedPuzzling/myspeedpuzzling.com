<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultPicture;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\KeepSharedPicture;
use SpeedPuzzling\Web\Services\ResultPicture\ResultPictureAccess;
use SpeedPuzzling\Web\Services\ResultPicture\SharedPictures;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Takes the finished picture from the editor and answers its temporary address (SharedPictures) - for the apps, whose
 * shells share, copy and save a picture only from an address of the site.
 */
final class KeepSharedPictureController extends AbstractController
{
    public function __construct(
        readonly private ResultPictureAccess $access,
        readonly private MessageBusInterface $messageBus,
        readonly private RateLimiterFactoryInterface $resultPictureLimiter,
        readonly private LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: '/{_locale}/result/{timeId}/picture/share',
        name: 'result_picture_share',
        requirements: ['timeId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $timeId): JsonResponse
    {
        [, $viewer] = $this->access->require($timeId);

        if ($this->isCsrfTokenValid(ResultPictureController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return self::refuse(Response::HTTP_FORBIDDEN);
        }

        $picture = $request->files->get('picture');

        if (!$picture instanceof UploadedFile || $picture->isValid() === false || $picture->getSize() > SharedPictures::MAX_BYTES) {
            return self::refuse(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($this->resultPictureLimiter->create($viewer->playerId)->consume()->isAccepted() === false) {
            return self::refuse(Response::HTTP_TOO_MANY_REQUESTS);
        }

        try {
            $url = $this->messageBus->dispatch(new KeepSharedPicture($picture->getContent()))->last(HandledStamp::class)?->getResult();
        } catch (\Throwable $exception) {
            $this->logger->warning('A picture made in the editor could not be kept for the app to share', [
                'exception' => $exception,
            ]);

            return self::refuse(Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return is_string($url)
            ? new JsonResponse(['url' => $url], headers: ['Cache-Control' => 'private, no-store'])
            : self::refuse(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    private static function refuse(int $status): JsonResponse
    {
        return new JsonResponse(['url' => null], $status, ['Cache-Control' => 'private, no-store']);
    }
}
