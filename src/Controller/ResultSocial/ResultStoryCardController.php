<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultSocial;

use SpeedPuzzling\Web\Query\GetReactableResult;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionsFeature;
use SpeedPuzzling\Web\Services\ResultSocial\ResultStoryCard;
use SpeedPuzzling\Web\Services\ResultSocial\ResultStorySignature;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * A result's story card image (docs/features/home-feed/phase-3-reactions-share.md D-card-url), by its signed URL: the
 * apps' `share` bridge downloads it WITHOUT cookies, so the gate is the card's OWNER, never the session - the signature,
 * the result public now (tracker's own setting, not needing verification, not unfinished, not a relay leg, puzzle not
 * secret, picture not held back), FEED_REACTIONS on for the tracker (an admin's card while dark). Checked live on every
 * request: a privacy switch 404s it at once, and no shared cache may keep it (`private, no-cache`).
 * In NativePathConfiguration::DOWNLOAD_ROUTES - never a WebView visit.
 */
final class ResultStoryCardController extends AbstractController
{
    public function __construct(
        readonly private ReactionsFeature $reactionsFeature,
        readonly private ResultStorySignature $signature,
        readonly private GetReactableResult $getReactableResult,
        readonly private PlayerRepository $playerRepository,
        readonly private ResultStoryCard $resultStoryCard,
    ) {
    }

    #[Route(
        path: '/{_locale}/result/{timeId}/story/{signature}.jpg',
        name: 'result_social_story_card',
        requirements: ['timeId' => Requirement::UID_RFC4122, 'signature' => ResultStorySignature::PATTERN],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $timeId, string $signature): Response
    {
        $locale = $request->getLocale();

        if ($this->signature->isValid($signature, $timeId, $locale) === false) {
            throw $this->createNotFoundException();
        }

        $result = $this->getReactableResult->forCard($timeId);

        if ($result === null || $result->isPublic === false || $result->trackerId === null) {
            throw $this->createNotFoundException();
        }

        if ($this->reactionsFeature->isOnFor($this->playerRepository->get($result->trackerId)->isAdmin) === false) {
            throw $this->createNotFoundException();
        }

        $jpeg = $this->resultStoryCard->image($result->timeId, $locale);

        if ($jpeg === null) {
            throw $this->createNotFoundException();
        }

        $response = new Response($jpeg);
        $response->headers->set('Content-Type', 'image/jpeg');
        $response->headers->set('Content-Disposition', 'inline; filename="myspeedpuzzling-story.jpg"');
        $response->headers->set('Cache-Control', 'private, no-cache');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
