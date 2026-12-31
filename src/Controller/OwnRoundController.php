<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Query\GetOwnCompeteToken;
use SpeedPuzzling\Web\Query\GetRoundCard;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Where a tap on the lock screen card of an online round leads (docs/features/mobile-apps/lock-screen.md "A round"): the person's own
 * competition page. Its address is the personal link, which never stands in a push, so the card has this one and it works only
 * for whoever is signed in. Without a link of theirs: the round on the event's page.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OwnRoundController extends AbstractController
{
    public function __construct(
        readonly private GetRoundCard $getRoundCard,
        readonly private GetOwnCompeteToken $getOwnCompeteToken,
        readonly private IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/moje-kolo/{roundId}',
            'en' => '/en/my-round/{roundId}',
            'es' => '/es/mi-ronda/{roundId}',
            'ja' => '/ja/my-round/{roundId}',
            'fr' => '/fr/ma-manche/{roundId}',
            'de' => '/de/meine-runde/{roundId}',
        ],
        name: 'own_round',
        methods: ['GET'],
    )]
    public function __invoke(string $roundId): RedirectResponse
    {
        $facts = Uuid::isValid($roundId) ? $this->getRoundCard->facts($roundId) : null;
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($facts === null) {
            throw new CompetitionRoundNotFound();
        }

        $token = $player !== null ? $this->getOwnCompeteToken->ofRound($roundId, $player->playerId) : null;
        $event = $facts->event->routeName();

        if ($token !== null) {
            $response = $this->redirectToRoute('compete_page', ['token' => $token]);
        } elseif ($event !== null && $this->isCompetitionPubliclyVisible->check($facts->competitionId)) {
            $response = $this->redirectToRoute($event, [...$facts->event->routeParameters(), '_fragment' => 'round-' . $facts->roundId]);
        } else {
            throw new CompetitionRoundNotFound();
        }

        // The address it leads to is the personal link
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
