<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PhpToken;
use PHPUnit\Framework\TestCase;

/**
 * Somebody who left a stopwatch or was taken out keeps their row in stopwatch_person (StopwatchPerson::$goneAt), so a read that
 * forgets it shows them again. Every statement on the table says what it does with them, and entities come from one place, whose
 * method says it in its name (docs/features/stopwatch.md "Together")
 */
final class StopwatchPeopleGoneCoverageTest extends TestCase
{
    private const string READS_THE_TABLE = '/\b(?:FROM|JOIN|UPDATE|INTO)\s+stopwatch_person\b/i';
    private const string SAYS_IT = '/\bgone_at\s+IS\s+(?:NOT\s+)?NULL\b/i';

    public function testEveryStatementSaysWhatItDoesWithWhoIsGone(): void
    {
        $statements = 0;
        $forgotten = [];

        foreach (self::files() as $relative => $code) {
            foreach (self::texts($code) as $text) {
                if (preg_match(self::READS_THE_TABLE, $text) !== 1) {
                    continue;
                }

                $statements++;

                if (preg_match(self::SAYS_IT, $text) !== 1) {
                    $forgotten[] = $relative;
                }
            }
        }

        self::assertGreaterThan(0, $statements);
        self::assertSame([], $forgotten, 'Who is gone still has a row: add "gone_at IS NULL", or read GetStopwatchPeople.');
    }

    public function testTheEntitiesComeFromTheRepositoryAlone(): void
    {
        $files = [];

        foreach (self::files() as $relative => $code) {
            if (preg_match('/\bStopwatchPerson::class\b/', $code) === 1) {
                $files[] = $relative;
            }
        }

        self::assertSame(['Repository/StopwatchPersonRepository.php'], $files);
    }

    public function testAStatementIsReadAsAWhole(): void
    {
        $code = <<<'CODE'
<?php
$one = <<<SQL
SELECT {$columns} FROM stopwatch_person person
WHERE person.stopwatch_id = :id AND person.gone_at IS NULL
SQL;
$two = "SELECT 1 FROM stopwatch_person WHERE stopwatch_id = {$id}";
$three = 'DELETE FROM stopwatch_person_note';
CODE;
        $reading = array_values(array_filter(self::texts($code), static fn (string $text): bool => preg_match(self::READS_THE_TABLE, $text) === 1));

        self::assertCount(2, $reading);
        self::assertSame([1, 0], array_map(static fn (string $text): int => (int) preg_match(self::SAYS_IT, $text), $reading));
    }

    /**
     * @return iterable<string, string> path relative to src => its code
     */
    private static function files(): iterable
    {
        $root = (string) realpath(__DIR__ . '/../src');

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $code = $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';

            // Reading the tokens of every file would take seconds
            if (preg_match('/stopwatch_person|StopwatchPerson/', $code) === 1) {
                yield substr($file->getPathname(), strlen($root) + 1) => $code;
            }
        }
    }

    /**
     * @return list<string> every text of the code, one with variables in it as one
     */
    private static function texts(string $code): array
    {
        $texts = [];
        $open = null;

        foreach (PhpToken::tokenize($code) as $token) {
            if ($open === null && $token->is(T_CONSTANT_ENCAPSED_STRING)) {
                $texts[] = $token->text;
            } elseif ($open === null && $token->is([T_START_HEREDOC, '"'])) {
                $open = '';
            } elseif ($open !== null && $token->is([T_END_HEREDOC, '"'])) {
                $texts[] = $open;
                $open = null;
            } elseif ($open !== null) {
                $open .= $token->text;
            }
        }

        return $texts;
    }
}
