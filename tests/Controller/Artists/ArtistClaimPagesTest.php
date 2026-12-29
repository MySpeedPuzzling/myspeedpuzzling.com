<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Artists;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ApproveArtistClaim;
use SpeedPuzzling\Web\Message\ClaimArtist;
use SpeedPuzzling\Web\Message\GrantModeratorRole;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The pages of artist page claims (docs/features/artists/README.md "P6"): "This is me", "Request your artist page",
 * the admins' queue, "Edit page" and the profile links both ways.
 */
final class ArtistClaimPagesTest extends WebTestCase
{
    private const string CLARA_PAGE = '/en/puzzle/artist/' . ArtistFixture::ARTIST_CLARA_SLUG;
    private const string CLARA_CLAIM = self::CLARA_PAGE . '/this-is-me';
    private const string CLARA_EDIT = '/en/edit-artist-page/' . ArtistFixture::ARTIST_CLARA;

    public function testAGuestIsAskedToSignInFirst(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', self::CLARA_PAGE);
        self::assertResponseIsSuccessful();
        self::assertSame(self::CLARA_CLAIM, $crawler->filter('[data-artist-claim]')->attr('href'));
        self::assertCount(0, $crawler->filter('[data-artist-edit]'));

        $browser->request('GET', self::CLARA_CLAIM);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'));
    }

    public function testAPlayerClaimsAPage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', self::CLARA_CLAIM);
        self::assertResponseIsSuccessful();

