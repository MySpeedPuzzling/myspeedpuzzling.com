<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Make your own field" in the add form's window (assets/controllers/my_fields_panel_controller.js,
 * docs/features/custom-fields.md), run in jsdom over the server's own HTML: what is typed and not added yet is there
 * again when the form comes back, and only there.
 */
final class MyFieldsPanelScriptTest extends WebTestCase
{
    public function testWhatIsTypedStaysUntilTheFieldIsAdded(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $fieldId = (new CustomFieldsScenario(self::getContainer()))->field(PlayerFixture::PLAYER_REGULAR, 'Quokka ledger');

        $area = $browser->request('GET', '/en/puzzle-add')->filter('[data-testid="own-fields-area"]')->outerHtml();
        $panel = $browser->request('GET', '/en/custom-fields', server: ['HTTP_TURBO_FRAME' => 'my-fields-panel'])->filter('turbo-frame')->outerHtml();
        $edit = $browser->request('GET', '/en/custom-fields/' . $fieldId . '/edit', server: ['HTTP_TURBO_FRAME' => 'my-fields-panel'])->filter('turbo-frame')->outerHtml();

        $facts = $this->facts(['area' => $area, 'panel' => $panel, 'edit' => $edit]);

        $empty = ['name' => '', 'type' => 'text', 'choices' => '', 'results' => true, 'collection' => false];
        $typed = ['name' => 'Mood', 'type' => 'choice', 'choices' => "Good\nBad", 'results' => false, 'collection' => true];

        self::assertSame($empty, $facts['empty']);
        self::assertTrue($facts['closed']);
        self::assertSame($typed, $facts['reopened'], 'After Done or ×');
        self::assertSame($typed, $facts['afterReadyMade'], 'After a ready-made field was added');
        self::assertSame('Quokka ledger', $facts['editing'], '"Edit field" has inputs of the same names and shows its own');
        self::assertSame($typed, $facts['afterEdit'], 'What is typed into "Edit field" is no new field');
        self::assertSame($typed, $facts['refused']);
        self::assertSame($empty, $facts['added'], 'Added: the next one starts empty');
        self::assertTrue($facts['freshToken'], 'The token is always the new form\'s own');
    }

    /**
     * @param array<string, string> $pieces
     *
     * @return array<string, mixed>
     */
    private function facts(array $pieces): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/my-fields-panel-harness.mjs']);
        $process->setInput(json_encode($pieces, JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        /** @var array<string, mixed> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $facts;
    }
}
