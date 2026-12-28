<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\EventSubscriber\InternalApiAuditSubscriber;
use SpeedPuzzling\Web\FormData\CompetitionRoundFormData;
use SpeedPuzzling\Web\Exceptions\PuzzleHiddenByHand;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\RoundPuzzlesNotAttachable;
use SpeedPuzzling\Web\Message\AddCompetitionRound;
use SpeedPuzzling\Web\Message\AddCompetitionRoundWithPuzzles;
use SpeedPuzzling\Web\Query\GetAdminCompetitions;
use SpeedPuzzling\Web\Query\GetAdminPuzzles;
use SpeedPuzzling\Web\Results\AdminPuzzle;
use SpeedPuzzling\Web\Query\GetCompetitionRoundsForManagement;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Value\RoundTimezone;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionDisplayLiveUpdates;

/**
 * Adds a round to a competition (its slug is generated from the name and never changes afterwards), optionally with
 * its puzzles (`puzzleIds`, the same as PUT /internal-api/rounds/{roundId}/puzzles right after). The puzzles are
 * checked before the round is created - a refused list must not leave a round without its puzzles behind. A puzzle
 * another round of the category has too is accepted (shared puzzles) - the answer names those rounds per puzzle
 * (`sharedWithRounds`).
 *
 * `minutesLimit` is required: whole minutes, or an explicit null = a round without a time limit (a past event
 * backfilled - shown nowhere, like the wizard's backfilled rounds).
 *
 * `revealDelayMinutes` (default 10): minutes after the start when its secret puzzles with an automatic reveal come out.
 * `stopwatchRevealDelayMinutes` (default 0): minutes after the stopwatch start with "Reveal the puzzles" ticked when its
 * secret puzzles with a stopwatch reveal come out.
 */
final class CreateCompetitionRoundController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly ValidatorInterface $validator,
        private readonly GetAdminCompetitions $getAdminCompetitions,
        private readonly GetAdminPuzzles $getAdminPuzzles,
        private readonly GetCompetitionRoundsForManagement $getCompetitionRoundsForManagement,
        private readonly CompetitionRepository $competitionRepository,
        private readonly ClockInterface $clock,
        private readonly CompetitionDisplayLiveUpdates $displayLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/competitions/{competitionId}/rounds',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(string $competitionId, Request $request): JsonResponse
    {
        $competition = $this->getAdminCompetitions->detail($competitionId)->competition;
        $input = InternalApiInput::fromRequest($request, [...RoundInput::FIELDS, 'puzzleIds']);

        // Like the organiser's form: a new round starts in the zone of the event's other rounds, else its country's
        $otherRounds = $this->getCompetitionRoundsForManagement->ofCompetition($competition->competitionId);
        $data = CompetitionRoundFormData::forNewRound($otherRounds !== []
            ? $otherRounds[array_key_last($otherRounds)]->timezone
            : RoundTimezone::resolve(
                null,
                $competition->locationCountryCode,
                $this->competitionRepository->get($competition->competitionId)->series?->locationCountryCode,
            ));
        $startsAt = RoundInput::applyTo($input, $data, noTimeLimitAllowed: true);
        $puzzleIds = $input->idList('puzzleIds');

        if ($input->has('startsAt') === false) {
            $input->addError('startsAt', 'is required.');
        }

        if ($input->has('minutesLimit') === false) {
            $input->addError('minutesLimit', 'is required - minutes, or null for a round without a time limit.');
        }

        $input->addViolations($this->validator->validate($data));
        $input->throwIfInvalid();

        assert($data->name !== null && $startsAt !== null && $data->timezone !== null && $data->revealDelayMinutes !== null && $data->stopwatchRevealDelayMinutes !== null);

        if ($puzzleIds !== null && $puzzleIds !== []) {
            $puzzles = $this->getAdminPuzzles->byIds($puzzleIds);
            $unknownPuzzleIds = array_values(array_diff($puzzleIds, array_keys($puzzles)));

            if ($unknownPuzzleIds !== []) {
                throw new NotFoundHttpException(sprintf('Unknown puzzle ids: %s.', implode(', ', $unknownPuzzleIds)));
            }

            // Attached unhidden, a hidden puzzle would show on the event page (SetCompetitionRoundPuzzlesHandler
            // refuses it too - asked here, so a refused list leaves no round behind)
            $now = $this->clock->now();
            $hiddenPuzzleIds = array_keys(array_filter($puzzles, static fn (AdminPuzzle $puzzle): bool => $puzzle->isImageHiddenAt($now)));

            if ($hiddenPuzzleIds !== []) {
                throw new RoundPuzzlesNotAttachable(sprintf(
                    'Hidden puzzles cannot be attached by the API - they would show on the event page: %s. Attach a secret puzzle on the round\'s page, where its reveal is chosen. Nothing was created.',
                    implode(', ', $hiddenPuzzleIds),
                ));
            }
        }

        $roundId = Uuid::uuid7();
        $addRound = new AddCompetitionRound(
            roundId: $roundId,
            competitionId: $competition->competitionId,
            name: $data->name,
            minutesLimit: $data->minutesLimit,
            startsAt: $startsAt,
            timezone: $data->timezone,
            badgeBackgroundColor: $data->badgeBackgroundColor,
            badgeTextColor: $data->badgeTextColor,
            category: $data->category,
            resultsLink: $data->resultsLink,
            revealDelayMinutes: $data->revealDelayMinutes,
            teamSize: $data->teamSize,
            stopwatchRevealDelayMinutes: $data->stopwatchRevealDelayMinutes,
        );

        // The round and its puzzles in one transaction (AddCompetitionRoundWithPuzzlesHandler dispatches both inside its
        // own): a refused list - checked above, but a puzzle may change meanwhile - rolls the round back too. Never a
        // round without its puzzles, never a 500 for it.
        try {
            $this->messageBus->dispatch(new AddCompetitionRoundWithPuzzles($addRound, $puzzleIds ?? []));
        } catch (PuzzleIsStillSecret | PuzzleHiddenByHand $exception) {
            // An HTTP exception of the handler arrives unwrapped (UnwrapHttpExceptionMiddleware)
            throw new RoundPuzzlesNotAttachable(sprintf('The round was not created - %s', $exception->getMessage()), $exception);
        } catch (PuzzleNotFound $exception) {
            throw new NotFoundHttpException('A puzzle of the list no longer exists. Nothing was created.', $exception);
        }

        // After the commit: the event's displays pick their round again (competition toolkit D5)
        $this->displayLiveUpdates->roundsChanged($competition->competitionId);

        $request->attributes->set(InternalApiAuditSubscriber::CREATED_ID_ATTRIBUTE, $roundId->toString());

        return new JsonResponse($this->getAdminCompetitions->round($roundId->toString())->toArray(), Response::HTTP_CREATED);
    }
}
