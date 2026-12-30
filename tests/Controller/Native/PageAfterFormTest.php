<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Services\Native\NativePathConfiguration;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\Platform;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;

/**
 * A form that leads on to another page (docs/features/mobile-apps/native-chrome.md "Back after a form that leads on"): in the
 * apps Back does not show the sent form again. The website leads where it always did. The suite's clock: 2026-10-14 12:00 UTC.
 */
final class PageAfterFormTest extends WebTestCase
{
    private const string ME = PlayerFixture::PLAYER_WITH_STRIPE;

    private const string HIDDEN_ON_PROFILE = '/en/player-profile/' . self::ME . '?added=1#hidden-results';

    /**
     * Path rules reach every installed app at once. So every address of the three pages, in every language, with all the
     * properties it gets: a later rule that takes one of them in shows here
     *
     * @param array<string, string> $ofPlatform
     */
    #[TestWith([Platform::Ios, []])]
    #[TestWith([Platform::Android, ['uri' => 'hotwire://fragment/web']])]
    public function testWhatTheAppsAreToldAboutEveryAddressOfThesePages(Platform $platform, array $ofPlatform): void
    {
        self::bootKernel();
        $rules = self::getContainer()->get(NativePathConfiguration::class)->for($platform)['rules'];
        $router = self::getContainer()->get(RouterInterface::class);

        $page = ['context' => 'default', 'pull_to_refresh_enabled' => true, ...$ofPlatform];
        $plain = ['query_string_presentation' => 'replace'];
        $marked = [...$plain, 'form_result' => true];

        $byQuery = [
            '' => $plain,
            '?added=1' => $marked,
            '?sort=name&added=1' => $marked,
            '?added=1&page=2' => $marked,
            '?added=10' => [],
            '?q=lantern' => [],
            '?search=added' => [],
            '?brand=018d0002-0000-0000-0000-000000000001&pieces=500' => [],
            '?sort=name' => [],
            '?page=2' => [],
            '?year=2026' => [],
        ];

        // NativePathConfiguration::FORM_LEADS_TO_ROUTES
        $pages = ['player_profile' => ['playerId' => self::ME], 'collection_detail' => ['collectionId' => CollectionFixture::COLLECTION_PUBLIC], 'system_collection_detail' => ['playerId' => self::ME]];
        $checked = 0;

        foreach ($pages as $route => $parameters) {
            foreach (['cs', 'en', 'de', 'fr', 'es', 'ja'] as $locale) {
                $encoded = $router->generate($route, ['_locale' => $locale, ...$parameters]);

                // Android asks with the address decoded, the iPhone with it encoded
                foreach (array_unique([$encoded, rawurldecode($encoded)]) as $path) {
                    foreach ($byQuery as $query => $properties) {
                        // The tab a link from outside opens in
                        $expected = [...$page, ...$properties, ...($route === 'player_profile' ? ['tab' => 'community'] : [])];
                        ksort($expected);
                        self::assertSame($expected, $this->propertiesOf($rules, $path . $query), $path . $query);
                        ++$checked;
                    }
                }

                // Not the pages under them
                self::assertArrayNotHasKey('query_string_presentation', $this->propertiesOf($rules, $encoded . '/anything?added=1'), $encoded);
            }
        }

        self::assertSame(3 * 7 * count($byQuery), $checked, 'six languages, the Japanese one written in two ways');
    }

