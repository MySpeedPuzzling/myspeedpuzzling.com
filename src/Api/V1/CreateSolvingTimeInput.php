<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\Response as OpenApiResponse;
use SpeedPuzzling\Web\Services\PuzzlersGrouping;
use SpeedPuzzling\Web\Value\TeamComposition;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[ApiResource(
    shortName: 'CreateSolvingTime',
    operations: [
        new Post(
            uriTemplate: '/v1/me/solving-times',
            openapi: new OpenApiOperation(
                tags: ['My Results & Solving Times'],
                summary: 'Add a solving time for the token owner',
                description: 'time is HH:MM:SS or MM:SS; the response carries it parsed as time_seconds. '
                    . 'group_players (player codes prefixed with #, or plain names for guests) makes the time a duo/team one. '
                    . 'The response also carries prediction - the time prediction that applied *before* this solve, '
                    . 'what the website shows on the added-time recap: the new time is excluded, so personal_solve_count is the count before it. '
                    . 'Puzzle Insights are members-only and self-only, exactly as on the website: prediction is null for a group time, '
                    . 'a non-member, an owner who opted out of time predictions, and for an OAuth2 token without results:read '
                    . '(the write scope alone does not read insights; a personal access token always can). '
                    . 'When present, every field inside is null and is_personalized false if there is nothing to predict from. '
                    . 'finished_at (optional) is the calendar day of the solve, not a moment: send the day as the user sees it - a date '
                    . '(2026-02-02) or a date-time whose own offset gives that day (2026-02-02T23:59:59-06:00 is 2 February). The time of day is not kept; '
                    . 'the response and every result list return the day at midnight UTC (2026-02-02T00:00:00+00:00) - read its date part as is, never convert it '
                    . 'to a time zone. Anything else that is no date is a 422. '
                    . 'Without finished_at the result gets today\'s day in the owner\'s time zone (timezone of GET /me, else UTC), and the answer names it; '
                    . 'a result with round_id, competition_id or series_id stays without a day. '
                    . 'Send an Idempotency-Key header to retry safely: a request repeating a key already used by the token owner '
                    . 'creates nothing and answers with the result the first request saved (same status, same body) - as long as it is the same '
                    . 'result (puzzle_id, time and finish day); a key reused for a different result is refused with 422 '
                    . 'application/problem+json, type "/errors/idempotency_key_reused", and nothing is saved. '
                    . 'Without the key, an identical request sent again within 10 seconds is answered the same way. '
                    . 'pieces_placed (optional, since 2026-11): the competition round\'s time ran out with this many pieces placed - an unfinished result. '
                    . 'It needs a round with a time limit for the puzzle and solo/duo/team (round_id, competition_id or a series_id whose edition is found by the puzzle); '
                    . '1 to the puzzle\'s pieces - 1. With pieces_placed, time is optional and is the total time when they finished afterwards (over the limit); '
                    . 'the response\'s time_seconds is null. Never ranked. A refused one is a 422 violation on pieces_placed or time. '
                    . 'Linking the time to an event (all optional): round_id - that competition round, and its competition; '
                    . 'competition_id - a one-time event or an edition of a series (GET /api/v1/competitions, the competition detail); '
                    . 'series_id - a series (GET /api/v1/series): MySpeedPuzzling finds the edition by the puzzle (an edition with a round '
                    . 'of the time\'s category holding it) or else by the finish day; when it cannot tell, the time is a result of the series '
                    . 'without an edition - a valid answer, matched later when the edition appears. Precedence round_id > competition_id > series_id: '
                    . 'the most specific one links the time explicitly, and when several are sent they must agree (competition_id = the round\'s competition, '
                    . 'series_id = the series of that competition) - else 422. An unknown, malformed or not publicly visible id is a 404 and nothing is saved. '
                    . 'The response carries the link as saved: round_id, competition_id (the event or the edition found) and series_id '
                    . '(the series picked, else the series of the linked edition). '
                    . 'Hiding the result until a moment (optional, since 2026-12, docs/features/hidden-results.md): hidden_until - an ISO 8601 date-time WITH its offset '
                    . '(2026-12-14T10:00:00+01:00 or ...Z; without an offset it is a 422, the API never guesses a zone), at least 1 minute and at most 90 days ahead; '
                    . 'or hidden_until_round_id - an upcoming competition round with a start (an event you can see or organise, within 90 days): shown when the round starts, '
                    . 'following the round when the organiser moves it. Both at once is a 422. Without them the result is saved and shown at once, exactly as before. '
                    . 'With one, the result is not a result yet: only you see it (GET /api/v1/me/hidden-results) - it is not in /me/results, not in the lookup, and '
                    . 'deleting it writes no tombstone. At the moment it is saved like any new result, with time_id as its id. Every check of a shown result runs first '
                    . '(first attempt, unfinished rules, ids, a time too fast) with the same answers, so nothing is refused days later; at most 20 results wait at a time, '
                    . 'one first attempt per puzzle. A puzzle a competition still keeps secret can be saved hidden only by whoever may see it (its organisers; anybody else gets a 404) '
                    . 'and is shown no earlier than its reveal, whatever hidden_until says (GET /api/v1/me/hidden-results: waits_for_reveal, reveals_at). The 201 carries hidden_until (the moment, UTC) and hidden_until_round_id (the round, else null) - both left out of every other answer; '
                    . 'prediction is null and the event link is as sent (a series edition is found when it is shown). Idempotency-Key works the same; a key used for a hidden '
                    . 'result and sent again without hidden_until (or the other way round) is a different result: 422 idempotency_key_reused. '
                    . 'While hidden results are switched off, either field is a 422 and nothing is saved.',
                parameters: [
                    new Parameter(
                        name: 'Idempotency-Key',
                        in: 'header',
                        description: 'Optional. Any string unique per new result (e.g. a UUID the app generates once per result and reuses on every retry). '
                            . 'Keys are scoped to the token owner and never expire.',
                        required: false,
                        schema: ['type' => 'string'],
                    ),
                ],
                responses: [
                    '422' => new OpenApiResponse(description: 'Invalid input (application/problem+json with "violations"), a first attempt already recorded '
                        . '(firstAttempt=true), or an Idempotency-Key already used for a different result (type "/errors/idempotency_key_reused"). '
                        . 'A refused hidden_until / hidden_until_round_id (no offset, too soon, too late, not a pickable round, both sent, 20 waiting, switched off) is a violation on that field. '
                        . 'Event ids that disagree are a violation on competition_id or series_id.'),
                    '404' => new OpenApiResponse(description: 'round_id, competition_id or series_id is unknown, malformed or not publicly visible - nothing is saved.'),
                ],
            ),
            security: "is_granted('ROLE_PAT') or is_granted('ROLE_OAUTH2_SOLVING-TIMES:WRITE')",
            output: SolvingTimeResponse::class,
            processor: CreateSolvingTimeProcessor::class,
        ),
    ],
)]
final class CreateSolvingTimeInput
{
    #[Assert\NotBlank]
    public string $puzzleId = '';

