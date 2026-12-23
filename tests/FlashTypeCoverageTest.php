<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PhpToken;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use Symfony\Component\Finder\Finder;

/**
 * A flash of a type nobody renders is a message nobody reads: 'primary' ("player not found") and 'error' (a refused merge)
 * were saved and never shown. Every flash written under src/ has a type base.html.twig shows, or is a named
 * flash another page takes on purpose - the literal ones, the ones behind a constant, both sides of a ternary or a match,
 * and the ones handed over as a parameter of a helper.
 */
final class FlashTypeCoverageTest extends TestCase
{
    /** Flashes read by name, never shown as a message by the layout => who reads them */
    private const array NAMED = [
        'auth_password_reset_sent' => 'CheckEmailFlash::take() - "Check your email"',
        'auth_sign_in_link_sent' => 'CheckEmailFlash::take() - "Check your email"',
        'comparison_added' => 'base.html.twig, players/_card, msp_rating/_card',
        'created_voucher_codes' => 'admin/vouchers.html.twig',
        'data_import_saved' => 'data_import/_saved_notice.html.twig',
        'event_just_joined' => 'EventJustJoinedFlash',
        'event_wizard_published' => 'ManageCompetitionController',
        'import_add_list' => 'data_import/add_list.html.twig',
        'league_managers_nobody' => 'league_manage/settings.html.twig',
        'league_managers_notice' => 'league_manage/settings.html.twig',
        'organizer_landing' => 'the _layout of league_manage, event_manage and series_manage',
        'organizer_notice' => 'league_manage/_layout.html.twig',
        'participant_link_suggestions' => 'participants_sheet/page.html.twig',
        'pat_created' => 'settings/developers.html.twig',
        'social_link_just_connected' => 'settings/security.html.twig',
    ];

    /**
     * Files whose flash type is a parameter: the helper and the position of the type among its arguments. Its calls are
     * read in the file itself and in every file that names its class (a trait, a parent, a service).
     *
     * @var array<string, array{0: string, 1: int}>
     */
    private const array HELPERS = [
        'Controller/ConfirmParticipantImportController.php' => ['flash', 0],
        'Controller/Events/AbstractEventFollowController.php' => ['failure', 4],
        'Controller/JoinCompetitionController.php' => ['flashAndRedirect', 0],
        'Controller/OnlineModeration/OnlineModerationActController.php' => ['answer', 3],
        'Controller/OnlineRounds/AnswersTheHostOnMessages.php' => ['answerTheHostOnMessages', 2],
        'Controller/OnlineStage/OnlineStageGuestFormController.php' => ['answer', 3],
        'Controller/OnlineVenue/AnswersTheHost.php' => ['answerTheHost', 2],
        'Controller/ParticipantClaim/ParticipantClaimConfirmController.php' => ['withFlash', 0],
        'Controller/ParticipantLinking/ClaimParticipantController.php' => ['flashAndRedirect', 0],
        'Services/CheckEmailFlash.php' => ['CheckEmailFlash::add', 1],
        'Services/OnlineAdvance/AdvanceHostActions.php' => ['say', 0],
    ];

    /** Files whose flash type comes from a list of notices: every 'type' => '…' in the file is read instead */
    private const array NOTICE_LISTS = [
        'Controller/DataImport/DecideImportPuzzlesController.php',
        'Controller/MyData/MyDataPuzzleRowController.php',
    ];

