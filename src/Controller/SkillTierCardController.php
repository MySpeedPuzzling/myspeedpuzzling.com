<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Component\PlayerHeader;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetSkillTierProgress;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PlayerSkillCalculator;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\SkillTierStanding;
use SpeedPuzzling\Web\Value\SkillTierState;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The details of a player's skill tier (docs/features/player-header.md "The line under the tabs"): a tap on the tier under
 * the profile's tabs opens them in the shared card window (players_card_controller.js). Two statements: the profile, and
 * the share a week ago or - without a tier - how many puzzles count so far.
 *
 * There is no page of it: an address opened by itself goes to the same numbers on Statistics.
 */
final class SkillTierCardController extends AbstractController
{
    public function __construct(
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private GetSkillTierProgress $getSkillTierProgress,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/uroven-dovednosti/karta/{playerId}',
            'en' => '/en/skill-tier/card/{playerId}',
            'es' => '/es/nivel-de-habilidad/tarjeta/{playerId}',
            'ja' => '/ja/skill-tier/card/{playerId}',
            'fr' => '/fr/niveau-de-competence/carte/{playerId}',
            'de' => '/de/skill-stufe/karte/{playerId}',
        ],
        name: 'skill_tier_card',
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $playerId): Response
    {
        if ($request->headers->get('Turbo-Frame') !== PlayerCardController::FRAME_ID) {
            $response = $this->redirect($this->generateUrl('player_statistics', ['playerId' => $playerId]) . '#how-fast');
            $response->setVary('Turbo-Frame', false);

            return $response;
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        try {
            $player = $this->getPlayerProfile->byId($playerId);
            $standing = SkillTierStanding::of($player, $viewer, besideSomething: false);

            if ($standing === null || $standing->hasDetails() === false) {
                throw new PlayerNotFound();
            }
        } catch (PlayerNotFound) {
            // The same 404 for every reason - blocked, private, out of the rankings, not for this viewer
            $response = $this->render('players/_card_unavailable.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
            $response->setVary('Turbo-Frame', false);

            return $response;
        }

        $hasTier = $standing->state === SkillTierState::Tier;

        $response = $this->render('skill_tier/_card_frame.html.twig', [
            'player' => $player,
            'own' => $viewer?->playerId === $player->playerId,
            'standing' => $standing,
            'before' => $hasTier ? $this->getSkillTierProgress->shareAWeekAgo($player->playerId, $this->clock->now()) : null,
            'counting' => $hasTier ? 0 : $this->getSkillTierProgress->countingPuzzles($player->playerId),
            'needed' => PlayerSkillCalculator::MINIMUM_QUALIFYING_PUZZLES,
            'solvers' => PlayerSkillCalculator::MIN_SOLVERS_PER_PUZZLE,
            'pieces' => PlayerHeader::TIER_PIECES_COUNT,
        ]);
        $response->setVary('Turbo-Frame', false);

        return $response;
    }
}
