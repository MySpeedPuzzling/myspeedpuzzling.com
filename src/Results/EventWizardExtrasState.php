<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CompetitorPageSettings;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * What the event has now of the features the wizard's Extras step switches (EventWizardExtras) - the switches start
 * from it, Review lists what is on.
 */
readonly final class EventWizardExtrasState
{
    /**
     * @param list<CompetitionRefereeListItem> $referees
     * @param array<string, list<string>> $tableRoundIds category value => its rounds using table numbers, in schedule
     *     order (Solo, Pairs, Teams) - what "Name the tables" writes (spws-wizard.md package D)
     * @param list<CompetitionRoundForManagement> $namedTableRounds the first round per category whose tables have names
     * @param list<string> $onlineTimingRoundIds the rounds that can use online timing (OnlineTimingAvailability: an online
     *     event, not a pick round), in schedule order - what "Online timing" turns on (join-link.md §3.6)
     */
    public function __construct(
        public string $competitionId,
        public bool $isOnline,
        public bool $registrationManaged,
        public null|int $capacity,
        public null|DateTimeImmutable $registrationOpensAt,
        public null|DateTimeImmutable $registrationClosesAt,
        // The zone the window is typed in: the saved one, else the zone of the event's rounds, else of its country
        public string $registrationTimezone,
        public null|string $entryFeeText,
        public null|string $paymentInstructions,
        public null|string $registrationLink,
        public null|string $resultsLink,
        public array $referees,
        public CompetitorPageSettings $competitorPageSettings,
        public int $screensCount,
        public int $overlaysCount,
        public int $standingsCount,
        public int $roundsCount,
        // Whom COMPETITION_TOOLKIT_MANAGE grants - the toolkit rows exist only for them
        public bool $toolkit,
        public array $tableRoundIds = [],
        public array $namedTableRounds = [],
        public array $onlineTimingRoundIds = [],
        // The event's rounds using online timing (online_round) - once there is one, the Online timing page manages it
        public int $onlineRoundsCount = 0,
        public null|string $firstOnlineRoundId = null,
        public null|OnlineCameraMode $onlineCameraMode = null,
        public bool $onlineJoinLinkOn = false,
        // Its organisation has an online venue (OnlineRoundSetUp::hasVenue()) - the camera with automatic results is proposed
        public bool $hasVenue = false,
        // This server has live video (LiveVideoSettings) - asked about only with a venue
        public bool $liveVideoAvailable = false,
        // Live video is on for the first of its online rounds
        public bool $onlineVideoOn = false,
        // In person, with a round for pairs or teams: one person can register the whole one (registration.md) - set on the registration page
        public bool $mayRegisterWholeTeams = false,
    ) {
    }

    /**
     * "Online timing" (join-link.md §3.6, D2) - an online event with a round that can use it and none using it yet.
     * Not a toolkit row: managing online timing is COMPETITION_EDIT (D1).
     */
    public function onlineTimingOffered(): bool
    {
        return $this->isOnline && $this->onlineTimingRoundIds !== [] && $this->onlineRoundsCount === 0;
    }

    /**
     * Already on: a line with "Manage" (never turned off from here)
     */
    public function onlineTimingShown(): bool
    {
        return $this->isOnline && $this->onlineRoundsCount > 0 && $this->firstOnlineRoundId !== null;
    }

    /**
     * "Name the tables like your hall plan" (spws-wizard.md package D) - in person, a round using table numbers, and
     * no round named yet (then the seating page manages them)
     */
    public function tableNamesOffered(): bool
    {
        return $this->toolkit && $this->isOnline === false && $this->tableRoundIds !== [] && $this->namedTableRounds === [];
    }

    public function tableNamesShown(): bool
    {
        return $this->toolkit && $this->isOnline === false && $this->namedTableRounds !== [];
    }

    /**
     * @return list<RoundCategory> the categories with rounds using table numbers, Solo / Pairs / Teams
     */
    public function tableCategories(): array
    {
        return array_values(array_filter(
            RoundCategory::cases(),
            fn (RoundCategory $category): bool => isset($this->tableRoundIds[$category->value]),
        ));
    }

    /**
     * Name tags with QR codes and competitor pages are for events in person (the toolkit hub's rule)
     */
    public function competitorPagesOffered(): bool
    {
        return $this->toolkit && $this->isOnline === false;
    }

    /**
     * A timer screen for the hall - in person only; once the event has one it is managed on the displays page
     */
    public function timerScreenOffered(): bool
    {
        return $this->toolkit && $this->isOnline === false && $this->screensCount === 0;
    }

    public function overlayOffered(): bool
    {
        return $this->toolkit && $this->overlaysCount === 0;
    }

    /**
     * Overall standings sum several rounds - never asked of one round; once the event has standings (Structure made
     * them, or the standings page) they are managed there
     */
    public function standingsOffered(): bool
    {
        return $this->toolkit && $this->roundsCount >= 2 && $this->standingsCount === 0;
    }

    public function standingsShown(): bool
    {
        return $this->toolkit && $this->roundsCount >= 2;
    }
}
