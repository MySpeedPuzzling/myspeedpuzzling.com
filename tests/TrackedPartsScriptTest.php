<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Value\TrackedParts;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A page that Turbo loads twice keeps its one-time message (assets/tracked_parts.js), with the real Turbo. And the server
 * reads a page's sheets and scripts exactly as Turbo does: a new Turbo with another rule fails here. What the server does
 * with it: PageLoadedAgainSubscriberTest.
 */
final class TrackedPartsScriptTest extends WebTestCase
{
    public function testWithoutUsTheMessageIsLost(): void
    {
        $facts = $this->walk('plain');

        self::assertSame(['title' => 'Dark', 'message' => null, 'reloads' => 1, 'requests' => ['/save']], $facts['formToOtherSheets']);
        self::assertSame(['title' => 'Dark', 'message' => null, 'reloads' => 1, 'requests' => ['/dark']], $facts['linkToOtherSheets']);
    }

    public function testTheMessageIsOnThePageThatIsShown(): void
    {
        self::assertSame([
            'formToOtherSheets' => ['title' => 'Dark', 'message' => 'Saved', 'reloads' => 1, 'requests' => ['/save says']],
            'formToSameSheets' => ['title' => 'Light', 'message' => 'Saved', 'reloads' => 0, 'requests' => ['/save says']],
            'linkToOtherSheets' => ['title' => 'Dark', 'message' => 'Kept', 'reloads' => 1, 'requests' => ['/dark says']],
            // One load more than the page needs, never two
            'linkWithoutMessage' => ['title' => 'Dark', 'message' => null, 'reloads' => 1, 'requests' => ['/dark says']],
            // The page on the screen stays, so a frame says nothing
            'frame' => ['title' => 'Light', 'message' => 'Saved', 'reloads' => 0, 'requests' => ['/window']],
            'crc' => hash('crc32b', 'Příliš 123456789'),
        ], $this->walk('walk'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function heads(): iterable
    {
        $sheet = '<link rel="stylesheet" href="/app.css" data-turbo-track="reload">';

        yield 'nothing' => [''];
        yield 'nothing tracked' => ['<link rel="stylesheet" href="/app.css"><script src="/a.js" data-turbo-track="dynamic"></script>'];
        yield 'one' => [$sheet];
        yield 'the same twice' => [$sheet . $sheet];
        yield 'another order' => ['<script src="/a.js" defer data-turbo-track="reload"></script>' . $sheet];
        yield 'a nonce, an ampersand, letters' => ['<SCRIPT SRC="/a.js?x=1&amp;y=2" nonce="abc" data-name="Příliš &quot;1&quot;" data-turbo-track=reload>let a = 1 && 2 < 3;</SCRIPT>'];
        yield 'without JavaScript' => ['<noscript data-turbo-track="reload">' . $sheet . '</noscript>' . $sheet];
        yield 'in the body' => [$sheet . '</head><body><link rel="stylesheet" href="/late.css" data-turbo-track="reload">'];
    }

    #[DataProvider('heads')]
    public function testTheServerReadsAPageAsTurboDoes(string $head): void
    {
        $this->assertReadsAsTurbo("<!DOCTYPE html><html><head><title>Page</title>{$head}</head><body><p>Text</p></body></html>");
    }

    public function testAlsoARealPage(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/faq');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('head > [data-turbo-track="reload"]');

        $this->assertReadsAsTurbo((string) $browser->getResponse()->getContent());
    }

    private function assertReadsAsTurbo(string $page): void
    {
        $facts = $this->walk('signature', $page);

        self::assertIsString($facts['turbo']);
        self::assertSame(hash('crc32b', $facts['turbo']), $facts['said']);
        self::assertSame($facts['said'], TrackedParts::ofPage($page), 'Turbo has: ' . $facts['turbo']);
    }

    /**
     * @return array<mixed>
     */
    private function walk(string $walk, null|string $page = null): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/tracked-parts-harness.mjs', $walk], input: $page);
        $process->mustRun();
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($facts);

        return $facts;
    }
}
