<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Stopwatch;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\StartStopwatch;
use SpeedPuzzling\Web\Services\SettingsAutosave;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\StopwatchesToJoin;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The invitation to a shared stopwatch on the pages (docs/features/stopwatch.md "The invitation"): who is invited, the owner, Settings
 */
final class StopwatchInvitationPagesTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;
    use StopwatchesToJoin;

    private const string OWNER = PlayerFixture::PLAYER_REGULAR;
    private const string EVA = PlayerFixture::PLAYER_WITH_STRIPE;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testTheBellAndTheShelfLeadToThePageWithJoin(): void
    {
        $browser = $this->browser('everybody');
        [$id] = $this->stopwatchToJoin(self::OWNER, [$this->code(self::EVA)], PuzzleFixture::PUZZLE_500_02);
        $this->sendInvitations();
        $puzzle = $this->database()->fetchOne('SELECT name FROM puzzle WHERE id = ?', [PuzzleFixture::PUZZLE_500_02]);
        self::assertIsString($puzzle);
        TestingLogin::asPlayer($browser, self::EVA);

        $line = $browser->request('GET', '/en/notifications')->filter('[data-testid="stopwatch-invitation-notification"]');
        self::assertSame('/en/stopwatch/' . $id, $line->filter('[data-row-link-target="link"]')->attr('href'));
        self::assertStringContainsString($puzzle, $line->text());

        $row = $browser->request('GET', '/en/stopwatch')->filter('.stopwatch-shelf [data-testid="stopwatch-invitation"]');
        self::assertSame('/en/stopwatch/' . $id, $row->filter('a')->attr('href'));
        self::assertStringContainsString($puzzle, $row->text());
        self::assertStringContainsString('Prepared', $row->text());
        self::assertNull($row->attr('data-stopwatch-shelf-id'), 'no clock of the reader, so none for the script');
        self::assertCount(1, $browser->request('GET', '/en/stopwatch/' . $id)->filter('[data-testid="stopwatch-join"]'));

        // Running, and the Stopwatch tab still does not take it for the reader's own
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new StartStopwatch(Uuid::fromString($id), PlayerFixture::PLAYER_REGULAR_USER_ID, null, 60_000));
        $row = $browser->request('GET', '/en/stopwatch')->filter('[data-testid="stopwatch-invitation"]');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Running', $row->text());
    }

    /**
     * Told or not, and whatever kept the message back: the owner reads the same
     */
    public function testTheOwnerNeverLearnsWhyNobodyWasTold(): void
    {
        $browser = $this->browser('everybody');
        $silent = [
            'told' => null,
            'switched off' => 'UPDATE player SET allow_stopwatch_invitations = false WHERE id = :eva AND :owner <> :eva',
            // Alone: with the switch still off it would prove nothing
            'blocked' => "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES ('018d0000-0000-0000-0000-00000000f001', :eva, :owner, '2026-01-01', 'self')",
        ];
        $seen = [];

        foreach ($silent as $case => $statement) {
            $this->database()->executeStatement('UPDATE player SET allow_stopwatch_invitations = true WHERE id = ?', [self::EVA]);

            if ($statement !== null) {
                $this->database()->executeStatement($statement, ['eva' => self::EVA, 'owner' => self::OWNER]);
            }

            [$id] = $this->stopwatchToJoin(self::OWNER, [$this->code(self::EVA)]);
            $this->sendInvitations();
            self::assertSame($statement === null, $this->database()->fetchOne('SELECT invited_at FROM stopwatch_person WHERE stopwatch_id = ?', [$id]) !== null, $case);
            TestingLogin::asPlayer($browser, self::OWNER);
            $pages = '';

            foreach (['/en/stopwatch/' . $id => '.stopwatch-page', '/en/stopwatch-people/' . $id => 'main'] as $address => $part) {
                $pages .= $browser->request('GET', $address)->filter($part)->html();
                self::assertResponseIsSuccessful();
            }

            $pages .= $this->othersOnTheirPace($browser, $id);
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new StartStopwatch(Uuid::fromString($id), PlayerFixture::PLAYER_REGULAR_USER_ID, null, 60_000));
            $pages .= $this->othersOnTheirPace($browser, $id);

            // What differs between two stopwatches: their ids, the code, the tokens, the mark made of the ids
            $pages = (string) preg_replace(['/<svg.*?<\/svg>/s', '~/s/[0-9a-f]{32}~', '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f-]{22}/', '/name="_token" value="[^"]*"/', '/data-stopwatch-shelf-[^ >]*/', '/data-mark="[0-9a-f]{32}"/'], '', $pages);
            self::assertStringNotContainsString($id, $pages);
            $seen[$case] = $pages;
            $this->database()->executeStatement('DELETE FROM stopwatch WHERE id = ?', [$id]);
        }

        self::assertStringContainsString('has not joined yet', $seen['told']);
        self::assertStringContainsString('no phone', $seen['told']);
        self::assertSame($seen['told'], $seen['switched off']);
        self::assertSame($seen['told'], $seen['blocked']);
    }

    public function testTheSwitchStandsInPrivacyAndOnlyWhereTheFeatureIsThere(): void
    {
        $browser = $this->browser('nobody');
        TestingLogin::asPlayer($browser, self::EVA);
        self::assertCount(0, $browser->request('GET', '/en/settings/privacy')->filter('#stopwatch-invitations'));

        $browser = $this->browser('everybody');
        TestingLogin::asPlayer($browser, self::EVA);
        $page = $browser->request('GET', '/en/settings/privacy');
        self::assertCount(1, $page->filter('[aria-labelledby="privacy-contact"] input[name="messaging_settings_form[allowStopwatchInvitations]"][checked]'));
        $token = $page->filter('input[name="messaging_settings_form[_token]"]')->attr('value');
        $script = ['HTTP_' . strtoupper(str_replace('-', '_', SettingsAutosave::HEADER)) => '1', 'HTTP_ORIGIN' => 'http://localhost'];

        // A page that was open before the switch came: it sends the other one and knows nothing of this
        $browser->request('POST', '/en/settings/privacy', ['messaging_settings_form' => ['_token' => $token], 'changed' => ['messaging_settings_form[allowDirectMessages]']], server: $script);
        self::assertResponseIsSuccessful();
        self::assertSame([false, true], $this->switches());

        $browser->request('POST', '/en/settings/privacy', ['messaging_settings_form' => ['_token' => $token, 'allowDirectMessages' => '1'], 'changed' => ['messaging_settings_form[allowStopwatchInvitations]']], server: $script);
        self::assertResponseIsSuccessful();
        self::assertSame([false, false], $this->switches());
        self::assertStringContainsString('They can still add you to their list', $browser->request('GET', '/en/settings/privacy')->filter('#stopwatch-invitations')->text());
    }

    /**
     * @return array{bool, bool} messages from others, invitations
     */
    private function switches(): array
    {
        $row = $this->database()->fetchAssociative('SELECT allow_direct_messages, allow_stopwatch_invitations FROM player WHERE id = ?', [self::EVA]);
        self::assertIsArray($row);

        return [(bool) $row['allow_direct_messages'], (bool) $row['allow_stopwatch_invitations']];
    }

    private function browser(string $switch): KernelBrowser
    {
        self::ensureKernelShutdown();
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', $switch);
        $browser = self::createClient();
        $browser->disableReboot();

        return $browser;
    }

    private function code(string $playerId): string
    {
        $code = $this->database()->fetchOne('SELECT code FROM player WHERE id = ?', [$playerId]);
        self::assertIsString($code);

        return '#' . $code;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