    /**
     * @param array<string, mixed> $extra
     */
    #[TestWith(['a result', []])]
    #[TestWith(['a pair', ['group_players' => ['Grandma Mary']]])]
    public function testAHiddenResultLeadsToTheProfileAndAnotherOneToItsPage(string $what, array $extra): void
    {
        foreach ($this->devices() as $device => $agent) {
            $browser = $this->signedIn($agent);
            $crawler = $browser->request('GET', '/en/puzzle-add');
            // Another time on each device, or the form asks whether it is the same result
            $hidden = [...$this->submission($crawler, minutes: ['web' => 31, 'ios' => 36, 'android' => 41][$device]), ...$extra, 'hidden_until' => ['on' => '1', 'mode' => 'time', 'at' => '2026-10-16T10:00', 'timezone' => 'Europe/Prague']];
            $leadsTo = $device === 'web' ? '/en/my-profile#hidden-results' : self::HIDDEN_ON_PROFILE;

            $browser->request('POST', '/en/puzzle-add', $hidden);
            self::assertResponseRedirects($leadsTo, message: $device . ': ' . $what);
            self::assertSame(1 + count($extra), self::getContainer()->get(Connection::class)->fetchOne("SELECT 1 + jsonb_array_length(COALESCE(payload -> 'group_players', '[]'::jsonb)) FROM hidden_result WHERE id = :id", ['id' => $hidden['time_id']]), $what);

            $browser->request('POST', '/en/puzzle-add', $hidden);
            self::assertResponseRedirects($leadsTo, message: $device . ': the same form sent twice');

            $crawler = $browser->request('GET', '/en/puzzle-add');
            $shown = $this->submission($crawler, minutes: ['web' => 46, 'ios' => 51, 'android' => 56][$device]);
            $browser->request('POST', '/en/puzzle-add', [...$shown, ...$extra]);
            self::assertResponseRedirects('/en/time-added/' . $shown['time_id'], message: $device . ': not hidden');

            self::ensureKernelShutdown();
        }
    }

    /**
     * "Show now" right after saving: another address would be another screen for the app, white until the page is there
     */
    public function testAnActionOnTheMarkedProfileStaysOnItsAddress(): void
    {
        foreach ($this->devices() as $device => $agent) {
            foreach (['show-now', 'delete', 'not-first-try'] as $at => $action) {
                $browser = $this->signedIn($agent);
                $form = [
                    ...$this->submission($browser->request('GET', '/en/puzzle-add'), minutes: ['web' => 31, 'ios' => 36, 'android' => 41][$device] + $at),
                    'hidden_until' => ['on' => '1', 'mode' => 'time', 'at' => '2026-10-16T10:00', 'timezone' => 'Europe/Prague'],
                ];
                $browser->request('POST', '/en/puzzle-add', $form);
                $id = $form['time_id'];

                if ($action === 'not-first-try') {
                    self::getContainer()->get(Connection::class)->executeStatement("UPDATE hidden_result SET status = 'needs_attention', failure = 'first_try_taken' WHERE id = :id", ['id' => $id]);
                }

                foreach ([self::HIDDEN_ON_PROFILE => $device === 'web' ? '/en/my-profile#hidden-results' : self::HIDDEN_ON_PROFILE, '/en/player-profile/' . self::ME => '/en/my-profile#hidden-results'] as $opened => $leadsTo) {
                    $sent = $browser->request('GET', $opened)->filter('form[action="/en/hidden-results/' . $id . '/' . $action . '"]');
                    self::assertCount(1, $sent, $device . ': ' . $action . ' on ' . $opened);
                    // Refused, so that the same result is there for the second page
                    $browser->request('POST', (string) $sent->attr('action'), [...$sent->form()->getPhpValues(), '_token' => 'wrong'], server: ['HTTP_ORIGIN' => 'http://localhost']);
                    self::assertResponseRedirects($leadsTo, 303, $device . ': ' . $action . ' on ' . $opened);
                }

                self::ensureKernelShutdown();
            }
        }
    }

    #[TestWith(['__system_collection__', '/en/puzzle-collection/' . self::ME])]
    #[TestWith([CollectionFixture::COLLECTION_STRIPE_TREFL, '/en/collection/' . CollectionFixture::COLLECTION_STRIPE_TREFL])]
    #[TestWith(['Puzzles from the attic', null])]
    public function testAPuzzleAddedToACollectionLeadsToIt(string $collection, null|string $page): void
    {
        foreach ($this->devices() as $device => $agent) {
            $browser = $this->signedIn($agent);
            $form = $this->submission($browser->request('GET', '/en/puzzle-add?mode=collection'));
            $form['puzzle_add_form'] = [...$form['puzzle_add_form'], 'mode' => 'collection', 'collection' => $collection . ($page === null ? ' ' . $device : ''), 'collectionVisibility' => 'private'];

            $browser->request('POST', '/en/puzzle-add', $form);
            self::assertResponseRedirects(message: $device);
            $leadsTo = (string) $browser->getResponse()->headers->get('Location');
            self::assertSame($device !== 'web', str_ends_with($leadsTo, '?added=1'), $device . ': ' . $leadsTo);
            self::assertTrue(str_starts_with($leadsTo, $page ?? '/en/collection/'), $device . ': ' . $leadsTo);

            if ($device === 'web') {
                self::assertStringNotContainsString('?', $leadsTo);
            } else {
                $this->assertThePageKeepsTheMarkToItself($browser, $leadsTo, 'Puzzle added to');
            }

            self::ensureKernelShutdown();
        }
    }

