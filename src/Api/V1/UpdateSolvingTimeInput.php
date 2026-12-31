<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use SpeedPuzzling\Web\Services\PuzzlersGrouping;
use SpeedPuzzling\Web\Value\TeamComposition;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[ApiResource(
    shortName: 'UpdateSolvingTime',
    operations: [
        new Put(
            uriTemplate: '/v1/me/solving-times/{timeId}',
            openapi: new OpenApiOperation(
                tags: ['My Results & Solving Times'],
                description: 'Edits a solving time the token owner may change (theirs, or a pair/team result they are in). '
                    . 'A field left out stays as it is (since 2026-12-28; before, leaving out time, comment, finished_at, first_attempt, unboxed or '
                    . 'group_players removed what was stored). Only what is sent changes: time: null, comment: null and finished_at: null remove it, '
                    . 'first_attempt: false and unboxed: false take the mark off, group_players: [] makes it a solo result. '
                    . 'A result whose time is removed is no first try any more, unless first_attempt says so. '
                    . 'finished_at (optional) is the calendar day of the solve, not a moment: send the day as the user sees it - a date '
                    . '(2026-02-02) or a date-time whose own offset gives that day (2026-02-02T23:59:59-06:00 is 2 February). The time of day is not kept; '
                    . 'the response and every result list return the day at midnight UTC (2026-02-02T00:00:00+00:00) - read its date part as is, never convert it '
                    . 'to a time zone. Anything else that is no date is a 422. '
                    . 'The event link: without competition_id and series_id (or with both null) the time keeps the link it has, exactly - '
                    . 'a link to a one-time event or an edition stays, a series stays a series and MySpeedPuzzling finds its edition again for the edited time. '
                    . 'competition_id (a one-time event or an edition, linked explicitly) or series_id (a series - MySpeedPuzzling finds the edition, '
                    . 'else the time is a result of the series without one) changes it; sent together, series_id must be the series of that competition. '
                    . 'The time\'s current competition or series is accepted even when it is no longer publicly visible. '
                    . 'An event link cannot be removed through the API. The round always follows the competition. '
                    . 'The response carries the link as saved: round_id, competition_id and series_id (the series picked, else the series of the linked edition). '
                    . 'pieces_placed (optional, since 2026-11) saves it as an unfinished competition result - the round\'s time ran out with this many pieces placed '
                    . '(same rules as on POST: a round with a time limit, time = the optional total over the limit; left out, a stored total stays, the time of a finished result is not taken as one). An unfinished result sent without pieces_placed '
                    . 'and without time stays unfinished with its pieces (a client that does not know the field never changes it); with a time it becomes a finished result. '
                    . 'An unknown, malformed or not publicly visible competition_id / series_id is a 404, a series_id that disagrees with competition_id a 422 '
                    . '(application/problem+json, a violation on series_id) - nothing is saved.',
            ),
            security: "is_granted('ROLE_PAT') or is_granted('ROLE_OAUTH2_SOLVING-TIMES:WRITE')",
            output: SolvingTimeResponse::class,
            // No state provider exists for this DTO resource - without read: false,
            // ReadProvider resolves null state and 404s before the processor runs.
            read: false,
            processor: UpdateSolvingTimeProcessor::class,
        ),
    ],
)]
final class UpdateSolvingTimeInput
{
    use TellsWhatWasSent;

    // These six have no default on purpose (TellsWhatWasSent)
    #[Assert\Regex(pattern: '/^\d{1,2}:\d{2}(:\d{2})?$/', message: 'Time must be in format HH:MM:SS or MM:SS')]
    public null|string $time; // @phpstan-ignore property.uninitialized (left out = wasSent() is false)

    public null|string $comment; // @phpstan-ignore property.uninitialized (left out = wasSent() is false)

    public null|string $finishedAt; // @phpstan-ignore property.uninitialized (left out = wasSent() is false)

    public bool $firstAttempt; // @phpstan-ignore property.uninitialized (left out = wasSent() is false)

    public bool $unboxed; // @phpstan-ignore property.uninitialized (left out = wasSent() is false)

    /** @var array<string> */
    public array $groupPlayers; // @phpstan-ignore property.uninitialized (left out = wasSent() is false)

    // Both null keeps the time's event link exactly; either one changes it, like on create
    // (docs/features/events-page/high-frequency-series.md "API v1")
    public null|string $competitionId = null;

    public null|string $seriesId = null;

    // An unfinished competition result: the pieces placed when the round's time ran out - time is then the optional total
    #[Assert\Positive]
    public null|int $piecesPlaced = null;

    // With an unfinished result: the round's time limit in minutes - used only while the round has none (or there is no
    // round); null keeps the result's stored limit (unfinished-results-plan.md "Typed time limit")
    #[Assert\Range(min: 1, max: 600)]
    public null|int $timeLimitMinutes = null;

    #[Assert\Callback]
    public function validateGroupPlayers(ExecutionContextInterface $context): void
    {
        if ($this->wasSent('groupPlayers') && PuzzlersGrouping::hasTooLongName($this->groupPlayers)) {
            $context->buildViolation(sprintf('A name in group_players can have at most %d characters.', TeamComposition::LONGEST_GUEST_NAME))
                ->atPath('group_players')
                ->addViolation();
        }
    }
}
