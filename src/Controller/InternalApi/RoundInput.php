<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\FormData\CompetitionRoundFormData;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use SpeedPuzzling\Web\Value\RoundTimezone;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;

/**
 * The round fields of a create / update body, applied onto the web form's data object and validated by its rules
 * (CompetitionRoundFormData). A field left out keeps the value already in `$data`.
 *
 * A round keeps its time zone (`timezone`, IANA, e.g. "America/Chicago") - its times are shown and typed in it, like
 * on the organiser's form. `$data->timezone` comes in set: the round's own zone on an update, the zone of the event's
 * other rounds (else its country's) on a create. `startsAt` is the moment the round starts: an ISO 8601 date-time
 * with an offset is that moment, one without an offset is a wall-clock time in the round's zone (the one sent along,
 * else the round's) - refused when a daylight-saving change skips or repeats it. Stored in UTC.
 *
 * `revealDelayMinutes` - when the round's secret puzzles with an automatic reveal come out, whole minutes after its
 * start (0..RoundPuzzleReveal::MAX_DELAY_MINUTES).
 *
 * `stopwatchRevealDelayMinutes` - when the round's secret puzzles with a stopwatch reveal come out, whole minutes after
 * the stopwatch start with "Reveal the puzzles" ticked (0..RoundPuzzleReveal::MAX_DELAY_MINUTES, 0 = at the start, the
 * default). Read by the next start only - a reveal moment already written never moves.
 *
 * `teamSize` - how many people a team of a team round is expected to have (2..20, null = not set) - a hint for the
 * participants sheet, never a limit; ignored for solo and pair rounds.
 */
final class RoundInput
{
    public const array FIELDS = [
        'name',
        'category',
        'startsAt',
        'timezone',
        'minutesLimit',
        'badgeBackgroundColor',
        'badgeTextColor',
        'resultsLink',
        'revealDelayMinutes',
        'stopwatchRevealDelayMinutes',
        'teamSize',
    ];

    /**
     * @param bool $noTimeLimitAllowed `minutesLimit: null` = a round without a time limit - create only: an edit takes a
     *                                  limit (EditCompetitionRound::$minutesLimit is an int), so a PATCH refuses null
     *
     * @return null|DateTimeImmutable the start (UTC) when the body sends `startsAt`, null when it keeps the stored one
     */
    public static function applyTo(InternalApiInput $input, CompetitionRoundFormData $data, bool $noTimeLimitAllowed = false): null|DateTimeImmutable
    {
        assert($data->timezone !== null);

        if ($input->has('name')) {
            $data->name = $input->string('name');
        }

        if ($input->has('category')) {
            $category = $input->string('category');
            $roundCategory = $category !== null ? RoundCategory::tryFrom($category) : null;

            if ($roundCategory === null) {
                $input->addError('category', sprintf('must be one of: %s.', implode(', ', array_column(RoundCategory::cases(), 'value'))));
            }

            $data->category = $roundCategory ?? $data->category;
        }

        // A zone alone would leave open whether the round keeps its moment or its wall-clock time
        if ($input->has('timezone') && $input->has('startsAt') === false) {
            $input->addError('timezone', 'is changed together with "startsAt" only - send both.');
        }

        if ($input->has('timezone')) {
            $timezone = $input->string('timezone', required: true);
            $known = TimezoneIdentifier::known($timezone);

            if ($known !== null) {
                $data->timezone = $known;
            } elseif ($timezone !== null) {
                $input->addError('timezone', 'must be an IANA time zone, e.g. "Europe/Prague".');
            }
        }

        $startsAt = null;

        if ($input->has('startsAt')) {
            $startsAt = $input->dateTime('startsAt', new DateTimeZone($data->timezone), required: true);

            if ($startsAt !== null) {
                // The form data carries the round's local wall clock (CompetitionRoundFormData::fromCompetitionRound())
                $data->startsAt = new DateTimeImmutable(RoundTimezone::toLocal($startsAt, $data->timezone)->format('Y-m-d H:i:s'));
            }
        }

        if ($input->has('minutesLimit') && $noTimeLimitAllowed && $input->int('minutesLimit') === null && $input->hasError('minutesLimit') === false) {
            // An explicit null on create: a round without a time limit (a past event backfilled, like the wizard's)
            $data->minutesLimit = null;
            $data->minutesLimitUnknown = true;
        } elseif ($input->has('minutesLimit')) {
            $data->minutesLimit = $input->int('minutesLimit', required: true, minimum: 1);
        }

        if ($input->has('badgeBackgroundColor')) {
            $data->badgeBackgroundColor = $input->string('badgeBackgroundColor');
        }

        if ($input->has('badgeTextColor')) {
            $data->badgeTextColor = $input->string('badgeTextColor');
        }

        if ($input->has('resultsLink')) {
            $data->resultsLink = $input->string('resultsLink');
        }

        // Team rounds only (ignored for solo and pair rounds); null takes the expected size away
        if ($input->has('teamSize')) {
            $data->teamSize = $input->int('teamSize', minimum: CompetitionRound::TEAM_SIZE_MIN, maximum: CompetitionRound::TEAM_SIZE_MAX);
        }

        if ($input->has('revealDelayMinutes')) {
            $data->revealDelayMinutes = $input->int('revealDelayMinutes', required: true, minimum: 0, maximum: RoundPuzzleReveal::MAX_DELAY_MINUTES);
        }

        if ($input->has('stopwatchRevealDelayMinutes')) {
            $data->stopwatchRevealDelayMinutes = $input->int('stopwatchRevealDelayMinutes', required: true, minimum: 0, maximum: RoundPuzzleReveal::MAX_DELAY_MINUTES);
        }

        return $startsAt;
    }
}
