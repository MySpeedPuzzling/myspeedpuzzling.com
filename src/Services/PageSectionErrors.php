<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

/**
 * Collects what is wrong with one submitted section form (PageSectionRequestParser) - each reason once, and the first
 * reason of each field at the field itself.
 */
final class PageSectionErrors
{
    /** @var array<string, array{key: string, parameters: array<string, int|string>}> */
    private array $errors = [];

    /** @var array<string, array{key: string, parameters: array<string, int|string>}> */
    private array $fields = [];

    /**
     * @param array<string, int|string> $parameters
     * @param null|string $field the field it is about: "title", "links.0.url" - null for the whole section
     */
    public function add(string $key, array $parameters = [], null|string $field = null): void
    {
        if ($field !== null) {
            $this->fields[$field] ??= ['key' => $key, 'parameters' => $parameters];
        }

        $this->errors[$key . '|' . implode('|', $parameters)] ??= ['key' => $key, 'parameters' => $parameters];
    }

    /**
     * @return list<array{key: string, parameters: array<string, int|string>}>
     */
    public function all(): array
    {
        return array_values($this->errors);
    }

    /**
     * @return array<string, array{key: string, parameters: array<string, int|string>}>
     */
    public function byField(): array
    {
        return $this->fields;
    }
}
