<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultPicture;

use SpeedPuzzling\Web\Entity\ResultPhoto;
use SpeedPuzzling\Web\Services\ResultPicture\ResultPictureAccess;
use SpeedPuzzling\Web\Services\ResultPicture\ResultPictureFacts;
use SpeedPuzzling\Web\Services\ResultPicture\ResultPictureSources;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * "Create your picture" (docs/features/result-picture.md): the editor that puts a result on the player's own photo or on
 * the puzzle's picture, for a story, a post or a square. Everything is drawn in the browser; this page brings the texts,
 * the numbers and the addresses of the pictures.
 *
 * A result without any picture to draw on (its puzzle is still a secret and it has no photo) has nothing to edit: it goes
 * to the share sheet.
 */
final class ResultPictureController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'result_picture';

    public function __construct(
        readonly private ResultPictureAccess $access,
        readonly private ResultPictureFacts $resultPictureFacts,
        #[Autowire(param: 'resultPhotos')]
        readonly private bool $resultPhotos,
    ) {
    }

    #[Route(
        path: '/{_locale}/result/{timeId}/picture',
        name: 'result_picture',
        requirements: ['timeId' => Requirement::UID_RFC4122],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $timeId): Response
    {
        [$result, $viewer] = $this->access->require($timeId);

        $box = ResultPictureSources::boxOf($result);
        $photos = ResultPictureSources::photosOf($result, $viewer->playerId);

        // Nothing to draw on - or a puzzle whose picture is still kept secret: the player's photo would show it
        if (($box === null && $photos === []) || $result->puzzleImageHidden) {
            return $this->redirectToRoute('result_social_share', ['timeId' => $result->timeId], Response::HTTP_SEE_OTHER);
        }

        $source = fn (string $path): string => $this->generateUrl('result_picture_source', [
            'timeId' => $result->timeId,
            'key' => ResultPictureSources::keyOf($path),
        ]);

        $response = $this->render('result_picture/editor.html.twig', [
            'result' => $result,
            'facts' => $this->resultPictureFacts->of($result, $viewer, $request->getLocale()),
            'box' => $box !== null ? $source($box) : null,
            'photos' => array_map($source, $photos),
            'max_photos' => ResultPhoto::MAX_PHOTOS,
            // A new photo joins the result: only for whoever may edit it
            'can_keep_photos' => $this->resultPhotos && $result->isEditableBy($viewer->playerId),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
