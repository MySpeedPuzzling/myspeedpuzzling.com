<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultPicture;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\AddPhotoToResult;
use SpeedPuzzling\Web\Services\ResultPicture\ResultPictureAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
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
 * A photo added in the picture editor joins the result (docs/features/result-picture.md) - sent by the editor beside the
 * share, which never waits for it and never fails with it.
 */
final class KeepResultPicturePhotoController extends AbstractController
{
    /** The editor sends it made smaller (assets/image_compression.js): a few hundred kB */
    private const int MAX_BYTES = 12 * 1024 * 1024;

    public function __construct(
        readonly private ResultPictureAccess $access,
        readonly private MessageBusInterface $messageBus,
        readonly private RateLimiterFactoryInterface $resultPictureLimiter,
        readonly private LoggerInterface $logger,
        #[Autowire(param: 'resultPhotos')]
        readonly private bool $resultPhotos,
    ) {
    }

    #[Route(
        path: '/{_locale}/result/{timeId}/picture/photo',
        name: 'result_picture_photo',
        requirements: ['timeId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $timeId): JsonResponse
    {
        [$result, $viewer] = $this->access->require($timeId);

        if ($this->resultPhotos === false || $result->isEditableBy($viewer->playerId) === false) {
            throw $this->createNotFoundException();
        }

        if ($this->isCsrfTokenValid(ResultPictureController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return self::answer(false, Response::HTTP_FORBIDDEN);
        }

        $photo = $request->files->get('photo');
        $token = $request->request->getString('photo_token');

        if (!$photo instanceof UploadedFile || $photo->getSize() > self::MAX_BYTES || preg_match('/^' . AddPhotoToResult::TOKEN_PATTERN . '$/D', $token) !== 1) {
            return self::answer(false, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($this->resultPictureLimiter->create($viewer->playerId)->consume()->isAccepted() === false) {
            return self::answer(false, Response::HTTP_TOO_MANY_REQUESTS);
        }

        try {
            $kept = $this->messageBus
                ->dispatch(new AddPhotoToResult($result->timeId, $viewer->playerId, $photo, $token))
                ->last(HandledStamp::class)
                ?->getResult() === true;
        } catch (\Throwable $exception) {
            $this->logger->warning('A photo from the picture editor could not be kept with its result', [
                'solving_time_id' => $result->timeId,
                'exception' => $exception,
            ]);

            return self::answer(false, Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return self::answer($kept, $kept ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    private static function answer(bool $kept, int $status): JsonResponse
    {
        return new JsonResponse(['kept' => $kept], $status, ['Cache-Control' => 'private, no-store']);
    }
}
