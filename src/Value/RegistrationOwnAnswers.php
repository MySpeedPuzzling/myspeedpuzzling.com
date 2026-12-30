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
     * `own[<question>][text]`, `[options][]`, `[people][]` and `[unknown]`. Only the shape is read here, and never more than a question may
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
                self::texts($sent['people'] ?? [], RegistrationQuestion::MAX_PEOPLE),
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
                    array_values(array_filter((array) ($answer['people'] ?? []), is_string(...))),
                    ($answer['unknown'] ?? null) === true,
                );
            }
        }

        return new self($answers);
    }

    /**
     * @return null|array<string, array{text: string, options: list<string>, people: list<string>, unknown?: true}> null = nothing to keep
     */
    public function toStored(): null|array
    {
        $given = array_filter($this->byQuestion, static fn (RegistrationOwnAnswer $answer): bool => $answer->isEmpty() === false);

        return $given === [] ? null : array_map(
            static fn (RegistrationOwnAnswer $answer): array => ['text' => $answer->text, 'options' => $answer->optionIds, 'people' => $answer->people] + ($answer->isNotKnownYet ? ['unknown' => true] : []),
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
            array_map(static fn (string $name): string => mb_substr($name, 0, RegistrationQuestion::PERSON_NAME_MAX_LENGTH), $answer->people),
            $answer->isNotKnownYet,
        ), $this->byQuestion));
    }

    public function to(string $questionId): RegistrationOwnAnswer
    {
        return $this->byQuestion[$questionId] ?? new RegistrationOwnAnswer();
    }

    public function has(string $questionId): bool
    {
        return isset($this->byQuestion[$questionId]);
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
