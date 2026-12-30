<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RoundBadgeColor;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A round's colour is a dot before its name, on the event's pages and the organisers'. The round form asks only for the
 * colour, previews the name with its dot and explains it; a text colour is still picked for the displays (RoundBadgeColor).
 */
final class CompetitionRoundBadgeTest extends WebTestCase
{
    public function testAddFormExplainsTheColourAndPreviewsTheBadgeWithoutATextColourField(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/add-event-round/' . CompetitionFixture::COMPETITION_UNAPPROVED);
        $this->assertResponseIsSuccessful();

        self::assertCount(0, $crawler->filter('[name="competition_round_form[badgeTextColor]"]'));
        self::assertSame('', (string) $crawler->filter('input[name="competition_round_form[badgeBackgroundColor]"]')->attr('value'));
        self::assertStringContainsString(
            'the round gets a colour of its own',
            $crawler->filter('#competition_round_form_badgeBackgroundColor_help')->text(),
        );

        $form = $crawler->filter('form[data-controller~="round-badge-preview"]');
        self::assertCount(1, $form);
        // The event has no round yet: the new one gets the first palette colour
        self::assertSame(RoundBadgeColor::PALETTE[0], $form->attr('data-round-badge-preview-automatic-color-value'));
        self::assertSame(RoundBadgeColor::ROUND_FORM_DEFAULT, $form->attr('data-round-badge-preview-round-form-default-value'));

        self::assertSame('Round name', $crawler->filter('.ev-round-name > [data-round-badge-preview-target="words"]')->text());
        self::assertSame('background-color: ' . RoundBadgeColor::PALETTE[0] . ';', $crawler->filter('.ev-round-name > .round-dot[data-round-badge-preview-target="dot"]')->attr('style'));
        self::assertNull($crawler->filter('[data-round-badge-preview-target="automaticNote"]')->attr('hidden'));
        self::assertCount(1, $crawler->filter('input[name="competition_round_form[name]"][data-round-badge-preview-target="name"]'));
        self::assertCount(1, $crawler->filter('input[name="competition_round_form[badgeBackgroundColor]"][data-round-badge-preview-target="color"][data-controller="colorpicker"][data-colorpicker-clear-label-value="Automatic color"]'));
    }

    public function testRoundAddedWithoutAColourGetsTheAutomaticOne(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/add-event-round/' . CompetitionFixture::COMPETITION_UNAPPROVED);
        $browser->submitForm('Add round', [
            'competition_round_form[name]' => 'Automatic Round',
            'competition_round_form[minutesLimit]' => '60',
            'competition_round_form[startsAt]' => '24.10.2030 10:00',
        ]);
        $this->assertResponseRedirects();

        $round = $this->roundNamed('Automatic Round');
        self::assertNull($round->badgeBackgroundColor);
        self::assertNull($round->badgeTextColor);

        // The organiser's list shows it: the event's first round, first palette colour
        $crawler = $browser->followRedirect();
        $badge = $this->badgeOf($crawler, 'Automatic Round');
        self::assertSame('background-color: ' . RoundBadgeColor::PALETTE[0] . ';', $badge->filter('.round-dot')->attr('style'));
    }

    public function testRoundAddedWithAColourKeepsItAndTheMatchingTextColour(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/add-event-round/' . CompetitionFixture::COMPETITION_UNAPPROVED);
        $browser->submitForm('Add round', [
            'competition_round_form[name]' => 'Navy Round',
            'competition_round_form[minutesLimit]' => '60',
            'competition_round_form[startsAt]' => '24.10.2030 10:00',
            'competition_round_form[badgeBackgroundColor]' => '#000075',
        ]);
        $this->assertResponseRedirects();

        $round = $this->roundNamed('Navy Round');
        self::assertSame('#000075', $round->badgeBackgroundColor);
        self::assertSame('#ffffff', $round->badgeTextColor);
    }

    public function testEditFormPreviewsTheRoundsBadgeAndSavesWithoutATextColour(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        // Final Round: yellow, the second round of WJPC 2024
        $crawler = $browser->request('GET', '/en/edit-event-round/' . CompetitionRoundFixture::ROUND_WJPC_FINAL);
        $this->assertResponseIsSuccessful();

        self::assertCount(0, $crawler->filter('[name="competition_round_form[badgeTextColor]"]'));
        self::assertSame('#ffc107', $crawler->filter('input[name="competition_round_form[badgeBackgroundColor]"]')->attr('value'));
        self::assertSame(RoundBadgeColor::PALETTE[1], $crawler->filter('form[data-controller~="round-badge-preview"]')->attr('data-round-badge-preview-automatic-color-value'));

        // What the event's page shows: a dot of the colour, then the name
        self::assertSame('Final Round', $crawler->filter('.ev-round-name > [data-round-badge-preview-target="words"]')->text());
        self::assertSame('background-color: #ffc107;', $crawler->filter('.ev-round-name > .round-dot[data-round-badge-preview-target="dot"]')->attr('style'));
        self::assertNotNull($crawler->filter('[data-round-badge-preview-target="automaticNote"]')->attr('hidden'));

        $browser->submitForm('Save changes', ['competition_round_form[badgeBackgroundColor]' => '#800000']);
        $this->assertResponseRedirects();

        $round = $this->roundNamed('Final Round', CompetitionFixture::COMPETITION_WJPC_2024);
        self::assertSame('#800000', $round->badgeBackgroundColor);
        self::assertSame('#ffffff', $round->badgeTextColor);

        // Emptied: back to the automatic colour
        $browser->request('GET', '/en/edit-event-round/' . CompetitionRoundFixture::ROUND_WJPC_FINAL);
        $browser->submitForm('Save changes', ['competition_round_form[badgeBackgroundColor]' => '']);
        $this->assertResponseRedirects();

        $round = $this->roundNamed('Final Round', CompetitionFixture::COMPETITION_WJPC_2024);
        self::assertNull($round->badgeBackgroundColor);
        self::assertNull($round->badgeTextColor);
    }

