<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRegistrationQuestion;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersClosed;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Query\GetPersonsTeams;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Query\SearchPlayers;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRegistrationNamedPuzzlerRepository;
use SpeedPuzzling\Web\Repository\CompetitionRegistrationQuestionRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\RegistrationNamedPerson;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswersRead;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\RegistrationQuestionRefusal;
use SpeedPuzzling\Web\Value\TeammateWishRefusal;

/**
 * The organiser's own questions in a registration (docs/features/competitions-management/registration.md "Own questions"): whom
 * they are asked, what may be answered, what is kept. An event without them costs no statement anywhere.
 */
readonly final class RegistrationOwnQuestions
{
    public function __construct(
        private CompetitionRegistrationQuestionRepository $questionRepository,
        private GetRoundRegistrations $getRoundRegistrations,
        private SearchPlayers $searchPlayers,
        private PlayerRepository $playerRepository,
        private GetPersonsTeams $getPersonsTeams,
        private CompetitionTeamRepository $teamRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private CompetitionRegistrationNamedPuzzlerRepository $namedPuzzlerRepository,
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
     * @param null|string $askerId whose account it is - only they pick others from the suggestions
     */
    public function read(Competition $competition, array $asked, RegistrationOwnAnswers $sent, null|string $askerId = null): RegistrationOwnAnswersRead
    {
        $offered = $this->offered($competition, $sent, $askerId);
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
                $answers[$id] = self::withAccounts($answer, $offered);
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
                $participant->answerOwnQuestion($question, $answers->to($id), $now, $this->playersIn($answers->to($id)));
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
    public function change(CompetitionParticipant $participant, RegistrationOwnAnswers $sent, RegistrationOwnAnswers $shown, DateTimeImmutable $now, null|string $askerId = null): void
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
        $offered = $this->offered($competition, $sent, $askerId);
        $changed = [];
        $renamed = [];
        $refusals = [];
        $teams = null;

        foreach ($this->questionRepository->ofCompetition($competition->id->toString()) as $id => $entity) {
            $question = $entity->question();

            if ($sent->has($id) === false || $question->isAside || $question->isAbout($roundIds, $choosesRounds) === false) {
                continue;
            }

            // Left alone: also one the question would refuse by now (fewer people in a team since then)
            if ($sent->to($id)->equals($shown->to($id))) {
                continue;
            }

            // Names come only from a page opened before the organisers put the team together: they stay what the person wrote
            if ($question->kind === RegistrationQuestionKind::PairOrTeam && $sent->to($id)->people === []) {
                $teams ??= $this->getPersonsTeams->ofParticipant($competition->id->toString(), $participant->id->toString());
                $team = $teams[$question->roundIds[0]] ?? null;

                // In a pair or team already: whom they named stays as it was, only its name is theirs to change
                if ($team !== null) {
                    $name = $question->asksTeamName ? $question->readTeamName($sent->to($id)->text) : $team->nameToChange;

                    if ($name instanceof RegistrationQuestionRefusal) {
                        $refusals[$id] = $name;
                    } elseif ($name !== $team->nameToChange && $sent->to($id)->text !== $shown->to($id)->text) {
                        if ($team->isNameOpen === false) {
                            $refusals[$id] = RegistrationQuestionRefusal::TeamNameClosed;
                        } elseif ($shown->to($id)->text !== $team->nameToChange) {
                            $refusals[$id] = $team->nameToChange !== '' ? RegistrationQuestionRefusal::TeamNameChanged : RegistrationQuestionRefusal::TeamNameEmptied;
                        }

                        $renamed[$id] = [$entity, $team->id, $name];
                    }

                    continue;
                }
            }

            $current = $participant->ownAnswerTo($entity);
            $answer = $question->read($sent->to($id), $current);

            if ($answer instanceof RegistrationOwnAnswer) {
                $answer = self::withAccounts($answer, $offered, $current);
            }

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
            $participant->answerOwnQuestion($entity, $answer, $now, $this->playersIn($answer));
            $participant->hasChangedAnswerTo($entity, $now);
        }

        foreach ($renamed as [$entity, $teamId, $name]) {
            $this->renameTeam($entity, $teamId, $name, $now);
            $participant->hasChangedAnswerTo($entity, $now);
        }
    }

    /**
     * The question about the pair or team of this round, when it asks who plays in it
     */
    public function aboutTeamIn(Competition $competition, string $roundId): null|RegistrationQuestion
    {
        if ($competition->asksOwnRegistrationQuestions() === false) {
            return null;
        }

        foreach ($this->questionRepository->ofCompetition($competition->id->toString()) as $entity) {
            $question = $entity->question();

            if ($question->kind === RegistrationQuestionKind::PairOrTeam && $question->isAside === false && $question->asksPeople && in_array($roundId, $question->roundIds, true)) {
                return $question;
            }
        }

        return null;
    }

    /**
     * Somebody asked for on a free place, by the same rules as a name in an answer: the account stays only when it was offered to them
     *
     * @param null|string $askerId whose account it is - only they pick others from the suggestions
     */
    public function readTeammate(Competition $competition, RegistrationQuestion $question, string $name, null|string $pickedPlayerId, null|string $askerId): RegistrationNamedPerson|TeammateWishRefusal
    {
        $answer = $question->read(new RegistrationOwnAnswer(people: [new RegistrationNamedPerson($name, $pickedPlayerId)]));

        if ($answer instanceof RegistrationQuestionRefusal) {
            return $answer === RegistrationQuestionRefusal::PersonNameTooLong ? TeammateWishRefusal::NameTooLong : TeammateWishRefusal::NameInvalid;
        }

        $offered = $this->offered($competition, new RegistrationOwnAnswers([$question->id => $answer]), $askerId);

        return self::withAccounts($answer, $offered)->people[0] ?? TeammateWishRefusal::NameMissing;
    }

    /**
     * The name everybody sees, and in the answers of all who are in it: the organiser reads one name, not what each of them wrote once.
     * Nobody is told of it.
     */
    private function renameTeam(CompetitionRegistrationQuestion $question, string $teamId, string $name, DateTimeImmutable $now): void
    {
        $team = $this->teamRepository->get($teamId);
        $team->rename($name);

        foreach ($this->participantRoundRepository->findByTeam($team) as $entry) {
            $answer = $entry->participant->ownAnswerTo($question);

            if ($answer->text !== '') {
                $entry->participant->answerOwnQuestion($question, $answer->withText($name), $now);
            }
        }
    }

    /**
     * The same statements when somebody was picked, whoever it was: neither the answer nor its time says anything about them
     *
     * @return array<string, string> player id => the words the suggestions show them with
     */
    private function offered(Competition $competition, RegistrationOwnAnswers $sent, null|string $askerId): array
    {
        $playerIds = $sent->playerIds();

        if ($askerId === null || $playerIds === []) {
            return [];
        }

        // "This is not me": picked again they stay a plain name, and nothing says so
        return array_diff_key(
            $this->searchPlayers->namesToPick($askerId, $playerIds),
            array_flip($this->namedPuzzlerRepository->whoDeclined($competition->id->toString(), $askerId)),
        );
    }

    /**
     * The words always stay as they were sent. The account stays with them only when it is one the person was offered by these words; a
     * name left as it was keeps the one it has.
     *
     * @param array<string, string> $offered offered()
     */
    private static function withAccounts(RegistrationOwnAnswer $answer, array $offered, RegistrationOwnAnswer $before = new RegistrationOwnAnswer()): RegistrationOwnAnswer
    {
        return $answer->withPeople(static fn (RegistrationNamedPerson $person): RegistrationNamedPerson => new RegistrationNamedPerson(
            $person->name,
            $person->playerId !== null && ($offered[$person->playerId] ?? null) === $person->name
                ? $person->playerId
                : array_find($before->people, static fn (RegistrationNamedPerson $named): bool => $named->name === $person->name)?->playerId,
        ));
    }

    /**
     * @return array<string, Player> by id
     */
    private function playersIn(RegistrationOwnAnswer $answer): array
    {
        $players = [];

        foreach ($answer->people as $person) {
            if ($person->playerId !== null) {
                $players[$person->playerId] = $this->playerRepository->get($person->playerId);
            }
        }

        return $players;
    }

    /**
     * What the page showed, read as an answer is: a browser sends the lines of a hidden field back with other ends than they
     * were kept with
     */
    private static function asKept(RegistrationQuestion $question, RegistrationOwnAnswer $shown, RegistrationOwnAnswer $current): RegistrationOwnAnswer
    {
        $read = $question->read($shown, $current);

        return $read instanceof RegistrationOwnAnswer ? self::withAccounts($read, [], $current) : $shown;
    }
}
