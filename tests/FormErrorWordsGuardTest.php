<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PhpToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

/**
 * What a form says when it refuses a field is looked up in `validators.*.yml`, never in `messages.*.yml` - a key that
 * stands only in the latter is shown to people as it is ("league_manage.rules.errors.int_list_gap").
 *
 * Read from the source: `invalid_message`, `invalidMessage:`, the messages of constraints (`message:`, `minMessage:` …, and
 * the property of our own ones), `buildViolation()` and `addViolation()`. Left out: a key the code translates itself
 * (`trans()`) or one that names its own domain (`setTranslationDomain()`).
 */
final class FormErrorWordsGuardTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../';

    public function testEveryKeyOfARefusedFieldHasItsWords(): void
    {
        $files = Finder::create()->files()->in(self::ROOT . 'src')->name('*.php')->contains('/Symfony\\\\Component\\\\(Form|Validator)\\\\/');
        $used = [];

        foreach ($files as $file) {
            foreach (self::keysIn($file->getContents()) as $key) {
                $used[$key][] = $file->getRelativePathname();
            }
        }

        self::assertGreaterThan(80, count($used), 'The guard no longer finds the keys.');

        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            $words = self::flat(Yaml::parseFile(sprintf('%stranslations/validators.%s.yml', self::ROOT, $locale)));
            $missing = array_map(static fn (array $places): string => implode(', ', array_unique($places)), array_diff_key($used, $words));

            self::assertSame([], $missing, sprintf('Add these keys to translations/validators.%s.yml.', $locale));
        }
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('provideCode')]
    public function testWhatIsRead(string $code, array $expected): void
    {
        self::assertSame($expected, self::keysIn('<?php ' . $code));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function provideCode(): iterable
    {
        yield 'a form option' => ["\$x = ['invalid_message' => 'a.b', 'help' => 'c.d'];", ['a.b']];
        yield 'a refused value' => ["throw new TransformationFailedException(sprintf('%d', 1), invalidMessage: 'a.b', invalidMessageParameters: ['c.d' => 1]);", ['a.b']];
        yield 'an attribute' => ["final class A { #[Assert\\Length(max: 5, minMessage: 'a.b', maxMessage: 'c_d')] public string \$a = 'e.f'; }", ['a.b', 'c_d']];
        yield 'one of two' => ["new NotBlank(message: \$pair ? 'a.b' : ('c.d'), groups: ['e.f']);", ['a.b', 'c.d']];
        yield 'translated by the code' => ["new NotBlank(message: \$this->translator->trans('a.b', ['c.d' => 1])); \$context->addViolation('e.f');", ['e.f']];
        yield 'our own constraint' => ["final class A extends Constraint { public string \$message = 'a.b'; }", ['a.b']];
        yield 'another class' => ["final class A { public string \$message = 'a.b'; }", []];
        yield 'a violation' => ["\$context->buildViolation('a.b')->atPath('c.d')->addViolation();", ['a.b']];
        yield 'with its own domain' => ["\$context->buildViolation('a.b')->setTranslationDomain('messages')->addViolation(); \$context->buildViolation('c.d')->addViolation();", ['c.d']];
        yield 'a sentence' => ["new NotBlank(message: 'Choose a day.');", []];
    }

    /**
     * @return list<string>
     */
    private static function keysIn(string $code): array
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($code), static fn (PhpToken $token): bool => !$token->isIgnorable()));
        $ownConstraint = preg_match('/\bextends\s+Constraint\b/', $code) === 1;
        $keys = [];

        foreach ($tokens as $index => $token) {
            $next = $tokens[$index + 1] ?? null;

            $from = match (true) {
                $next === null => null,
                $token->is(T_STRING) && $next->is(':') && preg_match('/^(message|\w+Message)$/', $token->text) === 1,
                $token->is(T_CONSTANT_ENCAPSED_STRING) && $next->is(T_DOUBLE_ARROW) && trim($token->text, '\'"') === 'invalid_message',
                $ownConstraint && $token->is(T_VARIABLE) && $next->is('=') && preg_match('/^\$(message|\w+Message)$/', $token->text) === 1 => $index + 2,
                $token->is(T_STRING) && in_array($token->text, ['buildViolation', 'addViolation'], true) && $next->is('(') && !self::namesItsDomain($tokens, $index) => $index + 2,
                default => null,
            };

            if ($from !== null) {
                array_push($keys, ...self::keysOfOneValue($tokens, $from));
            }
        }

        return $keys;
    }

    /**
     * The keys written in one value: up to the comma or the bracket that ends it.
     *
     * @param list<PhpToken> $tokens
     * @return list<string>
     */
    private static function keysOfOneValue(array $tokens, int $from): array
    {
        $keys = [];
        $depth = 0;
        $translated = null;

        for ($index = $from; $index < count($tokens); $index++) {
            $token = $tokens[$index];

            if ($depth === 0 && $token->is([',', ')', ']', ';'])) {
                break;
            }

            // Inside the brackets of trans(): the code's own words
            $translated = match (true) {
                $translated === null && $token->is(T_STRING) && $token->text === 'trans' => $depth,
                $translated === $depth && !$token->is([T_STRING, '(']) => null,
                default => $translated,
            };
            $depth += $token->is(['(', '[']) ? 1 : ($token->is([')', ']']) ? -1 : 0);
            $text = trim($token->text, '\'"');

            // One of our keys: small letters with a dot or an underscore, no sentence
            if ($translated === null && $token->is(T_CONSTANT_ENCAPSED_STRING) && preg_match('/^[a-z0-9]+([._][a-z0-9]+)+$/', $text) === 1) {
                $keys[] = $text;
            }
        }

        return $keys;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function namesItsDomain(array $tokens, int $from): bool
    {
        for ($index = $from; $index < count($tokens) && !$tokens[$index]->is(';'); $index++) {
            if ($tokens[$index]->is(T_STRING) && $tokens[$index]->text === 'setTranslationDomain') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, true>
     */
    private static function flat(mixed $words, string $before = ''): array
    {
        if (!is_array($words)) {
            return [rtrim($before, '.') => true];
        }

        $flat = [];

        foreach ($words as $key => $below) {
            $flat += self::flat($below, $before . $key . '.');
        }

        return $flat;
    }
}
