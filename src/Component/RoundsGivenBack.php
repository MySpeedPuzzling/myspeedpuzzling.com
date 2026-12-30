<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetParticipantClaimPolicy;
use SpeedPuzzling\Web\Query\GetRegistrationRounds;
use SpeedPuzzling\Web\Query\GetRoundsUnderAnotherName;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\RegistrationRound;
use SpeedPuzzling\Web\Results\RoundsUnderAnotherName;
use SpeedPuzzling\Web\Results\RoundUnderAnotherName;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\RoundNames;
use SpeedPuzzling\Web\Value\ParticipantClaimPolicy;
use SpeedPuzzling\Web\Value\RegistrationAvailability;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * What becomes of the viewer's rounds when they take over another name of the event, said in the form that does it
 * (docs/features/competitions-management/participant-linking.md "Rounds when somebody takes over another name"): the
 * rounds they give back, whether they can choose them again, and that the referee enters the time of one that runs. Its
 * hidden field sends the rounds it named back (ToldRounds) - others by now, and nothing happens.
 *
 * One statement for a signed-in viewer, two or three more only when there is something to say.
 */
#[AsTwigComponent]
final class RoundsGivenBack
{
    private const string AGAIN = 'choose_again';
    private const string AGAIN_IF_FREE = 'choose_again_if_free';
    private const string ONLY_THE_ORGANISER = 'only_the_organiser';

    public string $competitionId = '';

    /** The personal link proves who they are: connected at once whatever the event's rule, and their times still count */
    public bool $byLink = false;

    /** The name is somebody else's by now, so the organiser decides whatever the event's rule */
    public bool $isDispute = false;

    private null|RoundsUnderAnotherName $rounds = null;

    private null|bool $isConfirmedFirst = null;

    private null|string $again = null;

    private bool $isAgainKnown = false;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetRoundsUnderAnotherName $getRoundsUnderAnotherName,
        readonly private GetParticipantClaimPolicy $getParticipantClaimPolicy,
        readonly private GetRegistrationRounds $getRegistrationRounds,
        readonly private CompetitionRepository $competitionRepository,
        readonly private RoundNames $roundNames,
        readonly private ClockInterface $clock,
        readonly private TranslatorInterface $translator,
    ) {
    }

    public function getTold(): string
    {
        return implode(',', $this->rounds()->givenBackRoundIds());
    }

    /** What they lose, or that the referee enters their time; null = nothing becomes of their rounds */
    public function getTitle(): null|string
    {
        $givenBack = $this->rounds()->givenBack;

        if ($givenBack === []) {
            return $this->running();
        }

        return $this->translator->trans($this->isConfirmedFirst() ? 'participant_linking.rounds.gives_back_once_confirmed' : 'participant_linking.rounds.gives_back', [
            '%count%' => count($givenBack),
            '%rounds%' => $this->names($givenBack),
        ]);
    }

    /**
     * @return list<string>
     */
    public function getParagraphs(): array
    {
        $rounds = $this->rounds();

        if ($rounds->givenBack === []) {
            return [];
        }

        $others = $rounds->othersKeepTheirSpot() ? 'participant_linking.rounds.others_keep_theirs' : null;
        $again = $this->choosingAgain();
        $after = implode(' ', array_map(fn (string $key): string => $this->translator->trans($key, ['%count%' => count($rounds->givenBack)]), array_filter([$others, $again !== null ? 'participant_linking.rounds.' . $again : null])));

        return array_values(array_filter([$after, $this->running()]));
    }

    /** The spot may be gone for good */
    public function isAtRisk(): bool
    {
        return $this->rounds()->givenBack !== [] && in_array($this->choosingAgain(), [self::ONLY_THE_ORGANISER, self::AGAIN_IF_FREE], true);
    }

    private function running(): null|string
    {
        $running = $this->rounds()->leftToTheReferee();

        return $running !== [] && $this->byLink === false && $this->isConfirmedFirst() === false
            ? $this->translator->trans('participant_linking.rounds.referee_enters', ['%count%' => count($running), '%rounds%' => $this->names($running)])
            : null;
    }

    /**
     * Whether they can have these rounds again: only what is true now. Before the registration opens nothing is said - they
     * cannot choose yet, and will
     */
    private function choosingAgain(): null|string
    {
        if ($this->isAgainKnown === false) {
            $this->again = $this->readChoosingAgain();
            $this->isAgainKnown = true;
        }

        return $this->again;
    }

    private function readChoosingAgain(): null|string
    {
        $competition = $this->competitionRepository->get($this->competitionId);
        // Publicly visible: nobody takes over a name elsewhere
        $availability = $competition->registrationAvailability($this->clock->now(), true);

        if ($competition->takesRegistrationsByRound() === false) {
            return self::ONLY_THE_ORGANISER;
        }

        if ($availability !== RegistrationAvailability::Open) {
            return $availability === RegistrationAvailability::NotYetOpen ? null : self::ONLY_THE_ORGANISER;
        }

        $all = $this->getRegistrationRounds->ofCompetition($this->competitionId);
        $named = array_map(static fn (RoundUnderAnotherName $round): null|RegistrationRound => $all[$round->roundId] ?? null, $this->rounds()->givenBack);

        if (array_any($named, static fn (null|RegistrationRound $round): bool => $round === null || $round->isOffered() === false)) {
            return self::ONLY_THE_ORGANISER;
        }

        return array_any($named, static fn (null|RegistrationRound $round): bool => $round !== null && ($round->isFull() || $round->waiting > 0))
            ? self::AGAIN_IF_FREE
            : self::AGAIN;
    }

    private function isConfirmedFirst(): bool
    {
        return $this->isConfirmedFirst ??= $this->isDispute
            || ($this->byLink === false && $this->getParticipantClaimPolicy->of($this->competitionId)['policy'] === ParticipantClaimPolicy::Approval);
    }

    private function rounds(): RoundsUnderAnotherName
    {
        if ($this->rounds !== null) {
            return $this->rounds;
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();

        return $this->rounds = $profile !== null ? $this->getRoundsUnderAnotherName->ofPlayer($this->competitionId, $profile->playerId) : new RoundsUnderAnotherName();
    }

    /**
     * @param list<RoundUnderAnotherName> $rounds
     */
    private function names(array $rounds): string
    {
        return implode(
            $this->translator->getLocale() === 'ja' ? '、' : ', ',
            array_map(fn (RoundUnderAnotherName $round): string => $this->roundNames->shown($round->name, $round->generatedName), $rounds),
        );
    }
}
