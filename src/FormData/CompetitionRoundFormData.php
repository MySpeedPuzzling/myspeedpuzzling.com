<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\InvalidLocalTime;
use SpeedPuzzling\Web\Value\RoundBadgeColor;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use SpeedPuzzling\Web\Value\RoundTimezone;
use Symfony\Component\Validator\Constraints as Assert;

final class CompetitionRoundFormData
{
    public const string FORMAT_CHOICE_TOTAL = 'total';
    public const string FORMAT_CHOICE_ALL = 'all';
    public const string FORMAT_CHOICE_PICK = 'pick';

    public function __construct(
        #[Assert\NotBlank(message: 'organizer_form.name_required')]
        #[Assert\Length(max: 250, maxMessage: 'organizer_form.too_long')]
        public null|string $name = null,
        #[Assert\When(expression: 'this.minutesLimitUnknown === false', constraints: [new Assert\NotNull(message: 'organizer_form.minutes_required')])]
        #[Assert\Positive(message: 'organizer_form.positive')]
        public null|int $minutesLimit = null,
        // Multi-day event: the local date and time in $timezone, carried as a wall clock (see fromCompetitionRound)
        public null|DateTimeImmutable $startsAt = null,
        // Single-day event: the local "H:i" in $timezone on the event's day
        public null|string $startsAtTime = null,
        public null|string $timezone = null,
        // Null = picked automatically (RoundBadgeColor) - anything else must be a colour, not silently "automatic"
        #[Assert\Length(max: 250, maxMessage: 'organizer_form.too_long')]
        #[Assert\Regex(pattern: '/^\s*#?([0-9a-f]{3}|[0-9a-f]{6})\s*$/i', message: 'competition_round_badge_color_invalid')]
        public null|string $badgeBackgroundColor = null,
        // Not on the web form (the text colour is picked for contrast) - only the internal API sets it
        #[Assert\Length(max: 250, maxMessage: 'organizer_form.too_long')]
        public null|string $badgeTextColor = null,
        public RoundCategory $category = RoundCategory::Solo,
        #[Assert\Url(message: 'organizer_form.link_invalid')]
        #[Assert\Length(max: 2000, maxMessage: 'organizer_form.too_long')]
        public null|string $resultsLink = null,
        // Minutes after the start when the round's secret puzzles with an automatic reveal come out (RoundPuzzleReveal)
        #[Assert\NotNull(message: 'organizer_form.reveal_minutes_required')]
        #[Assert\Range(notInRangeMessage: 'competition_round_reveal_delay_range', min: 0, max: RoundPuzzleReveal::MAX_DELAY_MINUTES)]
        public null|int $revealDelayMinutes = RoundPuzzleReveal::DEFAULT_DELAY_MINUTES,
        // Minutes after the stopwatch start with "Reveal the puzzles" ticked when the round's secret puzzles with a
        // stopwatch reveal come out (RoundPuzzleReveal::stopwatchRevealAt()) - 0 = at the start
        #[Assert\NotNull(message: 'organizer_form.reveal_minutes_required')]
        #[Assert\Range(notInRangeMessage: 'competition_round_reveal_delay_range', min: 0, max: RoundPuzzleReveal::MAX_DELAY_MINUTES)]
        public null|int $stopwatchRevealDelayMinutes = RoundPuzzleReveal::DEFAULT_STOPWATCH_DELAY_MINUTES,
        // How many people a team of a team round is expected to have (CompetitionRound::$teamSize) - a hint for the
        // participants sheet, never a limit. Null = not set. Checked for team rounds only: the handlers ignore it for
        // solo and pair rounds (a round changed to one loses it), and a number left in the field hidden for another
        // category must not keep the form from saving
        #[Assert\When(
            expression: 'this.category.value === "team"',
            constraints: [new Assert\Range(notInRangeMessage: 'organizer_form.team_size_range', min: CompetitionRound::TEAM_SIZE_MIN, max: CompetitionRound::TEAM_SIZE_MAX)],
        )]
        public null|int $teamSize = null,
        // How the round's puzzles are solved (competition toolkit A2) - on the form only for whom COMPETITION_TOOLKIT_MANAGE
        // grants, or when the round uses `pick` already (CompetitionRoundFormType `puzzle_format`). K ≤ the round's
        // puzzles is the handler's check (RoundPuzzleFormatRefused)
        public RoundPuzzleFormat $puzzleFormat = RoundPuzzleFormat::Total,
        #[Assert\When(
            expression: 'this.puzzleFormat.value === "pick"',
            constraints: [new Assert\NotNull(message: 'organizer_form.puzzles_to_solve_required'), new Assert\Positive(message: 'organizer_form.positive')],
        )]
        public null|int $puzzlesToSolve = null,
        // What the form offers (reliability hardening T1): "total", "all" (= `pick` with K = the round's puzzles, read
        // back as "all" whenever K = N) or "pick" - CompetitionRoundFormType turns it into the two fields above on submit
        public string $puzzleFormatChoice = self::FORMAT_CHOICE_TOTAL,
        // A saved round of which only the day is known (CompetitionRound::$startTimeKnown = false): the "H:i" that holds its
        // place (noon). Null = the start is known
        public null|string $unknownStartTime = null,
        // A saved round without a time limit (a past or imported event, or a copy of one): empty stays allowed and keeps it so.
        // False = a limit is required
        public bool $minutesLimitUnknown = false,
        // A league night whose day is not known yet (CompetitionRound::$dayKnown = false): ticked, startsAt holds its
        // week's first day (RoundDay)
        public bool $dayUnknown = false,
    ) {
    }

    public static function forNewRound(string $timezone): self
    {
        $data = new self();
        $data->timezone = $timezone;

        return $data;
    }

    public static function fromCompetitionRound(CompetitionRound $round): self
    {
        $timezone = $round->displayTimezone();
        $localStart = RoundTimezone::toLocal($round->startsAt, $timezone);

        $data = new self();
        $data->name = $round->name;
        $data->minutesLimit = $round->minutesLimit;
        $data->minutesLimitUnknown = $round->minutesLimit === null;
        $data->timezone = $timezone;
        // DateTimeType shows a value in the server's zone - hand it the local wall clock in that zone, untouched
        $data->startsAt = new DateTimeImmutable($localStart->format('Y-m-d H:i:s'));
        $data->unknownStartTime = $round->startTimeKnown ? null : $localStart->format('H:i');
        // A time field alone stays empty while nobody knows the time
        $data->startsAtTime = $round->startTimeKnown ? $localStart->format('H:i') : null;
        $data->dayUnknown = $round->dayKnown === false;
        // The old form default and garbage mean "automatic" - the form shows them as no colour (RoundBadgeColor::chosen())
        $data->badgeBackgroundColor = RoundBadgeColor::chosen($round->badgeBackgroundColor);
        $data->badgeTextColor = $round->badgeTextColor;
        $data->category = $round->category;
        $data->resultsLink = $round->resultsLink;
        $data->revealDelayMinutes = $round->revealDelayMinutes;
        $data->stopwatchRevealDelayMinutes = $round->stopwatchRevealDelayMinutes;
        // The stored size only - a guess is the field's placeholder (CompetitionRoundFormType `team_size_guess`), so an
        // untouched form stores nothing
        $data->teamSize = $round->teamSize;
        $data->puzzleFormat = $round->puzzleFormat;
        $data->puzzlesToSolve = $round->puzzlesToSolveCount();
        $data->puzzleFormatChoice = match (true) {
            $round->puzzleFormat === RoundPuzzleFormat::Total => self::FORMAT_CHOICE_TOTAL,
            $data->puzzlesToSolve !== null && $data->puzzlesToSolve >= $round->roundPuzzles->count() => self::FORMAT_CHOICE_ALL,
            default => self::FORMAT_CHOICE_PICK,
        };

        return $data;
    }

    /**
     * The instant the organiser means: the typed local time in the chosen zone.
     *
     * @param null|DateTimeImmutable $eventDay the day of a single-day event (only the time is typed), null otherwise
     *
     * @throws InvalidLocalTime the typed time does not exist exactly once in the zone (a daylight-saving change)
     */
    public function startsAtInstant(null|DateTimeImmutable $eventDay): DateTimeImmutable
    {
        assert($this->timezone !== null);

        if ($eventDay !== null) {
            $time = $this->startsAtTime ?? $this->unknownStartTime;
            assert($time !== null);
            [$hours, $minutes] = array_map(intval(...), explode(':', $time) + [1 => '0']);

            return RoundTimezone::toInstant(
                sprintf('%s %02d:%02d', $eventDay->format('Y-m-d'), $hours, $minutes),
                $this->timezone,
            );
        }

        assert($this->startsAt !== null);

        return RoundTimezone::toInstant($this->startsAt->format('Y-m-d H:i'), $this->timezone);
    }

    /**
     * Whether the organiser knows the start: a round of which only the day was known stays like that until a time is
     * typed - another day or zone alone does not make one up.
     *
     * @param null|DateTimeImmutable $eventDay as for startsAtInstant()
     */
    public function isStartTimeKnown(null|DateTimeImmutable $eventDay): bool
    {
        if ($this->unknownStartTime === null) {
            return true;
        }

        return $eventDay !== null
            ? $this->startsAtTime !== null
            : $this->startsAt?->format('H:i') !== $this->unknownStartTime;
    }
}
