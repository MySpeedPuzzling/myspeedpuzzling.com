<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\EditLeague;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\InternalApi\LeagueRulesInput;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Changes a league's settings (EditLeague - the settings page's Save; docs/features/internal-api.md "Leagues"): `name`,
 * `slug`, `description` (null clears), `category` (409 `category_locked` once it has rounds), `rules` - a field left
 * out keeps its value, and so does a rule family left out of `rules`. The home moves by PUT …/home.
 */
final class UpdateLeagueController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueApiReader $reader,
        private readonly LeagueRulesInput $rulesInput,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['PATCH'],
    )]
    public function __invoke(string $leagueId, Request $request): JsonResponse
    {
        $league = $this->reader->get($leagueId);
        $leagueId = $league->id->toString();
        $body = InternalApiJsonBody::parse($request);
        $input = new InternalApiInput($body, LeagueApiFields::UPDATE);
        $name = $input->has('name') ? $input->string('name', required: true) : $league->name;
        $category = $input->has('category') ? LeagueApiFields::category($input, required: true) : $league->category;
        $slug = $input->has('slug') ? $input->string('slug', required: true) : null;
        $description = $input->has('description') ? $input->string('description') : $league->description;
        $input->throwIfInvalid();

        $rules = $input->has('rules') ? $this->rulesInput->read($body['rules'], $league->rules()) : $league->rules();

        if ($rules instanceof JsonResponse) {
            return $rules;
        }

        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new EditLeague(
            leagueId: $leagueId,
            name: (string) $name,
            description: $description,
            category: $category ?? $league->category,
            rules: $rules,
            slug: $slug,
        ));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        $this->leagueLiveUpdates->changed($leagueId);

        return new JsonResponse($this->reader->league($this->reader->get($leagueId)));
    }
}
