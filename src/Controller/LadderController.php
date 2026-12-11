<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Value\CountryCode;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * /ladder was the Times overview (six top 10s). Since the leaderboards redesign (docs/features/leaderboards.md) the
 * leaderboards open on the MSP Rating and the times are Records - the old addresses answer with a permanent redirect:
 * /ladder to the rating, /ladder/country/{code} to that country's 500-piece solo Records - a preset board's country is
 * a path open to everybody, as the overview of a country was.
 */
final class LadderController extends AbstractController
{
    #[Route(
        path: [
            'cs' => '/zebricek',
            'en' => '/en/ladder',
            'es' => '/es/escalera',
            'ja' => '/ja/リーダーボード',
            'fr' => '/fr/classement',
            'de' => '/de/rangliste',
        ],
        name: 'ladder',
    )]
    #[Route(
        path: [
            'cs' => '/zebricek/zeme/{countryCode}',
            'en' => '/en/ladder/country/{countryCode}',
            'es' => '/es/escalera/pais/{countryCode}',
            'ja' => '/ja/リーダーボード/国/{countryCode}',
            'fr' => '/fr/classement/pays/{countryCode}',
            'de' => '/de/rangliste/land/{countryCode}',
        ],
        name: 'ladder_country',
    )]
    public function __invoke(null|string $countryCode): Response
    {
        if ($countryCode === null) {
            return $this->redirectToRoute('msp_rating_ladder', [], Response::HTTP_MOVED_PERMANENTLY);
        }

        $country = CountryCode::fromCode($countryCode);

        if ($country === null) {
            throw $this->createNotFoundException();
        }

        return $this->redirectToRoute('ladder_solo_500_pieces_country', ['countryCode' => $country->name], Response::HTTP_MOVED_PERMANENTLY);
    }
}
