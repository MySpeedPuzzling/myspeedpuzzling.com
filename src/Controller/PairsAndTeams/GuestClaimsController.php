<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PairsAndTeams;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetGuestClaims;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Find results with you" (docs/features/pairs-and-teams/guest-claims.md): guests in other people's pairs and teams
 * whose name fits the player, the claims waiting for an answer, and a search by another name or a person.
 */
final class GuestClaimsController extends AbstractController
{
    /** Names typed on the page - kept in the address only, never stored */
    private const int MAX_TYPED_NAMES = 3;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetGuestClaims $getGuestClaims,
        readonly private PlayerRepository $playerRepository,
    ) {
    }

    #[Route(
        path: '/{_locale}/pairs-and-teams/find-me',
        name: 'guest_claims',
        methods: ['GET'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        $typedNames = array_slice(array_values(array_filter(
            array_map(static fn (string $name): string => mb_substr(trim($name), 0, 50), explode(',', $request->query->getString('name'))),
            static fn (string $name): bool => $name !== '',
        )), 0, self::MAX_TYPED_NAMES);

        $personCode = trim($request->query->getString('person'), "# \t\n\r\0");
        $pickedPartnerId = null;
        $personUnknown = false;

        if ($personCode !== '') {
            try {
                $pickedPartnerId = $this->playerRepository->getByCode($personCode)->id->toString();
            } catch (PlayerNotFound) {
                $personUnknown = true;
            }
        }

        $names = $this->getGuestClaims->namesOf($player->playerId, $typedNames);

        return $this->render('pairs_and_teams/guest_claims.html.twig', [
            'names' => $names,
            'typed_names' => $typedNames,
            'person_code' => $personCode,
            'person_unknown' => $personUnknown,
            'candidates' => $this->getGuestClaims->candidatesFor($player->playerId, $names, $pickedPartnerId),
            'pending_claims' => $this->getGuestClaims->pendingOf($player->playerId),
        ]);
    }
}
