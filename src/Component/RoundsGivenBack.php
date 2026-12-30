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
    public string $competitionId = '';

    /** The personal link proves who they are: connected at once whatever the event's rule, and their times still count */
    public bool $byLink = false;

    /** The name is somebody else's by now, so the organiser decides whatever the event's rule */
    public bool $isDispute = false;

    private null|RoundsUnderAnotherName $rounds = null;

    private null|bool $isConfirmedFirst = null;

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

    /**
     * @return list<string>
     */
    public function getSentences(): array
    {
        $rounds = $this->rounds();
        $sentences = [];

        if ($rounds->givenBack !== []) {
            $sentences[] = $this->translator->trans($this->isConfirmedFirst() ? 'participant_linking.rounds.gives_back_once_confirmed' : 'participant_linking.rounds.gives_back', [
                '%count%' => count($rounds->givenBack),
                '%rounds%' => $this->names($rounds->givenBack),
            ]);

            if ($rounds->othersKeepTheirSpot()) {
                $sentences[] = $this->translator->trans('participant_linking.rounds.others_keep_theirs');
            }

            $again = $this->choosingAgain($rounds);

            if ($again !== null) {
                $sentences[] = $this->translator->trans($again);
            }
        }

        $running = $rounds->leftToTheReferee();

        if ($running !== [] && $this->byLink === false && $this->isConfirmedFirst() === false) {
            $sentences[] = $this->translator->trans('participant_linking.rounds.referee_enters', ['%count%' => count($running), '%rounds%' => $this->names($running)]);
        }

        return $sentences;
    }

    /**
     * Said only where it is true: they choose their rounds themselves here, now, and every one of these is on offer
     */
    private function choosingAgain(RoundsUnderAnotherName $rounds): null|string
    {
        $competition = $this->competitionRepository->get($this->competitionId);

        // Publicly visible: nobody takes over a name elsewhere
        if ($competition->takesRegistrationsByRound() === false || $competition->registrationAvailability($this->clock->now(), true) !== RegistrationAvailability::Open) {
            return null;
        }

        $all = $this->getRegistrationRounds->ofCompetition($this->competitionId);
        $named = array_map(static fn (RoundUnderAnotherName $round): null|RegistrationRound => $all[$round->roundId] ?? null, $rounds->givenBack);

        if (array_any($named, static fn (null|RegistrationRound $round): bool => $round === null || $round->isOffered() === false)) {
            return null;
        }

        return array_any($named, static fn (null|RegistrationRound $round): bool => $round !== null && ($round->isFull() || $round->waiting > 0))
            ? 'participant_linking.rounds.choose_again_if_free'
            : 'participant_linking.rounds.choose_again';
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