        // Nothing typed: 422, nothing saved
        $browser->submit($crawler->filter('[data-artist-claim-submit]')->form(), ['artist_claim_form[note]' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextSame('#artist_claim_form_note_error1', 'Tell us in a few words who you are.');
        self::assertSelectorCount(1, '.field-label .field-star');
        self::assertSame(0, $this->countClaims());

        // An unsafe link: 422 on the field
        $crawler = $browser->submit($browser->getCrawler()->filter('[data-artist-claim-submit]')->form(), [
            'artist_claim_form[note]' => 'I painted the harbour.',
            'artist_claim_form[proofUrl]' => 'javascript:alert(1)',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('starting with http:// or https://', (string) $browser->getResponse()->getContent());

        // A crafted claim id: 422, never a server error
        $browser->submit($crawler->filter('[data-artist-claim-submit]')->form(), [
            'artist_claim_form[claimId]' => 'not-a-uuid',
            'artist_claim_form[note]' => 'I painted the harbour.',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->countClaims());
        $crawler = $browser->request('GET', self::CLARA_CLAIM);

        $browser->submit($crawler->filter('[data-artist-claim-submit]')->form(), [
            'artist_claim_form[note]' => 'I painted the harbour.',
            'artist_claim_form[proofUrl]' => 'https://clara.example',
        ]);
        self::assertResponseRedirects(self::CLARA_PAGE);
        self::assertSame(1, $this->countClaims());

        $crawler = $browser->followRedirect();
        self::assertCount(1, $crawler->filter('[data-artist-claim-pending]'));
        self::assertCount(0, $crawler->filter('[data-artist-claim]'));

        // Back on the form: sent back to the page
        $browser->request('GET', self::CLARA_CLAIM);
        self::assertResponseRedirects(self::CLARA_PAGE);
    }

    public function testAPlayerRequestsANewPage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/for-artists');
        self::assertResponseIsSuccessful();
        $requestUrl = (string) $crawler->filter('[data-for-artists-request]')->attr('href');
        self::assertSame('/en/for-artists/request-a-page', $requestUrl);

        $crawler = $browser->request('GET', $requestUrl);
        self::assertResponseIsSuccessful();
        $browser->submit($crawler->filter('[data-artist-request-submit]')->form(), [
            'artist_claim_form[name]' => '',
            'artist_claim_form[note]' => 'My first puzzle comes out in spring.',
        ]);
        self::assertResponseStatusCodeSame(422);

        $browser->submit($browser->getCrawler()->filter('[data-artist-request-submit]')->form(), [
            'artist_claim_form[name]' => 'Iris Charcoal',
            'artist_claim_form[note]' => 'My first puzzle comes out in spring.',
        ]);
        self::assertResponseRedirects('/en/for-artists#your-page');

        $crawler = $browser->request('GET', '/en/for-artists');
        self::assertStringContainsString('Iris Charcoal', $crawler->filter('[data-for-artists-my-claims]')->text());
    }

    public function testAnAdminDecidesInTheQueueAndNobodyElseSeesIt(): void
    {
        $browser = self::createClient();
        $claimId = $this->claim(PlayerFixture::PLAYER_REGULAR);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/admin/artist-claims');
        self::assertResponseStatusCodeSame(403);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/admin/artist-claims');
        self::assertResponseIsSuccessful();
        $card = $crawler->filter('[data-claim-id="' . $claimId . '"]');
        self::assertCount(1, $card);
        self::assertStringContainsString('I painted it &lt;b&gt;myself&lt;/b&gt;.', $card->html());

        // A forged token decides nothing
        $browser->request('POST', '/admin/artist-claims/' . $claimId . '/approve', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);

        $browser->submit($card->filter('[data-testid="artist-claim-approve"]')->form(), ['note' => 'Welcome!']);
        self::assertResponseRedirects('/admin/artist-claims');
        self::assertSame('approved', self::getContainer()->get(Connection::class)->fetchOne('SELECT status FROM artist_claim WHERE id = :id', ['id' => $claimId]));

        $crawler = $browser->followRedirect();
        self::assertCount(1, $crawler->filter('[data-testid="artist-maintainer-row"]'));
    }

    public function testTheMaintainerEditsThePageAndTheProfilesLinkEachOther(): void
    {
        $browser = self::createClient();
        $this->maintainer(PlayerFixture::PLAYER_WITH_FAVORITES);

        // A stranger may not edit
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', self::CLARA_EDIT);
        self::assertResponseStatusCodeSame(403);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $browser->request('GET', self::CLARA_PAGE);
        self::assertSame(self::CLARA_EDIT, $crawler->filter('[data-artist-edit]')->attr('href'));
        self::assertCount(0, $crawler->filter('[data-artist-claim]'));

        $crawler = $browser->request('GET', self::CLARA_EDIT);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-controller="leave-question"]:not([data-leave-question-refused-value]) form[name="artist_profile_form"]'));

        // A link that is no web address: 422, nothing saved
        $browser->submit($crawler->filter('[data-artist-edit-submit]')->form(), [
            'artist_profile_form[bio]' => 'Painter of quiet harbours.',
            'artist_profile_form[links]' => "https://clara.example\njavascript:alert(1)",
        ]);
        self::assertResponseStatusCodeSame(422);

        // The country select's options are numbered (grouped choices) - picked by its label
        $portugal = (string) $browser->getCrawler()->filter('select[name="artist_profile_form[countryCode]"] option')
            ->reduce(static fn ($option): bool => trim($option->text()) === 'Portugal')
            ->first()
            ->attr('value');

        $browser->submit($browser->getCrawler()->filter('[data-artist-edit-submit]')->form(), [
            'artist_profile_form[bio]' => "Painter of <quiet> harbours.\nLives by the sea.",
            'artist_profile_form[countryCode]' => $portugal,
            'artist_profile_form[links]' => "https://clara.example\n\nhttps://instagram.com/clara",
        ]);
        self::assertResponseRedirects(self::CLARA_PAGE);

        $crawler = $browser->followRedirect();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('Painter of &lt;quiet&gt; harbours.<br />', $content);
        self::assertCount(2, $crawler->filter('[data-artist-links] a'));
        self::assertCount(1, $crawler->filter('[data-artist-country]'));

        // "On MySpeedPuzzling:" links the maintainer's profile, and the profile links the page back
        self::assertCount(1, $crawler->filter('[data-artist-maintainer="' . PlayerFixture::PLAYER_WITH_FAVORITES . '"]'));
        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertResponseIsSuccessful();
        self::assertSame(self::CLARA_PAGE, $crawler->filter('[data-player-artist-pages] a')->attr('href'));

        // Your artist pages on For artists
        $crawler = $browser->request('GET', '/en/for-artists');
        self::assertStringContainsString(ArtistFixture::ARTIST_CLARA_NAME, $crawler->filter('[data-for-artists-my-pages]')->text());

        // Leaving the page
        $crawler = $browser->request('GET', self::CLARA_EDIT);
        $browser->submit($crawler->filter('[data-artist-leave] form')->form());
        self::assertResponseRedirects(self::CLARA_PAGE);
        $browser->request('GET', self::CLARA_EDIT);
        self::assertResponseStatusCodeSame(403);
    }

    public function testModeratorsEditAnyArtistPage(): void
    {
        $browser = self::createClient();
        $browser->getContainer()->get(MessageBusInterface::class)->dispatch(new GrantModeratorRole(PlayerFixture::PLAYER_REGULAR));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', self::CLARA_PAGE);
        self::assertSame(self::CLARA_EDIT, $crawler->filter('[data-artist-edit]')->attr('href'));

        $crawler = $browser->request('GET', self::CLARA_EDIT);
        self::assertResponseIsSuccessful();
        // Nobody's maintainer: no "Leave"
        self::assertCount(0, $crawler->filter('[data-artist-leave]'));
    }

    private function claim(string $playerId): string
    {
        $claimId = Uuid::uuid7()->toString();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ClaimArtist(
            $claimId,
            $playerId,
            ArtistFixture::ARTIST_CLARA,
            'I painted it <b>myself</b>.',
            'https://clara.example',
        ));

        return $claimId;
    }

    private function maintainer(string $playerId): void
    {
        $claimId = $this->claim($playerId);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ApproveArtistClaim($claimId, PlayerFixture::PLAYER_ADMIN));
    }

    private function countClaims(): int
    {
        return $this->fetchInt('SELECT COUNT(*) FROM artist_claim');
    }

    /**
     * @param array<string, string> $parameters
     */
    private function fetchInt(string $query, array $parameters = []): int
    {
        $value = self::getContainer()->get(Connection::class)->fetchOne($query, $parameters);
        self::assertTrue(is_int($value) || is_string($value));

        return (int) $value;
    }
}