    public function testSomethingThatIsNoColourIsAFormError(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/edit-event-round/' . CompetitionRoundFixture::ROUND_WJPC_FINAL);
        $browser->submitForm('Save changes', ['competition_round_form[badgeBackgroundColor]' => 'red']);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('body', 'Enter a colour like #1e88e5');
        self::assertSame('#ffc107', $this->roundNamed('Final Round', CompetitionFixture::COMPETITION_WJPC_2024)->badgeBackgroundColor);
    }

    public function testTheOldFormDefaultReadsAsNoColour(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $this->entityManager()->getConnection()->executeStatement(
            "UPDATE competition_round SET badge_background_color = '#fe696a', badge_text_color = '#ffffff' WHERE id = :id",
            ['id' => CompetitionRoundFixture::ROUND_WJPC_FINAL],
        );

        $crawler = $browser->request('GET', '/en/edit-event-round/' . CompetitionRoundFixture::ROUND_WJPC_FINAL);
        $this->assertResponseIsSuccessful();
        self::assertSame('', (string) $crawler->filter('input[name="competition_round_form[badgeBackgroundColor]"]')->attr('value'));
        self::assertStringContainsString('background-color: ' . RoundBadgeColor::PALETTE[1], (string) $crawler->filter('[data-round-badge-preview-target="dot"]')->attr('style'));
        self::assertNull($crawler->filter('[data-round-badge-preview-target="automaticNote"]')->attr('hidden'));

        $browser->submitForm('Save changes');
        $this->assertResponseRedirects();

        $round = $this->roundNamed('Final Round', CompetitionFixture::COMPETITION_WJPC_2024);
        self::assertNull($round->badgeBackgroundColor);
        self::assertNull($round->badgeTextColor);
    }

    public function testRoundListShowsTheRoundsColourAndEveryCategory(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/manage-event-rounds/' . CompetitionFixture::COMPETITION_WJPC_2024);
        $this->assertResponseIsSuccessful();

        // The dot of the event's page, then dark words
        self::assertSame('background-color: #007bff;', $this->badgeOf($crawler, 'Qualification Round')->filter('.round-dot')->attr('style'));
        self::assertCount(0, $crawler->filter('.mng-round-name'));

        // Solo rounds say so too, like pair and team rounds
        $categories = $crawler->filter('[data-round-category]')->each(static fn (Crawler $node): string => $node->text());
        self::assertSame(['Solo', 'Solo'], $categories);
    }

    public function testAPageAboutOneRoundHasTheDotAndTheFrozenPagesTheirSquare(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $round = OfficialResultsFixture::ROUND_GROUP_A;

        foreach (['/en/edit-event-round/' . $round, '/en/round-seating/' . $round] as $page) {
            $crawler = $browser->request('GET', $page);
            $this->assertResponseIsSuccessful();
            self::assertSame('Group A', $crawler->filter('.mng-round-title > .ev-round-name')->text(), $page);
            self::assertCount(1, $crawler->filter('.mng-round-title > .ev-round-name > .round-dot[style^="background-color: #"]'), $page);
            self::assertCount(0, $crawler->filter('.mng-round-name'), $page);
        }

        // Until March 2027 (docs/TODO.md): the Results desk and the pages of online events
        foreach (['/en/manage-round-results/' . $round, '/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/settings'] as $page) {
            $crawler = $browser->request('GET', $page);
            $this->assertResponseIsSuccessful();
            self::assertStringContainsString('<span class="mng-round-name" style="--round-color: #', $crawler->filter('.mng-round-title')->html(), $page);
            self::assertCount(0, $crawler->filter('.ev-round-name'), $page);
        }
    }

    private function badgeOf(Crawler $crawler, string $roundName): Crawler
    {
        $badge = $crawler->filter('[data-round-badge]')->reduce(static fn (Crawler $node): bool => $node->text() === $roundName);
        self::assertCount(1, $badge, $roundName);

        return $badge;
    }

    private function roundNamed(string $name, string $competitionId = CompetitionFixture::COMPETITION_UNAPPROVED): CompetitionRound
    {
        $entityManager = $this->entityManager();
        $entityManager->clear();

        $round = $entityManager->getRepository(CompetitionRound::class)->findOneBy([
            'name' => $name,
            'competition' => $competitionId,
        ]);
        self::assertNotNull($round);

        return $round;
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
