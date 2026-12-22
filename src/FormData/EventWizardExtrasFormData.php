<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use DateTimeImmutable;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Results\EventWizardExtrasState;
use SpeedPuzzling\Web\Value\DisplayPreset;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\QrTagMode;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundTimezone;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The event creation wizard's "Extras" step (EventWizardExtrasFormType, W-creation-wizard-research.md §3.8): one switch
 * per opt-in feature, and only the switched-on feature's must-ask fields - a field of a row switched off is ignored,
 * also by the validation (Assert\When on the row's switch). Starts from what the event has now (fromState()), so coming
 * back shows the switches as they are.
 */
final class EventWizardExtrasFormData
{
    // Registration on MySpeedPuzzling (ChangeCompetitionRegistrationSettings) - the window is typed as a local wall
    // clock in the event's zone (the registration page's rule), the zone itself is not asked
    public bool $registration = false;

    #[Assert\When(expression: 'this.registration', constraints: [new Assert\Range(min: 1, max: ChangeCompetitionRegistrationSettings::CAPACITY_MAX, notInRangeMessage: 'organizer_form.number_range')])]
    public null|int $capacity = null;

    public null|DateTimeImmutable $opensAt = null;

    public null|DateTimeImmutable $closesAt = null;

    #[Assert\When(expression: 'this.registration', constraints: [new Assert\Length(max: ChangeCompetitionRegistrationSettings::ENTRY_FEE_MAX_LENGTH, maxMessage: 'organizer_form.too_long')])]
    public null|string $entryFeeText = null;

    // Registration / results elsewhere (EditCompetition's links) - the classic form's constraints
    public bool $elsewhere = false;

    #[Assert\When(expression: 'this.elsewhere', constraints: [new Assert\Url(requireTld: true, message: 'organizer_form.link_invalid'), new Assert\Length(max: 250, maxMessage: 'organizer_form.too_long')])]
    public null|string $registrationLink = null;

    #[Assert\When(expression: 'this.elsewhere', constraints: [new Assert\Url(requireTld: true, message: 'organizer_form.link_invalid'), new Assert\Length(max: 250, maxMessage: 'organizer_form.too_long')])]
    public null|string $resultsLink = null;

    // Judges enter results on their phones (AddCompetitionReferee × n) - the players to add; the event's judges are
    // listed beside them
    public bool $judges = false;

    /** @var list<string> */
    public array $judgePlayers = [];

    // Online timing (docs/features/online-competitions/join-link.md §3.6) - an online event with rounds, offered while no
    // round uses it: EnableOnlineRound per round, the camera when chosen, EnableOnlineJoin. The simple timer by default
    // (D3), the join link on once timing is on
    public bool $onlineTiming = false;

    public OnlineCameraMode $onlineCameraMode = OnlineCameraMode::None;

    // Asked only in an organisation with an online venue - for everybody else it follows the camera
    public OnlineConfirmation $onlineConfirmation = OnlineConfirmation::Automatic;

    // Live video and "Participants see each other" - asked with the camera in an organisation with an online venue, while
    // the server has live video
    public bool $onlineVideo = false;

    public bool $onlineSeeEachOther = false;

    public bool $onlineJoin = true;

    // "Ask puzzlers to tap I'm ready" (online-competitions/ready-step.md) - on, as every round had it
    public bool $onlineAsksReady = true;

    // Competition toolkit rows (COMPETITION_TOOLKIT_MANAGE) - ChangeCompetitorPageSettings
    public bool $qrTags = false;

    public null|QrTagMode $qrTagMode = null;

    public bool $competitorPages = false;

    public bool $liveResultsBeforePublishing = false;

    public bool $timeProposals = false;

    // ... AddCompetitionDisplay, offered while the event has no display of the kind
    public bool $timerScreen = false;

    public DisplayPreset $screenPreset = DisplayPreset::ClassicTimer;

    public bool $overlay = false;

    public DisplayPreset $overlayPreset = DisplayPreset::ObsLowerThird;

    // ... CreateCompetitionStanding per category, offered for several rounds without standings
    public bool $standings = false;

    // ... and their rules (spws-wizard.md) - untouched = today's standing (new StandingRules())
    #[Assert\Valid]
    public EventWizardStandingRulesFormData $standingRules;

    // ... "Name the tables like your hall plan" (spws-wizard.md package D): one hall (TableLabelGenerator's fields, the
    // seating page's defaults), places per table per category; SetRoundTableLabels per category. Checked in the
    // controller (the generator's refusals name the field)
    public bool $tableNames = false;

    public null|string $tableLetters = 'A-H';

    public null|string $tableNumbers = '1-22';

    public string $tableOrder = 'letters';

    public null|string $tableSkip = null;

    public string $tableSeatStyle = 'side';

    public int $tableSeatsSolo = 1;

    public int $tableSeatsDuo = 1;

    public int $tableSeatsTeam = 1;

    public function __construct()
    {
        $this->standingRules = new EventWizardStandingRulesFormData();
    }

    public static function fromState(EventWizardExtrasState $state): self
    {
        $data = new self();
        $data->registration = $state->registrationManaged;
        $data->capacity = $state->capacity;
        $data->opensAt = self::wallClock($state->registrationOpensAt, $state->registrationTimezone);
        $data->closesAt = self::wallClock($state->registrationClosesAt, $state->registrationTimezone);
        $data->entryFeeText = $state->entryFeeText;
        $data->elsewhere = $state->registrationLink !== null || $state->resultsLink !== null;
        $data->registrationLink = $state->registrationLink;
        $data->resultsLink = $state->resultsLink;
        $data->judges = $state->referees !== [];
        $data->qrTags = $state->competitorPageSettings->qrTagMode !== null;
        $data->qrTagMode = $state->competitorPageSettings->qrTagMode ?? QrTagMode::Entrant;
        $data->competitorPages = $state->competitorPageSettings->competitorPages;
        $data->liveResultsBeforePublishing = $state->competitorPageSettings->liveResultsBeforePublishing;
        $data->timeProposals = $state->competitorPageSettings->timeProposals;

        // An organisation with an online venue is proposed what "Online timing for all dates" proposes: the camera with
        // automatic results and live video (venue-parts.md "As built: season"). The switch stays off as for everybody: the wizard keeps no note that somebody switched it off, so an
        // "on" would come back on every visit of the step - and online timing cannot be turned off later
        if ($state->hasVenue) {
            $proposed = OnlineRoundSettingsFormData::proposed(true);
            $data->onlineCameraMode = $proposed->cameraMode ?? OnlineCameraMode::None;
            $data->onlineConfirmation = $proposed->confirmation ?? OnlineConfirmation::Automatic;
            $data->onlineVideo = $state->liveVideoAvailable && $proposed->videoEnabled;
            $data->onlineSeeEachOther = $state->liveVideoAvailable && $proposed->participantsSeeEachOther;
        }

        return $data;
    }

    #[Assert\Callback]
    public function validateSwitchedOnRows(ExecutionContextInterface $context): void
    {
        if ($this->registration && $this->opensAt !== null && $this->closesAt !== null && $this->closesAt <= $this->opensAt) {
            $context->buildViolation('competition_registration_closes_before_opens')
                ->atPath('closesAt')
                ->addViolation();
        }

        if ($this->elsewhere && self::trimmed($this->registrationLink) === null && self::trimmed($this->resultsLink) === null) {
            $context->buildViolation('event_wizard.extras.elsewhere_link_required')
                ->setTranslationDomain('messages')
                ->atPath('registrationLink')
                ->addViolation();
        }

        if ($this->qrTags && $this->qrTagMode === null) {
            $context->buildViolation('event_wizard.extras.qr_mode_required')
                ->setTranslationDomain('messages')
                ->atPath('qrTagMode')
                ->addViolation();
        }
    }

    public function tableSeats(RoundCategory $category): int
    {
        return match ($category) {
            RoundCategory::Solo => $this->tableSeatsSolo,
            RoundCategory::Duo => $this->tableSeatsDuo,
            RoundCategory::Team => $this->tableSeatsTeam,
        };
    }

    public function trimmedEntryFee(): null|string
    {
        return self::trimmed($this->entryFeeText);
    }

    public function trimmedRegistrationLink(): null|string
    {
        return $this->elsewhere ? self::trimmed($this->registrationLink) : null;
    }

    public function trimmedResultsLink(): null|string
    {
        return $this->elsewhere ? self::trimmed($this->resultsLink) : null;
    }

    private static function wallClock(null|DateTimeImmutable $instant, string $timezone): null|DateTimeImmutable
    {
        if ($instant === null) {
            return null;
        }

        return new DateTimeImmutable(RoundTimezone::toLocal($instant, $timezone)->format('Y-m-d H:i:s'));
    }

    private static function trimmed(null|string $value): null|string
    {
        $value = $value !== null ? trim($value) : null;

        return $value === '' ? null : $value;
    }
}
