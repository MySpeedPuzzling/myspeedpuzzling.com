<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\LinkLeaguePartners;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueUnlinkedPartner;
use SpeedPuzzling\Web\Results\LeagueManage\LinkedLeaguePartners;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Value\League\LeagueLinkVia;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Link N partners to their teams" of the teams page (LinkLeaguePartners; docs/features/internal-api.md "Leagues"):
 * everybody who plays with one league team without being linked to it. `dryRun` is required - never a write by
 * omission. Answers who was (dry run: would be) linked and who was left out, with the reason.
 */
final class LinkLeaguePartnersController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueApiReader $reader,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/links/partners',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(string $leagueId, Request $request): JsonResponse
    {
        $league = $this->reader->get($leagueId);
        $leagueId = $league->id->toString();
        $input = InternalApiInput::fromRequest($request, ['dryRun']);
        $dryRun = $input->bool('dryRun');

        if ($dryRun === null && $input->hasError('dryRun') === false) {
            $input->addError('dryRun', 'is required - true answers what would happen, false does it.');
        }

        $input->throwIfInvalid();
        assert($dryRun !== null);

        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new LinkLeaguePartners(
            leagueId: $leagueId,
            dryRun: $dryRun,
            via: LeagueLinkVia::Api,
        ));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        $result = $dispatched->last(HandledStamp::class)?->getResult();
        assert($result instanceof LinkedLeaguePartners);

        if ($dryRun === false && $result->linked !== []) {
            $this->leagueLiveUpdates->changed($leagueId);
        }

        $teams = array_column($this->reader->entrants($league), 'name', 'id');
        $person = static fn (LeagueUnlinkedPartner $partner): array => [
            'participantIds' => $partner->participantIds,
            'name' => $partner->name,
            'entrantId' => $partner->entrantId,
            'team' => $teams[$partner->entrantId] ?? null,
        ];

        return new JsonResponse([
            'leagueId' => $leagueId,
            'dryRun' => $dryRun,
            'linkedCount' => count($result->linked),
            'leftOutCount' => count($result->leftOut),
            'linked' => array_map($person, $result->linked),
            'leftOut' => array_map(static fn (LeagueUnlinkedPartner $partner): array => [
                ...$person($partner),
                'reason' => $partner->leftOut?->value,
                'otherTeams' => array_map(static fn (string $id): array => ['entrantId' => $id, 'team' => $teams[$id] ?? null], $partner->otherEntrantIds),
            ], $result->leftOut),
        ]);
    }
}
