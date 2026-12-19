<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Puzzled;

use SpeedPuzzling\Web\Query\GetYearRecap;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardFacts;
use SpeedPuzzling\Web\Services\Card\CardVersion;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCards;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardUrls;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledFeature;
use SpeedPuzzling\Web\Value\PuzzledCardStyle;
use SpeedPuzzling\Web\Value\PuzzledCardVariant;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The community's "Puzzled 2026" share image (Jan 2026-12-19): what a guest and a player without a solve yet share at
 * the end of their story. It is nobody's - the community snapshot's totals and its podium of puzzles (secret ones
 * already left out by GetYearRecap), "Puzzlers around the world" where a name would stand - so the URL is not signed:
 * the same bytes for everybody, the apps' share bridge downloads it without cookies. The `{version}` is the card's
 * version (PuzzledCards::versionOf()): only the current card is drawn, any other is a 404, so the URL space is a
 * handful of cards (styles × variants × locales) per snapshot. A GET never computes the snapshot.
 *
 * Headers as the player's card (PuzzledCardController): `public, max-age=3600`, never immutable (it follows the
 * snapshot); `no-store` for a card drawn without a cover it should have. Never indexed.
 */
final class PuzzledCommunityCardController extends AbstractController
{
    public function __construct(
        readonly private PuzzledFeature $puzzledFeature,
        readonly private GetYearRecap $getYearRecap,
        readonly private PuzzledCards $puzzledCards,
    ) {
    }

    #[Route(
        path: '/{_locale}/puzzled/2026/community-card/{variant}/{style}/{version}.{ext}',
        name: 'puzzled_community_card',
        requirements: [
            '_locale' => 'en|cs|es|ja|fr|de',
            'variant' => 'story|og',
            'style' => PuzzledCardStyle::ROUTE_REQUIREMENT,
            'version' => '[0-9a-f]{' . CardVersion::LENGTH . '}',
            'ext' => 'png|jpg',
        ],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $variant, string $style, string $version, string $ext): Response
    {
        if ($this->puzzledFeature->isCommunityCardServed() === false) {
            throw new NotFoundHttpException();
        }

        $cardVariant = PuzzledCardVariant::from($variant);
        $cardStyle = PuzzledCardStyle::from($style);
        $locale = $request->getLocale();
        $recap = $this->getYearRecap->forCommunity(PuzzledCardController::YEAR);

        if ($recap === null) {
            throw new NotFoundHttpException();
        }

        $facts = PuzzledCardFacts::community(PuzzledCardController::YEAR, $recap->community);

        // Only the styles the share step offers (never "From my puzzles"), only the current card
        if (
            in_array($cardStyle, PuzzledCardUrls::offered($facts), true) === false
            || $this->puzzledCards->versionOf($facts, $cardVariant, $cardStyle, $locale) !== $version
            || PuzzledCards::extensionOf($facts, $cardVariant) !== $ext
        ) {
            throw new NotFoundHttpException();
        }

        $card = $this->puzzledCards->get($facts, $cardVariant, $cardStyle, $locale);

        $response = new Response($card->content, Response::HTTP_OK, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => sprintf('inline; filename="puzzled-2026-%s-%s.jpg"', $cardVariant->value, $cardStyle->value),
            'X-Robots-Tag' => 'noindex',
            'X-Content-Type-Options' => 'nosniff',
        ]);

        if ($card->complete === false) {
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        }

        $response->setPublic();
        $response->setMaxAge(PuzzledCardController::SHARED_CACHE_SECONDS);
        // The same bytes for everybody: a signed-in browser's cookie must not turn it private
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }
}
