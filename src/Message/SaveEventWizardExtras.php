<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLocks;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;

/**
 * The event creation wizard's "Extras" (W-creation-wizard-research.md §3.8) in one transaction - all or nothing: a row
 * refused (the display limit, a standing) rolls back every row written before it. An orchestration of the existing
 * messages, each only when its row changed, in this order:
 *
 * 1. $registration - ChangeCompetitionRegistrationSettings;
 * 2. $links - EditCompetition with the registration/results links elsewhere, every other field as it is;
 * 3. $removeReferees / $addReferees - the judges (AddCompetitionReferee answers its outcome, returned by the handler);
 * 4. $competitorPages - ChangeCompetitorPageSettings (QR tags, competitor pages, time proposals);
 * 5. $enableOnlineRounds - "Online timing" (docs/features/online-competitions/join-link.md §3.6): EnableOnlineRound per
 *    round that can use it (the simple timer, recorded automatically - D3, D4), then with $onlineCameraMode `required`
 *    UpdateOnlineRoundSettings per round (the camera, confirmed in the review or as $onlineConfirmation says, live video as
 *    $onlineVideo / $onlineSeeEachOther say - the round's
 *    other settings as they are; $onlineAsksReady false = no "I'm ready" step, ready-step.md), then $enableOnlineJoin ("Anyone with the link can join" - EnableOnlineJoin opens the rounds itself);
 * 6. $displays - AddCompetitionDisplay per row (`timerScreen`, `overlay`), refused over the event's limit;
 * 7. $standings - CreateCompetitionStanding per category ("overall standings");
 * 8. $tableLabels - SetRoundTableLabels per category ("Name the tables like your hall plan", spws-wizard.md package D).
 *
 * Holds the event's participants lock and every other key its nested messages take (the referees', the displays' -
 * SerializedByLocks), until the commit. EnableOnlineRound takes the event's participants lock (the composite's own key);
 * the settings and the join link take none.
 */
readonly final class SaveEventWizardExtras implements SerializedByLocks
{
    /**
     * @param list<RemoveCompetitionReferee> $removeReferees
     * @param list<AddCompetitionReferee> $addReferees
     * @param array<string, AddCompetitionDisplay> $displays the Extras row (form field) => its display
     * @param list<CreateCompetitionStanding> $standings
     * @param list<SetRoundTableLabels> $tableLabels
     * @param list<EnableOnlineRound> $enableOnlineRounds
     */
    public function __construct(
        public string $competitionId,
        public null|ChangeCompetitionRegistrationSettings $registration = null,
        public null|EditCompetition $links = null,
        public array $removeReferees = [],
        public array $addReferees = [],
        public null|ChangeCompetitorPageSettings $competitorPages = null,
        public array $displays = [],
        public array $standings = [],
        public array $tableLabels = [],
        public array $enableOnlineRounds = [],
        // null = the default of a newly enabled round (the simple timer); `required` = the camera, confirmed in the review
        public null|OnlineCameraMode $onlineCameraMode = null,
        public null|EnableOnlineJoin $enableOnlineJoin = null,
        // null = it follows the camera mode as above; chosen only in an organisation with an online venue
        public null|OnlineConfirmation $onlineConfirmation = null,
        // Live video of a camera round, and whether the participants see each other on it - asked with a venue only
        public bool $onlineVideo = false,
        public bool $onlineSeeEachOther = false,
        // "Ask puzzlers to tap I'm ready" (ready-step.md) - off only when the organiser turned it off
        public bool $onlineAsksReady = true,
    ) {
        $competitionId = strtolower($competitionId);
        $nested = [$registration, $links, ...$removeReferees, ...$addReferees, $competitorPages, ...array_values($displays), ...$standings, ...$tableLabels, ...$enableOnlineRounds, $enableOnlineJoin];

        if ($enableOnlineRounds === [] && ($onlineCameraMode !== null || $onlineConfirmation !== null || $onlineVideo || $onlineSeeEachOther || $enableOnlineJoin !== null || $onlineAsksReady === false)) {
            throw new \InvalidArgumentException('The camera mode and the join link come with the rounds turned on.');
        }

        foreach ($nested as $message) {
            if ($message !== null && strtolower($message->competitionId) !== $competitionId) {
                throw new \InvalidArgumentException('Every row must belong to the event locked.');
            }
        }
    }

    public function isEmpty(): bool
    {
        return $this->registration === null
            && $this->links === null
            && $this->removeReferees === []
            && $this->addReferees === []
            && $this->competitorPages === null
            && $this->displays === []
            && $this->standings === []
            && $this->tableLabels === []
            && $this->enableOnlineRounds === [];
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }

    public function moreLockKeys(): array
    {
        return array_values(array_unique(array_map(
            static fn (AddCompetitionReferee|AddCompetitionDisplay $message): string => $message->lockKey(),
            [...$this->addReferees, ...array_values($this->displays)],
        )));
    }
}
