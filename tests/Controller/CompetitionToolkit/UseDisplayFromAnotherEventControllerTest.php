<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\CompetitionToolkit;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Entity\CompetitionDisplay;
use SpeedPuzzling\Web\Query\GetCompetitionDisplays;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\CreatesCompetitionDisplays;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Use a display from another event" beside "New display": Riverbend's team takes a display of one of its dates to another.
 */
final class UseDisplayFromAnotherEventControllerTest extends WebTestCase
{
    use CreatesCompetitionDisplays;

    private const string HERE = OrganizationFixture::EDITION_LANTERN_2;
    private const string LIST = '/en/manage-displays/' . self::HERE;
    private const string HUB = '/en/manage-event-toolkit/' . self::HERE;

    public function testACopyOpensInItsEditorWithWhatToCheck(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_WITH_FAVORITES);

        // Nothing to offer, nothing on the page
        self::assertCount(0, $browser->request('GET', self::LIST)->filter('[data-displays-from-events]'));

        $token = self::createDisplay(OrganizationFixture::EDITION_LANTERN_1, [
            ['type' => 'text', 'props' => ['text' => 'Round 1 <b>& more</b>']],
            ['type' => 'leaderboard', 'props' => ['source' => 'live']],
        ]);

        $page = $browser->request('GET', self::LIST);
        $box = $page->filter('[data-displays-from-events]');
        self::assertStringContainsString('Use a display from another event', $page->filter('[data-displays-from-events-toggle]')->text());
        self::assertStringContainsString('Lantern Night One', $box->text());
        self::assertStringContainsString('Show results before they are published here too', $box->text());
        self::assertCount(0, $box->filter('input[name="live"][checked]'));
        // The light page and the editor differ in a tracked style sheet: with Turbo the notice would be lost in a reload
        self::assertCount(1, $box->filter('form[data-turbo="false"]'));
        // The other event's link is nowhere on the page
        self::assertStringNotContainsString($token, (string) $browser->getResponse()->getContent());
        // The toolkit's own card has it too
        self::assertCount(1, $browser->request('GET', self::HUB)->filter('[data-toolkit-card="displays"] [data-displays-from-events]'));

        $form = $page->filter('[data-display-from-event] form')->form();
        $browser->submit($form);

        $displays = self::getContainer()->get(GetCompetitionDisplays::class)->ofCompetition(self::HERE);
        self::assertCount(1, $displays);
        self::assertResponseRedirects('/en/display-editor/' . $displays[0]->id, 303);

        $browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-flash="stays"] p', 'Display added. Please check the text typed for the other event: “Round 1 <b>& more</b>”. It shows results once they are published.');

        // The event got full meanwhile
        for ($i = count($displays); $i < CompetitionDisplay::MAX_PER_COMPETITION; $i++) {
            self::createDisplay(self::HERE);
        }

        $browser->request('POST', $form->getUri(), ['copy' => '018d0042-aaaa-7000-8000-000000000001'] + $form->getPhpValues());
        self::assertResponseRedirects(self::LIST, 303);
        $page = $browser->followRedirect();
        self::assertSelectorTextContains('[data-flash="danger"]', 'An event can have at most 20 displays.');
        self::assertCount(0, $page->filter('[data-displays-from-events]'));
    }

    public function testBothEventsHaveToBeTheOrganisersOwn(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_WITH_FAVORITES);
        self::createDisplay(OrganizationFixture::EDITION_LANTERN_1);
        // The draft night belongs to somebody of the same organization, not to its team
        $notTheirs = $this->displayId(self::createDisplay(OrganizationFixture::COMPETITION_DRAFT_NIGHT));

        $form = $browser->request('GET', self::LIST)->filter('[data-display-from-event] form')->form();
        $values = $form->getPhpValues();

        $browser->request('POST', $form->getUri(), ['display' => $notTheirs] + $values);
        self::assertResponseStatusCodeSame(403);

        $browser->request('POST', str_replace(self::HERE, OrganizationFixture::COMPETITION_DRAFT_NIGHT, $form->getUri()), $values);
        self::assertResponseStatusCodeSame(403);

        $browser->request('POST', $form->getUri(), ['_token' => 'wrong'] + $values);
        self::assertResponseStatusCodeSame(403);

        $browser->request('POST', $form->getUri(), ['copy' => 'nonsense'] + $values);
        self::assertResponseStatusCodeSame(404);

        self::assertSame([], self::getContainer()->get(GetCompetitionDisplays::class)->ofCompetition(self::HERE));
    }

    private function displayId(string $token): string
    {
        $id = self::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM competition_display WHERE token = :token', ['token' => $token]);
        self::assertIsString($id);

        return $id;
    }

    private function browser(string $player): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $player);

        return $browser;
    }
}
