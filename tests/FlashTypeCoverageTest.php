<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use SpeedPuzzling\Web\Twig\FlashMessageTwigExtension;
use Symfony\Component\Finder\Finder;
use Twig\TwigFunction;

/**
 * A flash of a type nobody renders is a message nobody reads: "player not found" was added as 'primary' and a refused
 * merge as 'error', and neither was ever shown. A type written as a plain string where the flash is added is one that
 * base.html.twig shows, or a named flash another page reads on purpose. A type chosen at runtime (a variable, a ternary,
 * a match, a constant) is not covered here.
 */
final class FlashTypeCoverageTest extends TestCase
{
    /** Read by their name, never shown as a message */
    private const array NAMED = ['pat_created'];

    public function testAFlashWrittenWithALiteralTypeIsShown(): void
    {
        $layout = (string) file_get_contents(__DIR__ . '/../templates/base.html.twig');
        self::assertSame(1, preg_match('/for label, messages in [^\[%]*\[([^\]]+)\]/', $layout, $list), 'The types base.html.twig shows are not where this test reads them.');
        preg_match_all("/'([^']+)'/", $list[1], $shown);

        $calls = 0;
        $unseen = [];

        foreach (Finder::create()->files()->in(__DIR__ . '/../src')->name('*.php')->sortByName() as $file) {
            preg_match_all("/(?:addFlash|getFlashBag\(\)->add)\(\s*'([^']+)'\s*,/", $file->getContents(), $types);
            $calls += count($types[1]);

            foreach (array_diff($types[1], $shown[1], self::NAMED) as $type) {
                $unseen[] = $file->getRelativePathname() . ': ' . $type;
            }
        }

        self::assertGreaterThan(0, $calls, 'No flash found - does this test still read them?');
        self::assertSame([], $unseen, 'No page shows a flash of these types - use one of: ' . implode(', ', $shown[1]));
    }

    #[DataProvider('messages')]
    public function testSomethingShortThatIsDoneFloatsAndTheRestIsRead(bool $floats, string $type, string $message): void
    {
        $function = array_find(new FlashMessageTwigExtension()->getFunctions(), static fn (TwigFunction $function): bool => $function->getName() === 'flash_floats');
        $callable = $function?->getCallable();
        self::assertIsCallable($callable);

        self::assertSame($floats, $callable($type, $message));
    }

    /**
     * @return iterable<string, array{bool, string, string}>
     */
    public static function messages(): iterable
    {
        yield 'saved' => [true, 'success', 'Saved.'];
        yield 'nothing happened' => [true, 'info', 'Nothing was changed.'];
        yield 'as long as it may be' => [true, 'success', str_repeat('a', 120)];
        yield 'long' => [false, 'success', str_repeat('a', 121)];
        yield 'long in Japanese' => [false, 'success', str_repeat('保', 61)];
        yield 'several lines' => [false, 'success', "Saved.\nOne photo is missing."];
        yield 'trouble' => [false, 'danger', 'The page expired - please try again.'];
        yield 'a refusal' => [false, 'warning', 'Tick at least one result.'];
        yield 'money, the account' => [false, 'stays', 'Your membership is now active!'];
        yield 'somebody else\'s turn' => [false, 'waiting', 'Sent. Nothing changes until they confirm.'];
    }

    public function testThePagesThatKeepTheOldLookExist(): void
    {
        $routes = new ReflectionClassConstant(FlashMessageTwigExtension::class, 'OLD_LOOK_ROUTES')->getValue();
        self::assertIsArray($routes);
        // Used live during a round, filmed or on a big screen: nothing floats there
        foreach (['compete_page', 'online_stage', 'online_studio', 'online_control_room', 'online_watch', 'online_timelapse_watch', 'online_venue_attendance', 'round_stopwatch', 'manage_round_stopwatch', 'competition_display_control'] as $route) {
            self::assertContains($route, $routes);
        }

        $source = '';

        foreach (Finder::create()->files()->in(__DIR__ . '/../src/Controller')->name('*.php') as $file) {
            $source .= $file->getContents();
        }

        foreach ($routes as $route) {
            self::assertIsString($route);
            self::assertStringContainsString("name: '" . $route . "'", $source);
        }
    }
}
