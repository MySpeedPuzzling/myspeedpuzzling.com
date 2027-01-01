<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\RoundRegistration;

/**
 * Everything a sequence of RoundRegistrationSequencesTest did and read, written to a file: two versions of the code are the
 * same for these registrations when their files are (ROUND_REGISTRATION_RECORD=<folder>). Ids and tokens are new in every
 * run, so each is written as the number of its first appearance.
 */
final class SequenceRecord
{
    /** @var array<string, string> */
    private array $names = [];

    /** @var list<string> */
    private array $lines = [];

    private function __construct(
        private readonly string $file,
    ) {
    }

    public static function asked(string $name): null|self
    {
        $folder = $_SERVER['ROUND_REGISTRATION_RECORD'] ?? null;

        return is_string($folder) && $folder !== '' ? new self($folder . '/' . $name . '.txt') : null;
    }

    public function add(string $what, mixed $value): void
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->lines[] = $what . ': ' . preg_replace_callback(
            '/[0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}|\b[0-9a-f]{64}\b|\b(?=[0-9A-Za-z]+[A-Z])[0-9A-Za-z]{22}\b/',
            fn (array $id): string => $this->names[$id[0]] ??= '#' . (count($this->names) + 1),
            $json,
        );
    }

    public function write(): void
    {
        file_put_contents($this->file, implode("\n", $this->lines) . "\n");
    }
}
