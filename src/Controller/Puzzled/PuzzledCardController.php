<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Puzzled;

use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetYearRecap;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardFacts;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCards;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardSignature;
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
 * A player's own "Puzzled 2026" share image (PuzzledCards): the Story 9:16 or the og 1200×630, in the style the
 * player picked (PuzzledCardStyle) and the language of the URL. The `{version}` carries the owner and the server's signature (PuzzledCardSignature) - the apps' share bridge
 * fetches it WITHOUT cookies, so the session is never asked: who may get it is decided by the card's owner alone
 * (PuzzledFeature::isOwnCardServed() - while the flag is off only an admin's own card, a non-admin's card is a 404 even
 * with a valid signature) - or by an admin's session, for the read-only share step of an `?as=` preview
 * (PuzzledFeature::isCardServedTo()). Any part changed, an old card version, the wrong extension: 404. A GET never computes a
 * recap (the story did): the card shows what the story showed. The facts are read on every request and an outdated
 * URL is a 404 even when its file is still kept (a player who went private never keeps their name on an old card).
 *
 * Headers: `public, max-age=3600` only while the flag is on (an old card leaves shared caches within the hour); while
 * the feature is dark `private, no-store`, so no shared cache keeps one. Never indexed.
 */
final class PuzzledCardController extends AbstractController
{
    public const int YEAR = 2026;
    public const int SHARED_CACHE_SECONDS = 3600;

    public function __construct(
        readonly private PuzzledCardSignature $signature,
        readonly private PuzzledFeature $puzzledFeature,
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private GetYearRecap $getYearRecap,
        readonly private PuzzledCards $puzzledCards,
    ) {
    }

    #[Route(
        path: '/{_locale}/puzzled/2026/card/{variant}/{style}/{version}.{ext}',
        name: 'puzzled_card',
        requirements: [
            '_locale' => 'en|cs|es|ja|fr|de',
            'variant' => 'story|og',
            'style' => PuzzledCardStyle::ROUTE_REQUIREMENT,
            'version' => PuzzledCardSignature::PATTERN,
            'ext' => 'png|jpg',
        ],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $variant, string $style, string $version, string $ext): Response
    {
        $cardVariant = PuzzledCardVariant::from($variant);
        $cardStyle = PuzzledCardStyle::from($style);
        $locale = $request->getLocale();
        $signed = $this->signature->verify($version, self::YEAR, $cardVariant, $cardStyle, $locale);

        if ($signed === null) {
            throw new NotFoundHttpException();
        }

        // PlayerNotFound is a 404 itself
        $owner = $this->getPlayerProfile->byId($signed['playerId']);

        if ($this->puzzledFeature->isCardServedTo($owner) === false) {
            throw new NotFoundHttpException();
        }

        $recap = $this->getYearRecap->forOwner($owner->playerId, self::YEAR);

        if ($recap === null) {
            throw new NotFoundHttpException();
        }

        $facts = PuzzledCardFacts::of($recap, $owner);

        // An old URL (the player went private, the name changed, the year was recomputed…) is no card - checked BEFORE
        // a kept file is served, so an old image (a real name, old covers) never outlives the facts it showed. The
        // story hands out the new URL.
        if (
            $this->puzzledCards->versionOf($facts, $cardVariant, $cardStyle, $locale) !== $signed['cardVersion']
            || PuzzledCards::extensionOf($facts, $cardVariant) !== $ext
        ) {
            throw new NotFoundHttpException();
        }

        $kept = $this->puzzledCards->kept($owner->playerId, $signed['cardVersion'], $ext)
            ?? $this->puzzledCards->get($facts, $cardVariant, $cardStyle, $locale);

        $isPng = str_starts_with($kept->content, "\x89PNG");

        $response = new Response($kept->content, Response::HTTP_OK, [
            'Content-Type' => $isPng ? 'image/png' : 'image/jpeg',
            'Content-Disposition' => sprintf('inline; filename="puzzled-2026-%s-%s.%s"', $cardVariant->value, $cardStyle->value, $isPng ? 'png' : 'jpg'),
            'X-Robots-Tag' => 'noindex',
            'X-Content-Type-Options' => 'nosniff',
        ]);

        if ($this->puzzledFeature->isOn()) {
            // One hour, never immutable: a shared cache (Cloudflare) keeps an old card at most that long after its
            // owner went private - a miss costs little, the kept file is served without drawing it again
            $response->setPublic();
            $response->setMaxAge(self::SHARED_CACHE_SECONDS);
            // The session is never read here, but a signed-in browser carries its cookie: the card is the same bytes
            // for everybody, so Symfony must not turn it private
            $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        } else {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
