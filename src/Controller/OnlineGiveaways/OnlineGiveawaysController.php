<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineGiveaways;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\OnlineGiveaways\OnlineGiveawayHostView;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The hosts' giveaways of an event (docs/features/online-competitions/venue-parts.md §6, route online_giveaways): every
 * giveaway with its prizes and pieces left, how many people it would draw from now, the draws in order (winner, prize,
 * chosen when and by whom, replaced, the e-mail the event has), Draw / "Draw another one instead" / choose for somebody
 * / skip ahead, its settings, a new one, and the removed ones as history. ONLINE_ROUNDS_MANAGE (= may edit the event).
 * Linked from the event's More tab and the online control room. Never cached: names and e-mails of the event's list.
 */
final class OnlineGiveawaysController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'online_giveaways';

    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly OnlineGiveawayHostView $hostView,
        private readonly OnlineRoundRepository $onlineRoundRepository,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/darky',
            'en' => '/en/online-competitions/{competitionId}/giveaways',
            'es' => '/es/online-competitions/{competitionId}/giveaways',
            'ja' => '/ja/online-competitions/{competitionId}/giveaways',
            'fr' => '/fr/online-competitions/{competitionId}/giveaways',
            'de' => '/de/online-competitions/{competitionId}/giveaways',
        ],
        name: 'online_giveaways',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $competitionId): Response
    {
        // Loaded before the access check: a missing event is 404, not 403
        $competition = $this->competitionRepository->get($competitionId);
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);
        $competitionId = $competition->id->toString();
        $onlineRounds = $this->onlineRoundRepository->ofCompetition($competitionId);
        $organization = $competition->organization ?? $competition->series?->organization;

        $response = $this->render('online_giveaways/hosts.html.twig', [
            'competition' => $competition,
            'organization_name' => $organization?->name,
            'view' => $this->hostView->of($competition),
            'timezone' => $onlineRounds !== [] ? $onlineRounds[0]->round->displayTimezone() : 'UTC',
            'new_giveaway_id' => Uuid::uuid7()->toString(),
            'csrf_token_id' => self::CSRF_TOKEN_ID,
        ]);

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
