<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Puzzled;

use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetYearRecap;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardFacts;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCards;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardSignature;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledFeature;
use SpeedPuzzling\Web\Value\PuzzledCardVariant;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A player's own "Puzzled 2026" share image (PuzzledCards): the Story 9:16 or the og 1200×630, in the language of
 * the URL. The `{version}` carries the owner and the server's signature (PuzzledCardSignature) - the apps' share bridge
 * fetches it WITHOUT cookies, so the session is never asked: who may get it is decided by the card's owner alone
 * (PuzzledFeature::isOwnCardServed() - while the flag is off only an admin's own card, a non-admin's card is a 404 even
 * with a valid signature). Any part changed, an old card version, the wrong extension: 404. A GET never computes a
 * recap (the story did): the card shows what the story showed.
 *
 * Headers: `public, max-age=31536000, immutable` only while the flag is on (the URL's bytes never change); while the
 * feature is dark `private, no-store`, so no shared cache keeps one. Never indexed.
 */
final class PuzzledCardController extends AbstractController
{
    public const int YEAR = 2026;

    public function __construct(
        readonly private PuzzledCardSignature $signature,
        readonly private PuzzledFeature $puzzledFeature,
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private GetYearRecap $getYearRecap,
        readonly private PuzzledCards $puzzledCards,
    ) {
    }

    #[Route(
        path: '/{_locale}/puzzled/2026/card/{variant}/{version}.{ext}',
        name: 'puzzled_card',
        requirements: [
            '_locale' => 'en|cs|es|ja|fr|de',
            'variant' => 'story|og',
            'version' => PuzzledCardSignature::PATTERN,
            'ext' => 'png|jpg',
        ],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $variant, string $version, string $ext): Response
    {
        $cardVariant = PuzzledCardVariant::from($variant);
        $locale = $request->getLocale();
        $signed = $this->signature->verify($version, self::YEAR, $cardVariant, $locale);

        if ($signed === null) {
            throw new NotFoundHttpException();
        }

        // PlayerNotFound is a 404 itself
        $owner = $this->getPlayerProfile->byId($signed['playerId']);

        if ($this->puzzledFeature->isOwnCardServed($owner) === false) {
            throw new NotFoundHttpException();
        }

        $kept = $this->puzzledCards->kept($owner->playerId, $signed['cardVersion'], $ext);

        if ($kept === null) {
            $recap = $this->getYearRecap->forOwner($owner->playerId, self::YEAR);

            if ($recap === null) {
                throw new NotFoundHttpException();
            }

            $facts = PuzzledCardFacts::of($recap, $owner);

            // An old URL (the year was recomputed, the name changed…) is no card - the story hands out the new one
            if (
                $this->puzzledCards->versionOf($facts, $cardVariant, $locale) !== $signed['cardVersion']
                || PuzzledCards::extensionOf($facts, $cardVariant) !== $ext
            ) {
                throw new NotFoundHttpException();
            }

            $kept = $this->puzzledCards->get($facts, $cardVariant, $locale);
        }

        $isPng = str_starts_with($kept->content, "\x89PNG");

        $response = new Response($kept->content, Response::HTTP_OK, [
            'Content-Type' => $isPng ? 'image/png' : 'image/jpeg',
            'Content-Disposition' => sprintf('inline; filename="puzzled-2026-%s.%s"', $cardVariant->value, $isPng ? 'png' : 'jpg'),
            'X-Robots-Tag' => 'noindex',
            'X-Content-Type-Options' => 'nosniff',
        ]);

        if ($this->puzzledFeature->isOn()) {
            $response->setPublic();
            $response->setMaxAge(31536000);
            $response->setImmutable();
            // The session is never read here, but a signed-in browser carries its cookie: the card is the same bytes
            // for everybody, so Symfony must not turn it private
            $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        } else {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
