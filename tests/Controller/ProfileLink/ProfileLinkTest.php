<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ProfileLink;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\EditPlayerCode;
use SpeedPuzzling\Web\Query\GetProfileCardFacts;
use SpeedPuzzling\Web\Services\Card\CardCache;
use SpeedPuzzling\Web\Services\ProfileLink\GetProfileCard;
use SpeedPuzzling\Web\Services\ProfileLink\ProfileLinkPreview;
use SpeedPuzzling\Web\Services\ProfileLink\ProfileLinkUrl;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\CardKind;
use SpeedPuzzling\Web\Value\LinkPreviewBot;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * `/@code` (docs/features/profile-link.md): people get the profile, apps that only preview a link a page of meta tags,
 * and the card says nothing of a private player - to anybody.
 */
final class ProfileLinkTest extends WebTestCase
{
    private const string JOHN = PlayerFixture::PLAYER_REGULAR;
    private const string PRIVATE = PlayerFixture::PLAYER_PRIVATE;
    private const string WHATSAPP = 'WhatsApp/2.23.20.0';
    private const string PERSON = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Version/18.0 Mobile/15E148 Safari/604.1';
    private const string GOOGLE = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

    public function testPeopleAndGoogleAreSentToTheProfileInTheirLanguage(): void
    {
        $browser = self::createClient();
        $this->setCode(self::JOHN, 'johnny');
        $profile = '/player-profile/' . self::JOHN;

        foreach ([self::PERSON, self::GOOGLE] as $agent) {
            $this->open($browser, '/@JohnNY', $agent);
            self::assertResponseRedirects('/en' . $profile, 302);
            self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        }

        // Some apps write the @ as %40
        $this->open($browser, '/%40johnny', self::PERSON);
        self::assertResponseRedirects('/en' . $profile);

        $browser->request('GET', '/@johnny', server: ['HTTP_USER_AGENT' => self::PERSON, 'HTTP_ACCEPT_LANGUAGE' => 'cs']);
        self::assertResponseRedirects('/profil-hrace/' . self::JOHN);

        foreach (['/@nobody99', '/@ab', '/johnny'] as $unknown) {
            $this->open($browser, $unknown, self::PERSON);
            self::assertResponseStatusCodeSame(404, $unknown);
        }
    }

    public function testAnOldCodeFollowsItsPlayerUntilSomebodyTakesIt(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $this->setCode(self::JOHN, 'johnny');
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new EditPlayerCode(self::JOHN, 'doe500'));

        $this->open($browser, '/@johnny', self::PERSON);
        self::assertResponseRedirects('/en/player-profile/' . self::JOHN);

        $bus->dispatch(new EditPlayerCode(PlayerFixture::PLAYER_WITH_STRIPE, 'johnny'));
        $this->open($browser, '/@johnny', self::PERSON);
        self::assertResponseRedirects('/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE);
    }