    public function testTheProfileKeepsTheMarkToItself(): void
    {
        $browser = $this->signedIn(NativeChromeTest::ios());
        $form = [...$this->submission($browser->request('GET', '/en/puzzle-add')), 'hidden_until' => ['on' => '1', 'mode' => 'time', 'at' => '2026-10-16T10:00', 'timezone' => 'Europe/Prague']];
        $browser->request('POST', '/en/puzzle-add', $form);

        $this->assertThePageKeepsTheMarkToItself($browser, (string) $browser->getResponse()->headers->get('Location'), 'Saved');
        self::assertSelectorExists('#hidden-results [data-hidden-result-id="' . $form['time_id'] . '"]');
    }

    /**
     * The apps go one page back. The empty answer in between leaves the message for the page that is loaded then
     */
    public function testFinishYourProfileGoesBackToWhereItWasOpened(): void
    {
        foreach ($this->devices() as $device => $agent) {
            $browser = $this->signedIn($agent);
            $crawler = $browser->request('GET', '/en/finish-profile');
            $back = $device === 'web' ? '/en/hub' : '/recede_historical_location';

            self::assertSame('/en/finish-profile', $crawler->filter('main form[method="post"]')->attr('action'), $device);
            self::assertSame($back, $crawler->filter('.form-end-cancel')->attr('href'), $device);
            self::assertCount(0, $crawler->filter('main form[data-turbo-action], .form-end-cancel[data-turbo-action]'), $device);

            $browser->submit($crawler->selectButton('Save')->form());
            self::assertResponseRedirects($back, message: $device);
            $page = $browser->followRedirect();

            if ($device !== 'web') {
                self::assertSame('', trim($page->filter('body')->text()), $device);
                $page = $browser->request('GET', '/en/hub');
            }

            self::assertSame(1, $this->saying($page, 'Profile changes saved!'), $device);
            self::assertSame(0, $this->saying($browser->request('GET', '/en/hub'), 'Profile changes saved!'), $device . ': said once');

            self::ensureKernelShutdown();
        }
    }

    /**
     * After signing up the page before has the choices of a new player: Home takes the place of the form
     */
    public function testFinishYourProfileLeadsHomeAfterSigningUp(): void
    {
        foreach ($this->devices() as $device => $agent) {
            $browser = $this->signedIn($agent);
            $link = $browser->request('GET', '/welcome')->filter('a.onboarding-choice[href^="/en/finish-profile"]')->attr('href');
            self::assertSame($device === 'web' ? '/en/finish-profile' : '/en/finish-profile?from=welcome', $link);

            $crawler = $browser->request('GET', $link);
            $replaced = $device === 'web' ? null : 'replace';
            self::assertSame($link, $crawler->filter('main form[method="post"]')->attr('action'), $device . ': kept through a refused form');
            self::assertSame($replaced, $crawler->filter('main form[method="post"]')->attr('data-turbo-action'), $device);
            self::assertSame('/en/hub', $crawler->filter('.form-end-cancel')->attr('href'), $device);
            self::assertSame($replaced, $crawler->filter('.form-end-cancel')->attr('data-turbo-action'), $device);

            $browser->submit($crawler->selectButton('Save')->form());
            self::assertResponseRedirects('/en/hub', message: $device);

            self::ensureKernelShutdown();
        }
    }

