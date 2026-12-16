<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultPicture;

use SpeedPuzzling\Web\Services\ResultPicture\SharedPictures;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A picture under its temporary address (SharedPictures): asked for by the app's shell, without cookies - the signed
 * address is the key, and it ends after half an hour. Never cached, never indexed.
 */
final class SharedPictureController extends AbstractController
{
    public function __construct(
        readonly private SharedPictures $sharedPictures,
    ) {
    }

    #[Route(
        path: '/shared-picture/{token}/{expires}/{signature}.{ext}',
        name: 'shared_picture',
        requirements: [
            'token' => SharedPictures::TOKEN_PATTERN,
            'expires' => SharedPictures::EXPIRES_PATTERN,
            'signature' => SharedPictures::TOKEN_PATTERN,
            'ext' => 'jpg|png',
        ],
        methods: ['GET'],
    )]
    public function __invoke(string $token, string $expires, string $signature, string $ext): Response
    {
        $picture = $this->sharedPictures->read($token, $expires, $signature, $ext);

        if ($picture === null) {
            throw $this->createNotFoundException();
        }

        return new Response($picture, Response::HTTP_OK, [
            'Content-Type' => $ext === 'png' ? 'image/png' : 'image/jpeg',
            'Content-Disposition' => sprintf('inline; filename="myspeedpuzzling.%s"', $ext),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