    public function testEveryFlashHasATypeSomebodyShows(): void
    {
        $shown = self::typesTheLayoutShows();
        $sources = [];

        foreach (Finder::create()->files()->in(__DIR__ . '/../src')->name('*.php')->sortByName() as $file) {
            $sources[str_replace('\\', '/', $file->getRelativePathname())] = $file->getContents();
        }

        $found = [];
        $chosenAtRuntime = [];

        foreach ($sources as $path => $source) {
            if (str_contains($source, 'addFlash(') === false && str_contains($source, 'getFlashBag()') === false) {
                continue;
            }

            foreach (self::flashTypes($path, $source) as [$line, $types]) {
                if ($types === []) {
                    $chosenAtRuntime[$path] = $line;
                }

                foreach ($types as $type) {
                    $found[] = [$path . ':' . $line, $type];
                }
            }
        }

        $known = [...array_keys(self::HELPERS), ...self::NOTICE_LISTS];
        self::assertSame([], array_diff(array_keys($chosenAtRuntime), $known), 'The type of these flashes is not written where they are added - list the file in HELPERS or NOTICE_LISTS, so the types handed to it are checked too.');
        self::assertSame([], array_diff($known, array_keys($chosenAtRuntime)), 'Listed in HELPERS or NOTICE_LISTS, but no flash there has its type chosen at runtime any more.');

        foreach (self::HELPERS as $helperPath => [$helper, $position]) {
            $calls = 0;

            foreach ($sources as $path => $source) {
                if ($path !== $helperPath && preg_match('/\b' . basename($helperPath, '.php') . '\b/', $source) !== 1) {
                    continue;
                }

                foreach (self::calls($source, $helper) as [$line, $arguments]) {
                    $types = self::typesIn($arguments[$position] ?? [], $path, $source);
                    self::assertNotSame([], $types, sprintf('%s:%d hands %s() a flash type this test cannot read.', $path, $line, $helper));
                    $calls++;

                    foreach ($types as $type) {
                        $found[] = [$path . ':' . $line, $type];
                    }
                }
            }

            self::assertGreaterThan(0, $calls, sprintf('No call of %s() (%s) found.', $helper, $helperPath));
        }

        foreach (self::NOTICE_LISTS as $path) {
            self::assertGreaterThan(0, preg_match_all('/\'type\'\s*=>\s*\'([^\']*)\'/', $sources[$path], $matches), $path);

            foreach ($matches[1] as $type) {
                $found[] = [$path, $type];
            }
        }

        $unseen = [];

        foreach ($found as [$where, $type]) {
            if (in_array($type, $shown, true) === false && array_key_exists($type, self::NAMED) === false) {
                $unseen[] = $where . ' ' . $type;
            }
        }

        self::assertGreaterThan(300, count($found), 'Far fewer flashes found than there are - does this test still read them?');
        self::assertSame([], $unseen, sprintf('Nobody shows a flash of these types - use one of %s, or add a flash another page reads by its name to NAMED.', implode(', ', $shown)));
        self::assertSame([], array_values(array_diff(array_keys(self::NAMED), array_column($found, 1))), 'Listed in NAMED, but nothing adds them any more.');
    }

    /** The cards that open in a frame show what a tap in them did themselves - the same types as the layout */
    public function testTheCardsShowTheTypesOfTheLayout(): void
    {
        foreach (['players/_card.html.twig', 'msp_rating/_card.html.twig'] as $template) {
            self::assertEqualsCanonicalizing(self::typesTheLayoutShows(), self::typesShownBy($template, '/for label in (\[[^\]]+\])/'), $template);
        }
    }

    /**
     * @return non-empty-list<string>
     */
    private static function typesTheLayoutShows(): array
    {
        return self::typesShownBy('base.html.twig', '/for label in app\.request\.hasPreviousSession \? (\[[^\]]+\])/');
    }

    /**
     * @return non-empty-list<string>
     */
    private static function typesShownBy(string $template, string $pattern): array
    {
        $source = (string) file_get_contents(__DIR__ . '/../templates/' . $template);

        self::assertSame(1, preg_match($pattern, $source, $list), 'The loop over the flash types is not where this test reads it: ' . $template);
        self::assertGreaterThan(0, preg_match_all('/\'([^\']+)\'/', $list[1], $types));
        self::assertNotEmpty($types[1]);

        return $types[1];
    }

