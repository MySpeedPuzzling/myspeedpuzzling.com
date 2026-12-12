<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "When an event starts" (docs/features/hidden-results.md §4): the round list comes as the "Competition / event"
 * picker's cards - the event's name, its place, the round's start - grouped under the event, with the old `events`
 * shape kept for a page still running the select-only script. Organiser-typed names arrive escaped (the picker renders
 * the card as HTML).
 */
final class HiddenUntilRoundsEndpointTest extends WebTestCase
{
    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testRoundsComeAsTheEventPickersCardsGroupedUnderTheirEvent(): void
    {
        $answer = $this->rounds();
        $option = $this->option($answer, CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);

        self::assertSame(CompetitionFixture::COMPETITION_WJPC_2024, $option['optgroup']);
        self::assertStringContainsString('competition-option', $option['text']);
        self::assertStringContainsString('Qualification Round', $option['text']);
        self::assertStringContainsString($this->competitionName(), $option['text']);
        self::assertStringStartsWith($this->competitionName() . ' – Qualification Round · ', $option['label']);
        self::assertStringContainsString('Qualification Round', $option['keywords']);

        $groups = array_column($answer['optgroups'], 'label', 'value');
        self::assertSame($this->competitionName(), $groups[CompetitionFixture::COMPETITION_WJPC_2024] ?? null);

        // The select-only script's shape is still there
        $event = array_values(array_filter($answer['events'], fn (array $event): bool => $event['name'] === $this->competitionName()))[0] ?? null;
        self::assertNotNull($event);
        self::assertContains(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, array_column($event['rounds'], 'id'));
    }

    public function testOrganiserTypedNamesArriveEscaped(): void
    {
        $this->db()->executeStatement(
            "UPDATE competition SET name = '<img src=x onerror=alert(1)>', location = '<b>Hall</b>' WHERE id = :id",
            ['id' => CompetitionFixture::COMPETITION_WJPC_2024],
        );
        $this->db()->executeStatement(
            "UPDATE competition_round SET name = '<script>x</script>' WHERE id = :id",
            ['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION],
        );

        $option = $this->option($this->rounds(), CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);

        self::assertStringNotContainsString('<img src=x', $option['text']);
        self::assertStringNotContainsString('<script>', $option['text']);
        self::assertStringNotContainsString('<b>Hall', $option['text']);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $option['text']);
        self::assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $option['text']);
        // The plain words are plain - the script escapes them when it shows them
        self::assertStringStartsWith('<img src=x onerror=alert(1)> – <script>x</script> · ', $option['label']);
    }

    /**
     * @return array{events: list<array{name: string, rounds: list<array{id: string}>}>, options: list<array{value: string, text: string, label: string, keywords: string, optgroup: string}>, optgroups: list<array{value: string, label: string}>}
     */
    private function rounds(): array
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', '/en/hidden-until-rounds.json');

        self::assertResponseIsSuccessful();

        /** @var array{events: list<array{name: string, rounds: list<array{id: string}>}>, options: list<array{value: string, text: string, label: string, keywords: string, optgroup: string}>, optgroups: list<array{value: string, label: string}>} $answer */
        $answer = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $answer;
    }

    /**
     * @param array{options: list<array{value: string, text: string, label: string, keywords: string, optgroup: string}>, ...} $answer
     * @return array{value: string, text: string, label: string, keywords: string, optgroup: string}
     */
    private function option(array $answer, string $roundId): array
    {
        foreach ($answer['options'] as $option) {
            if ($option['value'] === $roundId) {
                return $option;
            }
        }

        self::fail('Round ' . $roundId . ' is not in the list');
    }

    private function competitionName(): string
    {
        $name = $this->db()->fetchOne('SELECT name FROM competition WHERE id = :id', ['id' => CompetitionFixture::COMPETITION_WJPC_2024]);
        self::assertIsString($name);

        return $name;
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
