<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRegistrationQuestion;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersClosed;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Repository\CompetitionRegistrationQuestionRepository;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswersRead;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionRefusal;

/**
 * The organiser's own questions in a registration (docs/features/competitions-management/registration.md "Own questions"): whom
 * they are asked, what may be answered, what is kept. An event without them costs no statement anywhere.
 */
readonly final class RegistrationOwnQuestions
{
    public function __construct(
        private CompetitionRegistrationQuestionRepository $questionRepository,
        private GetRoundRegistrations $getRoundRegistrations,
    ) {
    }

    /**
     * What a registration, or a round added to one, is asked: with the registration everything about these rounds, with a round
     * added later only what comes with it. Never what the person has answered already.
     *
     * @param list<string> $roundIds the rounds registered for now, where people choose them
     * @param list<string> $heldRoundIds rounds they have already
     *
     * @return array<string, CompetitionRegistrationQuestion>
     */
    public function askedOf(Competition $competition, array $roundIds = [], null|CompetitionParticipant $participant = null, bool $isFirstTime = true, array $heldRoundIds = []): array
    {
        if ($competition->asksOwnRegistrationQuestions() === false) {
            return [];
        }

        $choosesRounds = $competition->takesRegistrationsByRound();

        return array_filter(
            $this->questionRepository->ofCompetition($competition->id->toString()),
            static fn (CompetitionRegistrationQuestion $asked): bool => $asked->question()->isAsked(
                $roundIds,
                $choosesRounds,
                $isFirstTime,
                $heldRoundIds,
                isAnswered: $participant?->ownAnswerTo($asked)->isEmpty() === false,
            ),
        );
    }

    /**
     * Everything that is wrong at once; nothing is written
     *
     * @param array<string, CompetitionRegistrationQuestion> $asked askedOf()
     */
    public function read(Competition $competition, array $asked, RegistrationOwnAnswers $sent): RegistrationOwnAnswersRead
    {
        $answers = [];
        $refusals = [];

        foreach ($asked as $id => $entity) {
            $question = $entity->question();
            $answer = $question->read($sent->to($id));

            if ($answer instanceof RegistrationOwnAnswer && $answer->isEmpty()) {
                $answer = $question->refusalOfNoAnswer($competition->takesRegistrationsByRound());
            }

            if ($answer instanceof RegistrationQuestionRefusal) {
                $refusals[$id] = $answer;
            } elseif ($answer !== null) {
                $answers[$id] = $answer;
            }
        }

        return new RegistrationOwnAnswersRead(new RegistrationOwnAnswers($answers), $refusals);
    }

    /**
     * A question left open changes nothing: an answer the organiser wrote down for them stays, as their phone number does
     *
     * @param array<string, CompetitionRegistrationQuestion> $asked
     */
    public function keep(CompetitionParticipant $participant, array $asked, RegistrationOwnAnswers $answers, DateTimeImmutable $now): void
    {
        foreach ($asked as $id => $question) {
            if ($answers->to($id)->isEmpty() === false) {
                $participant->answerOwnQuestion($question, $answers->to($id), $now);
            }
        }
    }

    /**
     * What waited for the confirmation of a registration without an account. Nothing is refused here, whatever the organiser
     * changed since: answers to what is gone are dropped, a question that is new counts as added after them.
     *
     * @param list<string> $roundIds the rounds they get
     */
    public function keepConfirmed(CompetitionParticipant $participant, RegistrationOwnAnswers $answers, array $roundIds, DateTimeImmutable $now): void
    {
        $competition = $participant->competition;

        if ($answers->byQuestion === [] || $competition->registrationHasOwnQuestions === false) {
            return;
        }

        foreach ($this->questionRepository->ofCompetition($competition->id->toString()) as $id => $entity) {
            $question = $entity->question();

            if ($question->isAbout($roundIds, $competition->takesRegistrationsByRound())) {
                $participant->answerOwnQuestion($entity, $question->whatIsLeftOf($answers->to($id)), $now);
            }
        }
    }

    /**
     * Somebody registered changes their answers: only those they changed on their page, so what the organiser corrected since
     * stays. Taken back = the row is gone. Whoever never answered a question that has to be answered now is not made to.
     *
     * @throws RegistrationAnswersClosed
     * @throws RegistrationAnswersMissing
     */
    public function change(CompetitionParticipant $participant, RegistrationOwnAnswers $sent, RegistrationOwnAnswers $shown, DateTimeImmutable $now): void
    {
        $competition = $participant->competition;

        if ($competition->asksOwnRegistrationQuestions() === false) {
            return;
        }

        if ($competition->takesChangedRegistrationAnswers($now) === false) {
            throw new RegistrationAnswersClosed();
        }

        $choosesRounds = $competition->takesRegistrationsByRound();
        $roundIds = $choosesRounds
            ? array_keys($this->getRoundRegistrations->ofParticipant($competition->id->toString(), $participant->id->toString())->rounds)
            : [];
        $changed = [];
        $refusals = [];

        foreach ($this->questionRepository->ofCompetition($competition->id->toString()) as $id => $entity) {
            $question = $entity->question();

            if ($sent->has($id) === false || $question->isAside || $question->isAbout($roundIds, $choosesRounds) === false) {
                continue;
            }

            // Left alone: also one the question would refuse by now (fewer people in a team since then)
            if ($sent->to($id)->equals($shown->to($id))) {
                continue;
            }

            $current = $participant->ownAnswerTo($entity);
            $answer = $question->read($sent->to($id), $current->optionIds);

            if ($answer instanceof RegistrationQuestionRefusal) {
                $refusals[$id] = $answer;
            } elseif ($answer->equals(self::asKept($question, $shown->to($id), $current)) === false) {
                $refusal = $answer->isEmpty() ? $question->refusalOfNoAnswer($choosesRounds) : null;

                if ($refusal !== null) {
                    $refusals[$id] = $refusal;
                }

                $changed[$id] = [$entity, $answer];
            }
        }

        if ($refusals !== []) {
            throw new RegistrationAnswersMissing([], $refusals);
        }

        foreach ($changed as [$entity, $answer]) {
            $participant->answerOwnQuestion($entity, $answer, $now);
        }
    }

    /**
     * What the page showed, read as an answer is: a browser sends the lines of a hidden field back with other ends than they
     * were kept with
     */
    private static function asKept(RegistrationQuestion $question, RegistrationOwnAnswer $shown, RegistrationOwnAnswer $current): RegistrationOwnAnswer
    {
        $read = $question->read($shown, $current->optionIds);

        return $read instanceof RegistrationOwnAnswer ? $read : $shown;
    }
}
