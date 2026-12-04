<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\EventSubscriber\InternalApiAuditSubscriber;
use SpeedPuzzling\Web\Message\CreateLeague;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\InternalApi\LeagueRulesInput;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A new league, unpublished (CreateLeague; docs/features/internal-api.md "Leagues"): `name` and `category` required,
 * exactly one home (`seriesId` or `organizationId`), `slug` (generated from the name when left out), `description`,
 * `rules` (LeagueRulesInput - families left out take the defaults). 201 + the league; refusals 422/409 with `code`.
 */
final class CreateLeagueController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueApiReader $reader,
        private readonly LeagueRulesInput $rulesInput,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    #[Route(path: '/internal-api/leagues', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        $body = InternalApiJsonBody::parse($request);
        $input = new InternalApiInput($body, LeagueApiFields::CREATE);
        $name = $input->string('name', required: true);
        $category = LeagueApiFields::category($input, required: true);
        $seriesId = $input->id('seriesId');
        $organizationId = $input->id('organizationId');
        $slug = $input->string('slug');
        $description = $input->string('description');
        $input->throwIfInvalid();

        $rules = $this->rulesInput->read($body['rules'] ?? [], new LeagueRules());

        if ($rules instanceof JsonResponse) {
            return $rules;
        }

        $leagueId = Uuid::uuid7();
        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new CreateLeague(
            leagueId: $leagueId,
            name: (string) $name,
            category: $category ?? throw new \LogicException('Checked above.'),
            seriesId: $seriesId,
            organizationId: $organizationId,
            actingPlayerId: null,
            slug: $slug,
            description: $description,
            rules: $rules,
        ));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        $this->leagueLiveUpdates->changed($leagueId->toString());
        $request->attributes->set(InternalApiAuditSubscriber::CREATED_ID_ATTRIBUTE, $leagueId->toString());

        return new JsonResponse($this->reader->league($this->reader->get($leagueId->toString())), Response::HTTP_CREATED);
    }
}
