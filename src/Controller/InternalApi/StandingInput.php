<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use BackedEnum;
use SpeedPuzzling\Web\Exceptions\InternalApiInvalidInput;
use SpeedPuzzling\Web\Exceptions\InvalidCompetitionStanding;
use SpeedPuzzling\Web\FormData\CompetitionStandingFormData;
use SpeedPuzzling\Web\Results\CompetitionStandingOverview;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\StandingDropTiming;
use SpeedPuzzling\Web\Value\StandingMissing;
use SpeedPuzzling\Web\Value\StandingMode;
use SpeedPuzzling\Web\Value\StandingOrder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The body of a standing's create / update (docs/features/internal-api.md "Standings"), applied onto the standings form's
 * data object - so the API validates by the same rules as the form (CompetitionStandingFormData) and the handlers refuse
 * the same things (InvalidCompetitionStanding → 422 with `code`). A field left out keeps the value already in the data
 * (create: the form's defaults).
 *
 * Fields: `name`, `category` (solo|duo|team), `mode` (sum|stages), `roundIds` (in the standing's order), `divisionId`
 * (null = everybody), `numberedAcrossStages`, `rules` {`penaltySecondsPerPiece`, `order`, `missing`,
 * `penaliseFinishedMissing`, `countBest` (null = every round), `dropTiming` (at_end|every_week)}.
 */
final class StandingInput
{
    public const array FIELDS = ['name', 'category', 'mode', 'roundIds', 'divisionId', 'numberedAcrossStages', 'rules'];

    private const array RULE_FIELDS = ['penaltySecondsPerPiece', 'order', 'missing', 'penaliseFinishedMissing', 'countBest', 'dropTiming'];

    /**
     * @throws InternalApiInvalidInput a 400 with every field error
     */
    public static function read(Request $request, CompetitionStandingFormData $data, ValidatorInterface $validator): CompetitionStandingFormData
    {
        $body = InternalApiJsonBody::parse($request);
        $input = new InternalApiInput($body, self::FIELDS);

        if ($input->has('name')) {
            $data->name = $input->string('name');
        }

        if ($input->has('category')) {
            $data->category = $input->parsed('category', static fn (): RoundCategory => self::enum(RoundCategory::class, $body['category'], 'category'));
        }

        if ($input->has('mode')) {
            $data->mode = $input->parsed('mode', static fn (): StandingMode => self::enum(StandingMode::class, $body['mode'], 'mode'));
        }

        if ($input->has('roundIds')) {
            $data->roundIds = $input->idList('roundIds') ?? [];
        }

        if ($input->has('divisionId')) {
            $data->divisionId = $input->id('divisionId');
        }

        if ($input->has('numberedAcrossStages')) {
            $data->numberedAcrossStages = $input->bool('numberedAcrossStages') ?? false;
        }

        $rules = $body['rules'] ?? null;

        if ($rules !== null) {
            if (!is_array($rules) || ($rules !== [] && array_is_list($rules))) {
                $input->addError('rules', 'must be an object {' . implode(', ', self::RULE_FIELDS) . '}.');
            } else {
                /** @var array<string, mixed> $rules */
                $ruleInput = new InternalApiInput($rules, self::RULE_FIELDS);

                if ($ruleInput->has('penaltySecondsPerPiece')) {
                    $data->penaltySecondsPerPiece = $ruleInput->int('penaltySecondsPerPiece', required: true);
                }

                if ($ruleInput->has('order')) {
                    $data->orderRule = $ruleInput->parsed('order', static fn (): StandingOrder => self::enum(StandingOrder::class, $rules['order'], 'order'));
                }

                if ($ruleInput->has('missing')) {
                    $data->missingRule = $ruleInput->parsed('missing', static fn (): StandingMissing => self::enum(StandingMissing::class, $rules['missing'], 'missing'));
                }

                if ($ruleInput->has('penaliseFinishedMissing')) {
                    $data->penaliseFinishedMissing = $ruleInput->bool('penaliseFinishedMissing') ?? false;
                }

                if ($ruleInput->has('countBest')) {
                    $data->countBest = $ruleInput->int('countBest');
                }

                if ($ruleInput->has('dropTiming')) {
                    $data->dropTiming = $rules['dropTiming'] === null ? StandingDropTiming::AtEnd : $ruleInput->parsed('dropTiming', static fn (): StandingDropTiming => self::enum(StandingDropTiming::class, $rules['dropTiming'], 'dropTiming'));
                }

                try {
                    $ruleInput->throwIfInvalid();
                } catch (InternalApiInvalidInput $invalid) {
                    foreach ($invalid->errors as $field => $error) {
                        $input->addError('rules.' . $field, $error);
                    }
                }
            }
        }

        foreach ($validator->validate($data) as $violation) {
            $field = match ($violation->getPropertyPath()) {
                'penaltySecondsPerPiece', 'countBest' => 'rules.' . $violation->getPropertyPath(),
                'orderRule' => 'rules.order',
                'dropTiming' => 'rules.dropTiming',
                'missingRule' => 'rules.missing',
                '' => 'body',
                default => $violation->getPropertyPath(),
            };

            if ($input->hasError($field) === false) {
                $input->addError($field, (string) $violation->getMessage());
            }
        }

        $input->throwIfInvalid();

        return $data;
    }

    /**
     * A standing as the internal API answers it - the organiser list's fields plus its event, rounds and place.
     *
     * @return array<string, mixed>
     */
    public static function toArray(CompetitionStandingOverview $standing): array
    {
        return [
            ...$standing->toArray(),
            'competitionId' => $standing->competitionId,
            'roundIds' => $standing->roundIds,
            'position' => $standing->position,
        ];
    }

    /**
     * A handler's refusal: 422, `code` = InvalidCompetitionStanding's reason - nothing changed.
     */
    public static function refused(InvalidCompetitionStanding $refused): JsonResponse
    {
        return new JsonResponse(['error' => $refused->getMessage(), 'code' => $refused->reason], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * @template T of BackedEnum
     * @param class-string<T> $class
     * @return T
     */
    private static function enum(string $class, mixed $value, string $field): BackedEnum
    {
        $case = is_string($value) ? $class::tryFrom($value) : null;

        return $case ?? throw new BadRequestHttpException(sprintf(
            '"%s" must be one of: %s.',
            $field,
            implode(', ', array_map(static fn (BackedEnum $case): string => (string) $case->value, $class::cases())),
        ));
    }
}
