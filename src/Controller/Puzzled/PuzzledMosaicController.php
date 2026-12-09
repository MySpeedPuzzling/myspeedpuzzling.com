<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Puzzled;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetPuzzledPublicPage;
use SpeedPuzzling\Web\Query\GetYearRecap;
use SpeedPuzzling\Web\Services\Card\CardVersion;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledFeature;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledMosaic;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The colour slide's picture (PuzzledMosaic, docs/features/puzzled-2026.md "Colours"): the covers of a player's year
 * sorted by colour inside one big jigsaw piece, a transparent WebP. Asked only by the story page itself, so the session
 * decides (PuzzledFeature::isMosaicServedTo()): the owner's own story, or an admin (the `?as=` preview) - or anybody the
 * owner's opt-in public page is open to (PuzzledFeature::isPublicPageOpenTo(), asked again on every request: a page
 * turned off takes its picture with it). Anybody else, and everybody while dark but an admin, gets a 404. `{version}` is the mosaic's hash (PuzzledMosaic::versionOf()):
 * the facts are read on every request and an old version is a 404 even when its file is still kept (a puzzle whose
 * picture went secret never stays on an old mosaic). A GET never computes a recap (the story did).
 *
 * Headers: `private, no-store` (personal, like the story; the kept file makes a repeat cheap). Never indexed.
 */
final class PuzzledMosaicController extends AbstractController
{
    public const int YEAR = 2026;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PuzzledFeature $puzzledFeature,
        readonly private GetYearRecap $getYearRecap,
        readonly private PuzzledMosaic $puzzledMosaic,
        readonly private GetPuzzledPublicPage $getPuzzledPublicPage,
    ) {
    }

    #[Route(
        path: '/{_locale}/puzzled/2026/mosaic/{playerId}/{version}.webp',
        name: 'puzzled_mosaic',
        requirements: [
            '_locale' => 'en|cs|es|ja|fr|de',
            'playerId' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}',
            'version' => '[0-9a-f]{16}',
        ],
        methods: ['GET'],
    )]
    public function __invoke(string $playerId, string $version): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($this->puzzledFeature->isMosaicServedTo($viewer, $playerId) === false) {
            // Before anything is looked up: while dark nobody else learns whether the player or a recap exists
            if ($this->puzzledFeature->isPublicPageVisible() === false) {
                throw new NotFoundHttpException();
            }

            $page = $this->getPuzzledPublicPage->byPlayerId($playerId, self::YEAR, $viewer?->playerId);

            if ($page === null || $this->puzzledFeature->isPublicPageOpenTo($page) === false) {
                throw new NotFoundHttpException();
            }
        }

        if (Uuid::isValid($playerId) === false || CardVersion::looksValid($version) === false) {
            throw new NotFoundHttpException();
        }

        $colours = $this->getYearRecap->forOwner($playerId, self::YEAR)?->colours;

        if ($colours === null || $colours->tiles === [] || $this->puzzledMosaic->versionOf($playerId, $colours) !== $version) {
            throw new NotFoundHttpException();
        }

        $image = $this->puzzledMosaic->kept($playerId, $version) ?? $this->puzzledMosaic->get($playerId, $colours);

        $response = new Response($image->content, Response::HTTP_OK, [
            'Content-Type' => 'image/webp',
            'X-Robots-Tag' => 'noindex',
            'X-Content-Type-Options' => 'nosniff',
        ]);

        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
