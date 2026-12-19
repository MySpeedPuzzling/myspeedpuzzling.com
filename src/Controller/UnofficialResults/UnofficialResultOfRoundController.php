<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\UnofficialResults;

use SpeedPuzzling\Web\Exceptions\UnofficialResultNotFound;
use SpeedPuzzling\Web\Query\GetUnofficialResultRounds;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Where "Your time was accepted / not accepted" leads (the bell, the push): the venue's "Send your time" page, which lists
 * what the signed-in player sent and the answer (docs/features/online-competitions/venue-parts.md §5)
 */
final class UnofficialResultOfRoundController extends AbstractController
{
    // Any uuid (fixtures' ids are not of a version)
    private const string ID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(
        private readonly GetUnofficialResultRounds $getUnofficialResultRounds,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/neoficialni-vysledek/kolo/{roundId}',
            'en' => '/en/unofficial-result/round/{roundId}',
            'es' => '/es/unofficial-result/round/{roundId}',
            'ja' => '/ja/unofficial-result/round/{roundId}',
            'fr' => '/fr/unofficial-result/round/{roundId}',
            'de' => '/de/unofficial-result/round/{roundId}',
        ],
        name: 'unofficial_result_of_round',
        requirements: ['roundId' => self::ID],
        methods: ['GET'],
    )]
    public function __invoke(string $roundId): RedirectResponse
    {
        $slug = $this->getUnofficialResultRounds->venueSlugOfRound($roundId);

        if ($slug === null) {
            throw new UnofficialResultNotFound();
        }

        return $this->redirectToRoute('online_venue_send_time', ['slug' => $slug]);
    }
}