    // Required - except with piecesPlaced, where it is the optional total time (validateTime())
    #[Assert\Regex(pattern: '/^\d{1,2}:\d{2}(:\d{2})?$/', message: 'Time must be in format HH:MM:SS or MM:SS')]
    public string $time = '';

    // An unfinished competition result: the pieces placed when the round's time ran out
    #[Assert\Positive]
    public null|int $piecesPlaced = null;

    // With piecesPlaced: the round's time limit in minutes - used only while the round has none (or the event has no round
    // for the puzzle and solo/duo/team), it then becomes the round's (unfinished-results-plan.md "Typed time limit")
    #[Assert\Range(min: 1, max: 600)]
    public null|int $timeLimitMinutes = null;

    public null|string $comment = null;

    public null|string $finishedAt = null;

    public bool $firstAttempt = false;

    public bool $unboxed = false;

    public null|string $roundId = null;

    // A one-time event or an edition of a series, linked explicitly (docs/features/events-page/high-frequency-series.md)
    public null|string $competitionId = null;

    // A series: MySpeedPuzzling finds the edition (else the time is a result of the series without an edition)
    public null|string $seriesId = null;

    /** @var array<string> */
    public array $groupPlayers = [];

    // Don't show this result yet (docs/features/hidden-results.md §4): shown at this instant - ISO 8601 with an offset
    public null|string $hiddenUntil = null;

    // ...or when this competition round starts
    public null|string $hiddenUntilRoundId = null;

    #[Assert\Callback]
    public function validateHiddenUntil(ExecutionContextInterface $context): void
    {
        if ($this->hiddenUntil !== null && $this->hiddenUntilRoundId !== null) {
            $context->buildViolation('Send hidden_until or hidden_until_round_id, not both.')
                ->atPath('hidden_until_round_id')
                ->addViolation();
        }
    }

    #[Assert\Callback]
    public function validateTime(ExecutionContextInterface $context): void
    {
        if ($this->piecesPlaced === null && trim($this->time) === '') {
            $context->buildViolation('This value should not be blank.')
                ->atPath('time')
                ->setCode(Assert\NotBlank::IS_BLANK_ERROR)
                ->addViolation();
        }
    }

    #[Assert\Callback]
    public function validateGroupPlayers(ExecutionContextInterface $context): void
    {
        if (PuzzlersGrouping::hasTooLongName($this->groupPlayers)) {
            $context->buildViolation(sprintf('A name in group_players can have at most %d characters.', TeamComposition::LONGEST_GUEST_NAME))
                ->atPath('group_players')
                ->addViolation();
        }
    }
}
