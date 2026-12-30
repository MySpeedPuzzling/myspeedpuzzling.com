<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;

/**
 * Answers to the organiser's own questions by the question's id. A question that is not in the list was not asked; one with an
 * empty answer was, and is left open.
 */
readonly final class RegistrationOwnAnswers
{
    public const string FIELD = 'own';

    public function __construct(
        /** @var array<string, RegistrationOwnAnswer> */
        public array $byQuestion = [],
    ) {
    }

    /**
     * `own[<question>][text]`, `[options][]`, `[people][]` with `[players][]` beside it (whom a name was picked from) and `[unknown]`. Only the shape is read here, and never more than a question may
     * have plus one: too many are refused by RegistrationQuestion::read(), not cut off silently.
     */
    public static function fromRequest(Request $request, string $field = self::FIELD): self
    {
        $answers = [];

        foreach (array_slice($request->request->all($field), 0, RegistrationQuestion::MAX_KEPT, true) as $questionId => $sent) {
            if (is_array($sent) === false || Uuid::isValid((string) $questionId) === false) {
                continue;
            }

            $text = $sent['text'] ?? '';
            $answers[strtolower((string) $questionId)] = new RegistrationOwnAnswer(
                is_string($text) ? $text : '',
                self::texts($sent['options'] ?? [], RegistrationQuestion::MAX_OPTIONS_KEPT),
                self::people($sent['people'] ?? [], $sent['players'] ?? []),
                ($sent['unknown'] ?? null) === '1',
            );
        }

        return new self($answers);
    }

    /**
     * Rubbish in the column is no answer, never an error
     */
    public static function fromStored(mixed $stored): self
    {
        $answers = [];

        foreach (is_array($stored) ? $stored : [] as $questionId => $answer) {
            if (is_string($questionId) && is_array($answer)) {
                $text = $answer['text'] ?? '';
                $answers[$questionId] = new RegistrationOwnAnswer(
                    is_string($text) ? $text : '',
                    array_values(array_filter((array) ($answer['options'] ?? []), is_string(...))),
                    RegistrationNamedPerson::typed(...array_filter((array) ($answer['people'] ?? []), is_string(...))),
                    ($answer['unknown'] ?? null) === true,
                );
            }
        }

        return new self($answers);
    }

    /**
     * Kept only without an account, where names are only typed
     *
     * @return null|array<string, array{text: string, options: list<string>, people: list<string>, unknown?: true}> null = nothing to keep
     */
    public function toStored(): null|array
    {
        $given = array_filter($this->byQuestion, static fn (RegistrationOwnAnswer $answer): bool => $answer->isEmpty() === false);

        return $given === [] ? null : array_map(
            static fn (RegistrationOwnAnswer $answer): array => ['text' => $answer->text, 'options' => $answer->optionIds, 'people' => array_map(strval(...), $answer->people)] + ($answer->isNotKnownYet ? ['unknown' => true] : []),
            $given,
        );
    }

    /**
     * As much of each as a question may take: for what is kept unchecked (the form of a robot is, too)
     */
    public function cut(): self
    {
        return new self(array_map(static fn (RegistrationOwnAnswer $answer): RegistrationOwnAnswer => new RegistrationOwnAnswer(
            mb_substr($answer->text, 0, RegistrationQuestion::LONG_TEXT_MAX_LENGTH),
            array_map(static fn (string $id): string => mb_substr($id, 0, 36), $answer->optionIds),
            array_map(static fn (RegistrationNamedPerson $person): RegistrationNamedPerson => new RegistrationNamedPerson(mb_substr($person->name, 0, RegistrationQuestion::PERSON_NAME_MAX_LENGTH), $person->playerId), $answer->people),
            $answer->isNotKnownYet,
        ), $this->byQuestion));
    }

    public function to(string $questionId): RegistrationOwnAnswer
    {
        return $this->byQuestion[$questionId] ?? new RegistrationOwnAnswer();
    }

    /**
     * @return list<string> the accounts sent with the names, whatever they are
     */
    public function playerIds(): array
    {
        $ids = [];

        foreach ($this->byQuestion as $answer) {
            foreach ($answer->people as $person) {
                if ($person->playerId !== null) {
                    $ids[$person->playerId] = $person->playerId;
                }
            }
        }

        return array_values($ids);
    }

    public function has(string $questionId): bool
    {
        return isset($this->byQuestion[$questionId]);
    }

    /**
     * @return list<RegistrationNamedPerson>
     */
    private static function people(mixed $names, mixed $playerIds): array
    {
        $people = [];

        foreach (is_array($names) ? $names : [] as $line => $name) {
            if (is_string($name) && trim($name) !== '' && count($people) <= RegistrationQuestion::MAX_PEOPLE) {
                $playerId = is_array($playerIds) ? $playerIds[$line] ?? null : null;
                $people[] = new RegistrationNamedPerson($name, is_string($playerId) && Uuid::isValid($playerId) ? strtolower($playerId) : null);
            }
        }

        return $people;
    }

    /**
     * Fields left empty do not count
     *
     * @return list<string>
     */
    private static function texts(mixed $sent, int $most): array
    {
        $texts = array_filter(is_array($sent) ? $sent : [], static fn (mixed $text): bool => is_string($text) && trim($text) !== '');

        /** @var list<string> $texts */
        $texts = array_slice(array_values($texts), 0, $most + 1);

        return $texts;
    }
}