    /**
     * The flashes a file adds: the line and the types it can have - none when the type is chosen at runtime
     *
     * @return list<array{0: int, 1: list<string>}>
     */
    private static function flashTypes(string $path, string $source): array
    {
        $calls = [...self::calls($source, 'addFlash'), ...self::calls($source, 'getFlashBag()->add'), ...self::calls($source, 'getFlashBag()->set')];

        // The bag kept in a variable first
        preg_match_all('/(\$\w+)\s*=\s*[^;=]*getFlashBag\(\);/', $source, $bags);

        foreach (array_unique($bags[1]) as $bag) {
            $calls = [...$calls, ...self::calls($source, $bag . '->add'), ...self::calls($source, $bag . '->set')];
        }

        return array_map(
            static fn (array $call): array => [$call[0], self::typesIn($call[1][0] ?? [], $path, $source)],
            $calls,
        );
    }

    /**
     * The string literals of an argument (every one, so both sides of a ternary and each arm of a match), or the value of
     * the constant it is
     *
     * @param list<PhpToken> $argument
     * @return list<string>
     */
    private static function typesIn(array $argument, string $path, string $source): array
    {
        $literals = [];

        foreach ($argument as $index => $token) {
            // The key in $notice['type'] is no type
            $isKey = ($argument[$index - 1]->text ?? null) === '[' && ($argument[$index + 1]->text ?? null) === ']';

            if ($token->is(T_CONSTANT_ENCAPSED_STRING) && $isKey === false) {
                $literals[] = substr($token->text, 1, -1);
            }
        }

        if ($literals !== [] || count($argument) !== 3 || $argument[1]->is(T_DOUBLE_COLON) === false) {
            return $literals;
        }

        $value = (new ReflectionClassConstant(self::classNamed($argument[0]->text, $path, $source), $argument[2]->text))->getValue();
        self::assertIsString($value);

        return [$value];
    }

    /**
     * @return class-string
     */
    private static function classNamed(string $name, string $path, string $source): string
    {
        $namespace = 'SpeedPuzzling\\Web\\' . str_replace('/', '\\', dirname($path));

        $class = match (true) {
            $name === 'self', $name === 'static' => $namespace . '\\' . basename($path, '.php'),
            preg_match('/^use ([\w\\\\]+\\\\' . preg_quote($name, '/') . ');/m', $source, $import) === 1 => $import[1],
            default => $namespace . '\\' . $name,
        };

        self::assertTrue(class_exists($class), $path . ' names ' . $class);

        return $class;
    }

    /**
     * The calls of a method in a file: the line and the tokens of each argument. $callee is a method name, or a longer end
     * of what stands before the bracket ("getFlashBag()->add").
     *
     * @return list<array{0: int, 1: list<list<PhpToken>>}>
     */
    private static function calls(string $source, string $callee): array
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($source), static fn (PhpToken $token): bool => $token->isIgnorable() === false));
        $wanted = array_values(array_filter(PhpToken::tokenize('<?php ' . $callee), static fn (PhpToken $token): bool => $token->isIgnorable() === false));
        $length = count($wanted);
        $calls = [];

        for ($start = 1, $end = count($tokens) - $length; $start < $end; $start++) {
            for ($offset = 0; $offset < $length; $offset++) {
                if ($tokens[$start + $offset]->text !== $wanted[$offset]->text) {
                    continue 2;
                }
            }

            // Its own declaration is no call
            if ($tokens[$start + $length]->text !== '(' || $tokens[$start - 1]->is(T_FUNCTION)) {
                continue;
            }

            $arguments = [[]];
            $depth = 0;

            for ($position = $start + $length + 1; $position < count($tokens); $position++) {
                $token = $tokens[$position];

                if ($depth === 0 && $token->text === ')') {
                    break;
                }

                if ($depth === 0 && $token->text === ',') {
                    $arguments[] = [];

                    continue;
                }

                $depth += match ($token->text) {
                    '(', '[', '{' => 1,
                    ')', ']', '}' => -1,
                    default => 0,
                };
                $arguments[array_key_last($arguments)][] = $token;
            }

            $calls[] = [$tokens[$start]->line, $arguments];
        }

        return $calls;
    }
}
