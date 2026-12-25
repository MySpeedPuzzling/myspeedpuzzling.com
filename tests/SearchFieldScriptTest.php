<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The × in the search of a list (templates/filters/_search.html.twig, assets/controllers/search_field_controller.js), run in
 * jsdom over the pages' own HTML: a Live field is emptied where it stands, a search that is the page's address is sent again.
 */
final class SearchFieldScriptTest extends WebTestCase
{
    public function testTheCrossEmptiesALiveFieldAndStaysInItWhileAFormOfThePageIsSent(): void
    {
        $browser = self::createClient();
        $community = $browser->request('GET', '/en/puzzlers?search=Sarah')->filter('.players-search-form')->outerHtml();

        [$live, $address, $added] = $this->press([
            $community,
            // The same field without the component: only the form can bring the list back
            str_replace('data-model=', 'data-was-model=', $community),
            // A field that a Live Component adds to the page to be typed into at once
            str_replace('data-model=', 'autofocus data-model=', $community),
        ]);

        self::assertSame(['before' => 'Sarah', 'startsInField' => false, 'value' => '', 'heard' => [''], 'sent' => 0, 'inField' => true], $live);
        self::assertSame(['before' => 'Sarah', 'startsInField' => false, 'value' => '', 'heard' => [''], 'sent' => 1, 'inField' => false], $address);
        self::assertTrue($added['startsInField']);
    }

    /**
     * @param list<string> $pieces
     *
     * @return list<array<string, mixed>>
     */
    private function press(array $pieces): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/search-field-harness.mjs']);
        $process->setInput(json_encode($pieces, JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        /** @var list<array<string, mixed>> $answers */
        $answers = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $answers;
    }
}