    public function testTheFirstMessageIsReplacedByItsConversation(): void
    {
        foreach ($this->devices() as $device => $agent) {
            $browser = $this->signedIn($agent, PlayerFixture::PLAYER_ADMIN);
            $form = $browser->request('GET', '/en/messages/new/' . self::ME)->filter('main form[method="post"]');
            self::assertCount(1, $form, $device);
            self::assertSame($device === 'web' ? null : 'replace', $form->attr('data-turbo-action'), $device);

            // They talk already: no form, the conversation itself
            $browser->request('GET', '/en/messages/new/' . PlayerFixture::PLAYER_REGULAR);
            self::assertResponseRedirects('/en/messages/' . ConversationFixture::CONVERSATION_ACCEPTED, message: $device);

            self::ensureKernelShutdown();
        }
    }

    private function assertThePageKeepsTheMarkToItself(KernelBrowser $browser, string $address, string $message): void
    {
        $page = $browser->request('GET', $address);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->saying($page, $message), $address);

        $canonical = (string) $page->filter('link[rel="canonical"]')->attr('href');
        self::assertSame(parse_url($address, PHP_URL_PATH), parse_url($canonical, PHP_URL_PATH));
        self::assertNull(parse_url($canonical, PHP_URL_QUERY));

        // Anywhere in the page's source. Feedback says which page it is about, and a page with a way back comes back to this
        // one: nobody passes those two on. The app's language menu names the page to come back to in each language
        preg_match_all('~[^\s"\'<>]*added(?:=|%3D)1[^\s"\'<>]*~i', (string) $browser->getResponse()->getContent(), $carriers);
        $passedOn = array_filter($carriers[0], static fn (string $carrier): bool => !str_starts_with($carrier, '/en/feedback?url=') && !str_contains($carrier, '?return='));
        $languages = $page->filter('[formaction][name="return"]')->each(static fn (Crawler $language): string => (string) $language->attr('value'));
        self::assertSame([], array_values(array_diff($passedOn, $languages)), $address);

        // Loaded again (Back, a pull): the same page, nothing is said or added twice
        self::assertSame(0, $this->saying($browser->request('GET', $address), $message), $address);
        self::assertResponseIsSuccessful();
    }

    private function saying(Crawler $page, string $message): int
    {
        return $page->filter('main > [data-flash], #toast-container > *')->reduce(static fn (Crawler $said): bool => str_contains($said->text(), $message))->count();
    }

    /**
     * @return array<string, string>
     */
    private function devices(): array
    {
        return ['web' => NativeChromeTest::WEB, 'ios' => NativeChromeTest::ios(), 'android' => NativeChromeTest::android()];
    }

    private function signedIn(string $agent, string $playerId = self::ME): KernelBrowser
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => $agent]);
        TestingLogin::asPlayer($browser, $playerId);

        return $browser;
    }

    /**
     * @return array{puzzle_add_form: array<string, string>, time_id: string, new_puzzle_id: string}
     */
    private function submission(Crawler $form, int $minutes = 41): array
    {
        return [
            'puzzle_add_form' => [
                '_token' => (string) $form->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
                'mode' => 'speed_puzzling',
                'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
                'puzzle' => PuzzleFixture::PUZZLE_500_01,
                'timeHours' => '0',
                'timeMinutes' => (string) $minutes,
                'timeSeconds' => '13',
                'finishedAt' => '12.10.2026',
                'collection' => '__system_collection__',
            ],
            'time_id' => (string) $form->filter('input[name="time_id"]')->attr('value'),
            'new_puzzle_id' => (string) $form->filter('input[name="new_puzzle_id"]')->attr('value'),
        ];
    }

    /**
     * @param list<array{patterns: list<string>, properties: array<string, mixed>}> $rules
     * @return array<string, mixed>
     */
    private function propertiesOf(array $rules, string $address): array
    {
        $properties = [];

        foreach ($rules as $rule) {
            foreach ($rule['patterns'] as $pattern) {
                if (preg_match('~' . $pattern . '~u', $address) === 1) {
                    $properties = [...$properties, ...$rule['properties']];
                }
            }
        }

        ksort($properties);

        return $properties;
    }
}