    public function testAChatAppGetsASmallPageWithTheCard(): void
    {
        $browser = self::createClient();
        $this->setCode(self::JOHN, 'johnny');
        $this->setNumbers(self::JOHN, 412, 310000, null);

        $this->open($browser, '/@johnny', self::WHATSAPP);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('private', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertLessThan(4000, strlen((string) $browser->getResponse()->getContent()));
        self::assertStringContainsString('John Doe', $this->meta($browser, 'og:title'));
        self::assertStringContainsString('412 puzzles', $this->meta($browser, 'og:description'));
        self::assertSame('http://localhost/@johnny', $this->meta($browser, 'og:url'));

        $card = $this->meta($browser, 'og:image');
        $browser->request('GET', $card);
        self::assertResponseIsSuccessful();
        $bytes = (string) $browser->getResponse()->getContent();
        $size = getimagesizefromstring($bytes);
        self::assertNotFalse($size);
        self::assertSame([1200, 630], [$size[0], $size[1]]);
        self::assertLessThan(300_000, strlen($bytes));
        self::assertStringContainsString('max-age=', (string) $browser->getResponse()->headers->get('Cache-Control'));

        // The profile page names the same card, as a large picture
        $this->open($browser, '/en/player-profile/' . self::JOHN, self::PERSON);
        self::assertSame('1200', $this->meta($browser, 'og:image:width'));
        self::assertSame('summary_large_image', $browser->getCrawler()->filter('meta[name="twitter:card"]')->attr('content'));
        self::assertSame($card, $this->meta($browser, 'og:image'));
    }

    public function testAPrivatePlayerIsOnNoPreviewWhoeverAsks(): void
    {
        $browser = self::createClient();
        $this->setCode(self::PRIVATE, 'hidden1');
        $name = $this->database()->fetchOne('SELECT name FROM player WHERE id = :id', ['id' => self::PRIVATE]);
        self::assertIsString($name);

        $this->open($browser, '/@hidden1', self::WHATSAPP);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($name, (string) $browser->getResponse()->getContent());
        $guests = $this->meta($browser, 'og:image');

        TestingLogin::asPlayer($browser, self::PRIVATE);
        $browser->request('GET', '/en/player-profile/' . self::PRIVATE);
        self::assertSame($guests, $this->meta($browser, 'og:image'), 'The owner\'s page names the neutral card too');
        self::assertStringNotContainsString($name, $this->meta($browser, 'og:description'));
    }

    public function testGoingPrivateReplacesTheCardAtTheOldAddress(): void
    {
        $browser = self::createClient();
        $this->setCode(self::JOHN, 'johnny');
        $this->open($browser, '/@johnny', self::WHATSAPP);
        $address = $this->meta($browser, 'og:image');
        $browser->request('GET', $address);
        $before = $browser->getResponse()->getContent();

        $this->database()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::JOHN]);
        $browser->request('GET', $address);
        self::assertResponseIsSuccessful();
        self::assertNotSame($before, $browser->getResponse()->getContent());
        self::assertSame('no-cache, private', $browser->getResponse()->headers->get('Cache-Control'));
    }

    public function testTheAddressesWithoutALanguageKeepThePlayersOwn(): void
    {
        $browser = self::createClient();
        $this->setCode(self::JOHN, 'johnny');
        $this->database()->executeStatement("UPDATE player SET locale = 'cs' WHERE id = :id", ['id' => self::JOHN]);
        TestingLogin::asPlayer($browser, self::JOHN);

        foreach (['/@johnny', '/profile-qr-code/' . self::JOHN . '.png', '/profile-card/' . self::JOHN . '-cs-0000000000000000.jpg'] as $path) {
            $browser->request('GET', $path);
            self::assertLessThan(400, $browser->getResponse()->getStatusCode(), $path);
            self::assertSame('cs', $this->database()->fetchOne('SELECT locale FROM player WHERE id = :id', ['id' => self::JOHN]), $path);
        }
    }

    public function testACardWhosePhotoIsGoneForGoodIsStillDrawnOnlyOnce(): void
    {
        self::createClient();
        $this->database()->executeStatement("UPDATE player SET avatar = 'avatars/gone-for-good.jpg' WHERE id = :id", ['id' => self::JOHN]);
        $facts = self::getContainer()->get(GetProfileCardFacts::class)->byPlayerId(self::JOHN);
        $card = self::getContainer()->get(GetProfileCard::class)->forFacts($facts, 'en');
        $kept = self::getContainer()->get(CardCache::class)->read(CardCache::pathOf(CardKind::Profile, self::JOHN, ProfileLinkPreview::version($facts, 'en')));

        self::assertNotNull($kept);
        self::assertSame($card->content, $kept->content);
    }

    public function testTheMedianNeedsMoreThanFiveTimedSoloSolvesOf500(): void
    {
        self::createClient();
        // Tom Twin of the fixtures: no solo solve of 500 pieces
        $player = '018d0021-0000-0000-0000-000000000002';
        $template = $this->database()->fetchOne("SELECT t.id FROM puzzle_solving_time t JOIN puzzle p ON p.id = t.puzzle_id WHERE p.pieces_count = 500 AND t.puzzling_type = 'solo' AND t.suspicious = false AND t.seconds_to_solve IS NOT NULL LIMIT 1");
        self::assertIsString($template);
        $this->setNumbers($player, 6, 3000, 3600);

        $this->copySolves($template, $player, 5);
        self::assertNull($this->facts($player));
        $this->copySolves($template, $player, 1);
        self::assertSame(3600, $this->facts($player));
    }

    public function testTheShareButtonAndTheQrCodeCarryTheShortLink(): void
    {
        $browser = self::createClient();
        $this->setCode(self::JOHN, 'johnny');
        TestingLogin::asPlayer($browser, self::JOHN);

        $crawler = $browser->request('GET', '/en/player-profile/' . self::JOHN);
        self::assertSame('http://localhost/@johnny', $crawler->filter('.player-head-actions button.player-head-share[data-controller="share-link"]')->attr('data-share-link-url-value'));
        $qr = (string) $crawler->filter('.player-head a[href*="profile-qr-code"]')->attr('href');

        $crawler = $browser->request('GET', $qr, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertStringContainsString('localhost/@johnny', $crawler->text());
        $browser->request('GET', (string) $crawler->filter('img')->attr('src'));
        self::assertResponseHeaderSame('Content-Type', 'image/png');

        $crawler = $browser->request('GET', '/en/edit-profile');
        self::assertStringContainsString('myspeedpuzzling.com/@johnny', $crawler->filter('#settings-profile-link')->text());

        // A code from before the rule keeps the long address
        $this->setCode(self::JOHN, 'old_code');
        self::assertStringNotContainsString('@old_code', $browser->request('GET', '/en/edit-profile')->filter('main')->text());
        self::assertStringEndsWith('/player-profile/' . self::JOHN, self::getContainer()->get(ProfileLinkUrl::class)->of(self::JOHN, 'old_code-1'));
    }

    #[DataProvider('provideAgents')]
    public function testOnlyPreviewFetchersGetThePreviewPage(string $agent, bool $preview): void
    {
        self::assertSame($preview, LinkPreviewBot::fetchesPreviewOnly($agent));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideAgents(): iterable
    {
        yield 'WhatsApp' => [self::WHATSAPP, true];
        yield 'Facebook' => ['facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)', true];
        yield 'iMessage' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_11_1) AppleWebKit/601.2.4 (KHTML, like Gecko) Version/9.0.1 Safari/601.2.4 facebookexternalhit/1.1 Facebot Twitterbot/1.0', true];
        yield 'Discord' => ['Mozilla/5.0 (compatible; Discordbot/2.0; +https://discordapp.com)', true];
        yield 'Google' => [self::GOOGLE, false];
        yield 'Bing' => ['Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)', false];
        yield 'a phone' => [self::PERSON, false];
        yield 'Facebook\'s own browser' => [self::PERSON . ' [FBAN/FBIOS;FBAV/450.0]', false];
    }

    private function open(KernelBrowser $browser, string $path, string $agent): void
    {
        $browser->request('GET', $path, server: ['HTTP_USER_AGENT' => $agent, 'HTTP_ACCEPT_LANGUAGE' => 'en']);
    }

    private function meta(KernelBrowser $browser, string $property): string
    {
        return (string) $browser->getCrawler()->filter(sprintf('meta[property="%s"]', $property))->attr('content');
    }

    private function setCode(string $playerId, string $code): void
    {
        $this->database()->executeStatement('UPDATE player SET code = :code WHERE id = :id', ['code' => $code, 'id' => $playerId]);
    }

    private function setNumbers(string $playerId, int $puzzles, int $pieces, null|int $median): void
    {
        $this->database()->executeStatement('DELETE FROM community_player_stats WHERE player_id = :id', ['id' => $playerId]);
        $columns = $this->database()->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_name = 'community_player_stats' AND is_nullable = 'NO' AND column_default IS NULL AND column_name NOT IN ('player_id', 'computed_at', 'monthly_solves', 'solved_total', 'pieces_total')");
        $names = array_map(static fn (mixed $column): string => is_string($column) ? $column : '', $columns);
        $this->database()->executeStatement(sprintf(
            "INSERT INTO community_player_stats (player_id, computed_at, monthly_solves, solved_total, pieces_total, median500_seconds%s) VALUES (:id, %s, '[]', :puzzles, :pieces, :median%s)",
            implode('', array_map(static fn (string $name): string => ', ' . $name, $names)),
            TestClock::SQL_NOW,
            str_repeat(', 0', count($names)),
        ), ['id' => $playerId, 'puzzles' => $puzzles, 'pieces' => $pieces, 'median' => $median]);
        $this->forgetNumbers();
    }

    private function copySolves(string $templateId, string $playerId, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->database()->executeStatement(
                'INSERT INTO puzzle_solving_time SELECT (jsonb_populate_record(t, jsonb_build_object(\'id\', CAST(:id AS text), \'player_id\', CAST(:player AS text)))).* FROM puzzle_solving_time t WHERE t.id = :template',
                ['id' => Uuid::uuid7()->toString(), 'player' => $playerId, 'template' => $templateId],
            );
        }

        $this->forgetNumbers();
    }

    private function forgetNumbers(): void
    {
        self::getContainer()->get('profile_card_numbers_cache')->clear();
    }

    private function facts(string $playerId): null|int
    {
        return self::getContainer()->get(GetProfileCardFacts::class)->byPlayerId($playerId)->median500Seconds;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
