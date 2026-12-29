<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\EmailConfirmation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * A page that waits for the address notices by itself that the e-mail came back or that the link was opened elsewhere
 * (assets/controllers/email_confirmation_controller.js)
 *
 * @phpstan-type Page array{asked: list<int>, visits: list<array{string, array<string, string>}>, afterLeaving: int, errors: list<string>}
 */
final class WatchScriptTest extends TestCase
{
    private const array SCENARIOS = [
        'changed' => ['step' => 'enter_code', 'answers' => ['enter_code', null, 'wrong_address'], 'seconds' => 60],
        'typed' => ['step' => 'enter_code', 'answers' => ['wrong_address'], 'typed' => '123', 'seconds' => 60],
        'unchanged' => ['step' => 'enter_code', 'answers' => ['enter_code'], 'seconds' => 3600],
        'back from the mail app' => ['step' => 'enter_code', 'answers' => ['confirmed'], 'hiddenFor' => 600_000, 'seconds' => 1],
        'left' => ['step' => 'enter_code', 'answers' => ['enter_code'], 'seconds' => 5],
    ];

    /** @var array<string, Page>|null */
    private static null|array $pages = null;

    public function testThePageIsLoadedAgainOnceTheStepChanged(): void
    {
        $page = self::page('changed');

        self::assertSame([2000, 4000, 7000], $page['asked'], 'A refusal comes a second or two after the e-mail left; no answer is asked again');
        self::assertSame([['https://example.test/confirm-email', ['action' => 'replace']]], $page['visits']);
    }

    public function testNothingTypedIsLost(): void
    {
        self::assertNotSame([], self::page('typed')['asked']);
        self::assertSame([], self::page('typed')['visits']);
    }

    public function testItAsksRarelyAndGivesUp(): void
    {
        $page = self::page('unchanged');

        self::assertCount(14, $page['asked']);
        self::assertLessThan(6 * 60 * 1000, max([0, ...$page['asked']]));
        self::assertSame([], $page['visits']);
    }

    public function testComingBackFromTheMailAppAsksAtOnce(): void
    {
        $page = self::page('back from the mail app');

        self::assertSame([600_000], $page['asked'], 'Never while nobody looks');
        self::assertCount(1, $page['visits']);
    }

    public function testAPageThatWasLeftAsksNothing(): void
    {
        self::assertSame(0, self::page('left')['afterLeaving']);
    }

    /**
     * @return Page
     */
    private static function page(string $scenario): array
    {
        if (self::$pages === null) {
            $process = new Process(['node', dirname(__DIR__) . '/email-confirmation-harness.mjs', json_encode(self::SCENARIOS, JSON_THROW_ON_ERROR)]);
            $process->mustRun();
            /** @var array<string, Page> $pages */
            $pages = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::$pages = $pages;
        }

        self::assertSame([], self::$pages[$scenario]['errors']);

        return self::$pages[$scenario];
    }
}
