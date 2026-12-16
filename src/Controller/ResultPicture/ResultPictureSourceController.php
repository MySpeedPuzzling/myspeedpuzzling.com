<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultPicture;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use SpeedPuzzling\Web\Services\ResultPicture\ResultPictureAccess;
use SpeedPuzzling\Web\Services\ResultPicture\ResultPictureSources;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * A picture for the editor's canvas, from this site on purpose: the images host answers with its cross-origin header only
 * when the request that filled its cache carried an Origin, and a canvas that drew a picture without it can never be saved
 * (docs/features/result-picture.md "Why the pictures come from the site").
 */
final class ResultPictureSourceController extends AbstractController
{
    private const array TYPES = [
        IMAGETYPE_JPEG => 'image/jpeg',
        IMAGETYPE_PNG => 'image/png',
        IMAGETYPE_WEBP => 'image/webp',
        IMAGETYPE_GIF => 'image/gif',
        IMAGETYPE_AVIF => 'image/avif',
    ];

    public function __construct(
        readonly private ResultPictureAccess $access,
        readonly private Filesystem $filesystem,
    ) {
    }

    #[Route(
        path: '/{_locale}/result/{timeId}/picture/source/{key}',
        name: 'result_picture_source',
        requirements: ['timeId' => Requirement::UID_RFC4122, 'key' => '[0-9a-f]{16}'],
        methods: ['GET'],
    )]
    public function __invoke(string $timeId, string $key): Response
    {
        [$result, $viewer] = $this->access->require($timeId);
        $path = ResultPictureSources::pathOf($result, $viewer->playerId, $key);

        if ($path === null) {
            throw $this->createNotFoundException();
        }

        try {
            $content = $this->filesystem->read($path);
        } catch (FilesystemException) {
            // The editor goes on with another picture, or offers the share sheet
            return new Response(status: Response::HTTP_SERVICE_UNAVAILABLE, headers: ['Cache-Control' => 'no-store']);
        }

        $size = @getimagesizefromstring($content);
        $type = $size === false ? null : (self::TYPES[$size[2]] ?? null);

        if ($type === null) {
            throw $this->createNotFoundException();
        }

        $response = new Response($content, Response::HTTP_OK, [
            'Content-Type' => $type,
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
        ]);
        // The key is made of the stored path, and a stored picture never changes
        $response->setPrivate();
        $response->setMaxAge(86400);
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }
}
