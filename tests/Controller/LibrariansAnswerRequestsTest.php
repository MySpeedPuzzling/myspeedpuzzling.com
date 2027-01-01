<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AnswerBorrowRequest;
use SpeedPuzzling\Web\Message\AskToBorrowPuzzles;
use SpeedPuzzling\Web\Message\DetachCollectionFromOrganization;
use SpeedPuzzling\Web\Message\HandOverOrganizationCollection;
use SpeedPuzzling\Web\Message\SendBorrowRequestEmail;
use SpeedPuzzling\Web\MessageHandler\SendBorrowRequestEmailHandler;
use SpeedPuzzling\Web\Query\GetLibrariansAsks;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Repository\BorrowRequestRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Services\BorrowRequest\BorrowRequestEmailsUnsubscribeUrl;
use SpeedPuzzling\Web\Services\EmailPreferencesLinkGenerator;
use SpeedPuzzling\Web\Services\PlayerAccountEmail;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Tests\BorrowSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\MessageHandler\TestMailerSpy;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bridge\Twig\Mime\BodyRenderer;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Librarians answer the requests to borrow from their collection (docs/features/collections/organization-collections.md O30).
 *
 * ORGANIZATION_RIVERBEND: creator HOLDER, maintainer TEAM. Two collections of it: "Lighthouse at Dusk" is in the one LIBRARIAN
 * looks after, "Harbour by Night" in the other. Jana asks for both in one request.
 */
final class LibrariansAnswerRequestsTest extends WebTestCase
{
    use BorrowSeeding;

    private const string ORGANIZATION = OrganizationFixture::ORGANIZATION_RIVERBEND;
    private const string ORGANIZATION_NAME = OrganizationFixture::ORGANIZATION_RIVERBEND_NAME;
    private const string LENDING = '/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG . '/lending';
    private const string HOLDER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string TEAM = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string LIBRARIAN = PlayerFixture::PLAYER_REGULAR;
    private const string NOBODY = PlayerFixture::PLAYER_ADMIN;
    /** The other collection's puzzle by its pieces: a number of its own, never a part of the page's time (1798831500) or of an id */
    private const string OTHER_PIECES = '~(?<![\w.-])1[,\s]?500(?![\w-])~u';
    private const array FRAME = ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ORIGIN' => 'http://localhost'];

    private KernelBrowser $browser;
    private string $asker;
    private string $shelf;
    private string $otherShelf;
    private string $lighthouse;
    private string $harbour;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->asker = $this->seedPlayer('Jana', userId: 'test|asker');
        $brand = $this->seedManufacturer('Pebble Brand');
        $this->lighthouse = $this->seedPuzzle(1000, 'Lighthouse at Dusk', $brand);
        $this->harbour = $this->seedPuzzle(1500, 'Harbour by Night', $brand);
        $this->shelf = $this->seedOrganizationShelf(self::ORGANIZATION, self::HOLDER, 'public', false);
        $this->otherShelf = $this->seedOrganizationShelf(self::ORGANIZATION, self::HOLDER, 'public', false);
        $this->seedOwned(self::HOLDER, $this->lighthouse, $this->shelf);
        $this->seedOwned(self::HOLDER, $this->harbour, $this->otherShelf);
        $this->makeLibrarian(self::LIBRARIAN);
        $this->letLibrariansAnswer(true);
    }

    /**
     * The canary: a request with puzzles of two collections, read by the librarian of one
     */
    public function testNothingTellsALibrarianOfTheOtherCollection(): void
    {
        // The other collection's librarians answer too - what this one reads is about the collection, not the switch
        $this->database()->executeStatement('UPDATE collection SET librarians_answer_requests = true WHERE id = :id', ['id' => $this->otherShelf]);
        $request = $this->ask();

        TestingLogin::asPlayer($this->browser, self::LIBRARIAN);
        $pages = [
            'request' => '/en/borrow-requests/' . $request,
            'asked of me' => '/en/borrow-requests?tab=received',
            'requests' => self::LENDING,
            'lent out' => self::LENDING . '/lent-out',
            'history' => self::LENDING . '/history',
            'collection' => '/en/collection/' . $this->shelf,
            'bell' => '/en/notifications',
        ];

        foreach ($pages as $name => $address) {
            $page = $this->browser->request('GET', $address);
            self::assertResponseIsSuccessful($name);
            $this->assertTellsNothingOfTheOther($page->html(), $name);

            if (in_array($name, ['request', 'asked of me', 'requests'], true)) {
                self::assertStringContainsString('Lighthouse at Dusk', $page->text(), $name);
            }

            // One request waits, on every tab and beside the link of their collection
            if (in_array($name, ['requests', 'lent out', 'history'], true)) {
                self::assertStringContainsString('Requests 1', $page->filter('#lending-tabs')->text(), $name);
            }
        }

        self::assertStringContainsString('For the holidays', $this->browser->request('GET', $pages['request'])->text());
        $link = $this->browser->request('GET', $pages['collection'])->filter('[data-testid="organization-lending-link"]');
        self::assertSame(self::LENDING, $link->filter('a')->attr('href'));
        self::assertSame('1', $link->filter('.label-count')->text());

        // The bell and the push count what is theirs
        self::assertSame(1, $this->told(self::LIBRARIAN)?->borrowItemsTotal);
        self::assertStringContainsString('Jana would like to borrow a puzzle from ' . self::ORGANIZATION_NAME, $this->push(self::LIBRARIAN));

        // The e-mail
        $email = $this->email($request, self::LIBRARIAN);
        self::assertNotNull($email);
        $this->assertTellsNothingOfTheOther($email->getSubject() . $email->getHtmlBody(), 'e-mail');
        self::assertStringContainsString('would like to borrow a puzzle from', (string) $email->getSubject());
        self::assertStringContainsString('Lighthouse at Dusk', (string) $email->getHtmlBody());
        self::assertStringContainsString('because you look after the collection', (string) $email->getHtmlBody());

        // The team reads all of it - also as a librarian of one of the two
        $this->makeLibrarian(self::TEAM);
        TestingLogin::asPlayer($this->browser, self::TEAM);

        foreach (['request', 'asked of me', 'requests'] as $name) {
            $page = $this->browser->request('GET', $pages[$name]);
            $text = $page->text();

            // The list of requests has no pieces; the other two show them, and the check above finds them there
            if ($name !== 'asked of me') {
                self::assertMatchesRegularExpression(self::OTHER_PIECES, self::withoutOwnScripts($page->html()), $name);
            }

            self::assertStringContainsString('Lighthouse at Dusk', $text, $name);
            self::assertStringContainsString('Harbour by Night', $text, $name);
        }

        self::assertSame(2, $this->told(self::TEAM)?->borrowItemsTotal);
        self::assertStringContainsString('Harbour by Night', (string) $this->email($request, self::TEAM)?->getHtmlBody());
    }

    public function testALibrarianAnswersWhatIsTheirsAndDecidesWhetherToWrite(): void
    {
        $request = $this->ask();
        [$theirs, $other] = [$this->item($request, $this->lighthouse), $this->item($request, $this->harbour)];
        $address = '/en/borrow-requests/' . $request;

        TestingLogin::asPlayer($this->browser, self::LIBRARIAN);
        $page = $this->browser->request('GET', $address);
        $form = $page->filter('[data-testid="borrow-request-answer-form"]');
        self::assertStringContainsString('You answer in the name of ' . self::ORGANIZATION_NAME, $form->text());
        self::assertStringNotContainsString('opens a chat', $page->text());

        // An answer to a puzzle of the other collection is as if it was not sent
        $this->browser->request('POST', $address, ['_token' => (string) $form->filter('input[name="_token"]')->attr('value'), 'answers' => [$theirs => 'yes', $other => 'yes']], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects($address);
        $page = $this->browser->followRedirect();
        self::assertStringNotContainsString('changed since you opened', $page->text());
        self::assertSame(['yes', 'waiting'], [$this->statusOf($theirs), $this->statusOf($other)]);
        self::assertSame(0, $this->database()->fetchOne('SELECT COUNT(*) FROM conversation WHERE recipient_id = :id', ['id' => $this->asker]));

        // Theirs is answered: the one main button now
        $write = $page->filter('[data-testid="borrow-request-answer-form"] .form-end-main');
        self::assertSame('Write to Jana', trim($write->text()));
        self::assertSame('Write to agree on the hand-over. Jana then sees your name.', $page->filter('[data-testid="borrow-request-sees-your-name"]')->text());
        self::assertCount(1, $page->filter('[data-testid="borrow-request-lend"]'));
        self::assertStringContainsString('Answered by you', $page->text());
        self::assertSame('Nobody has written to them yet', $this->nobodyWrote()->text());

        // The asker reads the organization and no person, and what happens next
        TestingLogin::asPlayer($this->browser, $this->asker);
        $asked = $this->browser->request('GET', $address);
        self::assertSame(self::ORGANIZATION_NAME . ' will get in touch with you about the hand-over.', $asked->filter('[data-testid="borrow-request-in-touch"]')->text());
        self::assertStringNotContainsString('a chat opens', $asked->text());

        foreach ([$asked->html(), $this->browser->request('GET', '/en/notifications')->html()] as $html) {
            self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $html);
            self::assertStringNotContainsString(self::LIBRARIAN, $html);
        }

        // The team reads who it was
        TestingLogin::asPlayer($this->browser, self::TEAM);
        self::assertStringContainsString('Answered by ' . PlayerFixture::PLAYER_REGULAR_NAME, $this->browser->request('GET', $address)->text());
        self::assertCount(1, $this->nobodyWrote());

        // They write: a chat that names their puzzle alone, although the team has said yes to the other by now
        $this->answer($request, self::TEAM, $other, 'declined');
        $this->database()->executeStatement("UPDATE borrow_request_item SET status = 'yes' WHERE id = :id", ['id' => $other]);
        TestingLogin::asPlayer($this->browser, self::LIBRARIAN);
        $this->browser->submit($this->browser->request('GET', $address)->filter('.form-end-main')->form());
        self::assertStringContainsString('/en/messages/', (string) $this->browser->getResponse()->headers->get('Location'));
        $message = $this->database()->fetchOne('SELECT content FROM chat_message WHERE sender_id = :id ORDER BY sent_at DESC LIMIT 1', ['id' => self::LIBRARIAN]);
        self::assertIsString($message);
        self::assertStringContainsString('Lighthouse at Dusk', $message);
        self::assertStringNotContainsString('Harbour', $message);
        self::assertCount(0, $this->nobodyWrote());

        // With a chat the asker needs no other word
        TestingLogin::asPlayer($this->browser, $this->asker);
        self::assertCount(0, $this->browser->request('GET', $address)->filter('[data-testid="borrow-request-in-touch"]'));
    }

    public function testALibrarianReadsTheOrganizationNotWhoOnTheTeamAnswered(): void
    {
        $request = $this->ask();
        $this->answer($request, self::TEAM, $this->item($request, $this->lighthouse), 'yes');

        TestingLogin::asPlayer($this->browser, self::LIBRARIAN);

        foreach (['/en/borrow-requests/' . $request, self::LENDING] as $address) {
            $page = $this->browser->request('GET', $address);
            self::assertStringContainsString('Answered by ' . self::ORGANIZATION_NAME, $page->text(), $address);
            self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $page->filter('main')->html(), $address);
            self::assertStringNotContainsString(self::TEAM, $page->filter('main')->html(), $address);
        }

        // Answered: the bell asks nothing of them any more, whatever still waits for the other collection
        self::assertTrue($this->told(self::LIBRARIAN)?->borrowIsSettled);
        self::assertFalse($this->told(self::TEAM)?->borrowIsSettled);
    }

    /**
     * Lent only from a collection they look after: the organization has the puzzle elsewhere, somebody else lends it
     */
    public function testALibrarianLendsFromTheirOwnCollectionOnly(): void
    {
        $request = $this->ask();
        $this->answer($request, self::LIBRARIAN, $this->item($request, $this->lighthouse), 'yes');
        $this->database()->executeStatement('UPDATE collection_item SET collection_id = :other WHERE puzzle_id = :puzzle', ['other' => $this->otherShelf, 'puzzle' => $this->lighthouse]);

        TestingLogin::asPlayer($this->browser, self::LIBRARIAN);

        foreach (['/en/borrow-requests/' . $request, self::LENDING] as $address) {
            $this->browser->request('GET', $address);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('/lend/', (string) $this->browser->getResponse()->getContent(), $address);
            self::assertStringNotContainsString($this->otherShelf, (string) $this->browser->getResponse()->getContent(), $address);
        }

        TestingLogin::asPlayer($this->browser, self::TEAM);
        self::assertCount(1, $this->browser->request('GET', self::LENDING)->filter('[data-testid="lending-lend"][href*="' . $this->otherShelf . '"]'));
    }

    /**
     * Whoever may not read it gets the same 404, whatever the reason - and nobody can answer or write then
     */
    public function testNobodyElseIsShownIt(): void
    {
        $request = $this->ask();
        $item = $this->item($request, $this->lighthouse);
        $never = $this->refusal($request, self::NOBODY);
        self::assertTrue($this->mayRead($request));

        $changes = [
            'the switch is off' => ['UPDATE collection SET librarians_answer_requests = false WHERE id = :shelf', 'UPDATE collection SET librarians_answer_requests = true WHERE id = :shelf'],
            'the asker was not told' => ['UPDATE borrow_request_item SET librarians_read = false WHERE collection_id = :shelf', 'UPDATE borrow_request_item SET librarians_read = true WHERE collection_id = :shelf'],
            'the collection is not known' => ['UPDATE borrow_request_item SET collection_id = NULL WHERE collection_id = :shelf', "UPDATE borrow_request_item SET collection_id = :shelf WHERE id = '{$item}'"],
            'the collection left the organization' => ['UPDATE collection SET organization_id = NULL WHERE id = :shelf', "UPDATE collection SET organization_id = '" . self::ORGANIZATION . "' WHERE id = :shelf"],
            'no longer a librarian' => ['DELETE FROM collection_librarian WHERE collection_id = :shelf', null],
        ];

        foreach ($changes as $why => [$change, $back]) {
            $this->database()->executeStatement($change, ['shelf' => $this->shelf]);
            // Their page stays while their collection's switch is on, for what is asked from now on
            $hasPage = in_array($why, ['the asker was not told', 'the collection is not known'], true);
            self::assertSame($hasPage ? array_slice($never, 0, 2) : $never, $this->refusal($request, self::LIBRARIAN, withPage: $hasPage === false), $why);

            if ($hasPage) {
                $page = $this->browser->request('GET', self::LENDING);
                self::assertResponseIsSuccessful($why);
                self::assertStringNotContainsString('Jana', $page->filter('main')->html(), $why);
                self::assertStringNotContainsString('Requests 1', $page->filter('#lending-tabs')->text(), $why);
            }

            self::assertNull($this->email($request, self::LIBRARIAN), $why);

            // The row in the bell stays and says no more than it did (somebody the asker was not told about never had one)
            if ($why !== 'the asker was not told') {
                $row = $this->told(self::LIBRARIAN);
                self::assertSame(1, $row?->borrowItemsTotal, $why);
                self::assertTrue($row->borrowIsSettled, $why);
            }

            if ($back !== null) {
                $this->database()->executeStatement($back, ['shelf' => $this->shelf]);
            }
        }

        $this->makeLibrarian(self::LIBRARIAN);
        self::assertTrue($this->mayRead($request));

        // A block hides it whoever wrote it - the team's own rule is milder
        foreach ([[self::LIBRARIAN, $this->asker], [$this->asker, self::LIBRARIAN]] as [$blocker, $blocked]) {
            $this->seedBlock($blocker, $blocked);
            self::assertFalse($this->mayRead($request));
            self::assertStringNotContainsString('Jana', $this->browser->request('GET', self::LENDING)->filter('main')->html());
            $this->database()->delete('user_block', ['blocker_id' => $blocker, 'blocked_id' => $blocked]);
        }

        self::assertSame('waiting', $this->statusOf($item));
    }

    public function testTheWindowSaysWhoReadsAndThatIsKept(): void
    {
        $address = '/en/collection/' . $this->shelf . '/ask-to-borrow/' . $this->lighthouse;
        TestingLogin::asPlayer($this->browser, $this->asker);

        // Off: as ever
        $this->letLibrariansAnswer(false);
        $before = $this->browser->request('GET', $address, server: self::FRAME);
        self::assertStringContainsString("The organization's team gets your ask", $before->text());
        self::assertCount(0, $before->filter('[name="librariansRead"]'));

        // Turned on while the window was open: what the window said counts
        $this->letLibrariansAnswer(true);
        $this->browser->submit($before->filter('form')->form(), serverParameters: self::FRAME);
        self::assertSame([false], $this->database()->fetchFirstColumn('SELECT librarians_read FROM borrow_request_item WHERE asker_id = :id', ['id' => $this->asker]));
        self::assertNull($this->told(self::LIBRARIAN));
        self::assertNotNull($this->told(self::TEAM));
        $this->database()->delete('borrow_request', ['asker_id' => $this->asker]);

        // Also while no librarian is chosen yet: whoever comes later reads it
        $this->database()->delete('collection_librarian', ['collection_id' => $this->shelf]);
        TestingLogin::asPlayer($this->browser, $this->asker);
        $window = $this->browser->request('GET', $address, server: self::FRAME);
        self::assertStringContainsString('The team and the librarians of this collection read your request.', $window->text());
        $this->browser->submit($window->filter('form')->form(), serverParameters: self::FRAME);
        self::assertSame([true], $this->database()->fetchFirstColumn('SELECT librarians_read FROM borrow_request_item WHERE asker_id = :id', ['id' => $this->asker]));
        $request = $this->database()->fetchOne('SELECT id FROM borrow_request WHERE asker_id = :id', ['id' => $this->asker]);
        self::assertIsString($request);
        $this->makeLibrarian(self::LIBRARIAN);
        self::assertTrue($this->mayRead($request));
        $this->database()->delete('borrow_request', ['asker_id' => $this->asker]);

        // Turned off while the window was open: the team alone
        TestingLogin::asPlayer($this->browser, $this->asker);
        $window = $this->browser->request('GET', $address, server: self::FRAME);
        $this->letLibrariansAnswer(false);
        $this->browser->submit($window->filter('form')->form(), serverParameters: self::FRAME);
        self::assertSame([false], $this->database()->fetchFirstColumn('SELECT librarians_read FROM borrow_request_item WHERE asker_id = :id', ['id' => $this->asker]));
    }

    /**
     * A librarian blocked with the asker is told nothing, and librarians never stand in for a team that can not read it
     */
    public function testWhoIsToldOfARequest(): void
    {
        $this->seedBlock($this->asker, self::LIBRARIAN);
        $this->ask();
        self::assertNull($this->told(self::LIBRARIAN));
        self::assertNotNull($this->told(self::TEAM));
        $this->database()->delete('borrow_request', ['asker_id' => $this->asker]);
        $this->database()->delete('user_block', ['blocker_id' => $this->asker]);

        foreach ([self::HOLDER, self::TEAM] as $member) {
            $this->seedBlock($member, $this->asker);
        }

        $this->dispatch($this->message());
        self::assertSame(0, $this->database()->fetchOne('SELECT COUNT(*) FROM borrow_request WHERE asker_id = :id', ['id' => $this->asker]));
        self::assertNull($this->told(self::LIBRARIAN));
    }

    public function testTheTeamSwitchesItOnManage(): void
    {
        $this->letLibrariansAnswer(false);
        $manage = '/en/collection/' . $this->shelf . '/organization';
        TestingLogin::asPlayer($this->browser, self::TEAM);
        $form = $this->browser->request('GET', $manage)->filter('[data-testid="organization-collection-librarians-answer"]')->form();
        $form['librariansAnswerRequests'] = '1';
        $this->browser->submit($form);
        self::assertResponseRedirects($manage);
        self::assertTrue($this->isOn());

        // It goes along to another holder, and ends with the organization
        $this->dispatch(new HandOverOrganizationCollection(self::TEAM, $this->shelf, self::TEAM));
        self::assertTrue($this->isOn());
        $this->dispatch(new DetachCollectionFromOrganization(self::TEAM, $this->shelf));
        self::assertFalse($this->isOn());
    }

    /**
     * Off, as for every organization that does not choose it: a librarian has the tabs and links of before
     */
    public function testSwitchedOffNothingChanges(): void
    {
        $request = $this->ask();
        $this->letLibrariansAnswer(false);
        TestingLogin::asPlayer($this->browser, self::LIBRARIAN);
        $link = $this->browser->request('GET', '/en/collection/' . $this->shelf)->filter('[data-testid="organization-lending-link"]');
        self::assertSame(self::LENDING . '/lent-out', $link->filter('a')->attr('href'));
        self::assertCount(0, $link->filter('.label-count'));
        self::assertStringNotContainsString('Requests', $this->browser->request('GET', self::LENDING . '/lent-out')->filter('#lending-tabs')->text());

        TestingLogin::asPlayer($this->browser, self::TEAM);
        self::assertStringContainsString('Lighthouse at Dusk', $this->browser->request('GET', '/en/borrow-requests/' . $request)->text());
    }

    private function assertTellsNothingOfTheOther(string $html, string $where): void
    {
        foreach (['Harbour', $this->harbour, $this->otherShelf, '2 puzzles', '2 requests'] as $trace) {
            self::assertStringNotContainsString($trace, $html, $where);
        }

        self::assertDoesNotMatchRegularExpression(self::OTHER_PIECES, self::withoutOwnScripts($html), $where);
    }

    /**
     * The site's own scripts have numbers too (a wait of 1500 ms). A script with a type carries data (application/json, ld+json) and stays
     */
    private static function withoutOwnScripts(string $html): string
    {
        $withoutOwnScripts = preg_replace('~<script\b(?![^>]*\stype=)[^>]*>.*?</script>~s', '', $html);
        self::assertIsString($withoutOwnScripts);

        return $withoutOwnScripts;
    }

    private function message(): AskToBorrowPuzzles
    {
        return new AskToBorrowPuzzles(
            sendId: Uuid::uuid7()->toString(),
            askerId: $this->asker,
            puzzlesByOwner: [],
            puzzlesByOrganization: [self::ORGANIZATION => [$this->lighthouse, $this->harbour]],
            organizationNotes: [self::ORGANIZATION => 'For the holidays'],
            collections: [$this->lighthouse => $this->shelf, $this->harbour => $this->otherShelf],
            librariansReadFrom: [$this->shelf, $this->otherShelf],
        );
    }

    private function ask(): string
    {
        $this->dispatch($this->message());
        $request = $this->database()->fetchOne('SELECT id FROM borrow_request WHERE asker_id = :id', ['id' => $this->asker]);
        self::assertIsString($request);

        return $request;
    }

    private function answer(string $request, string $by, string $item, string $answer): void
    {
        $this->dispatch(new AnswerBorrowRequest(requestId: $request, playerId: $by, answers: [$item => $answer]));
    }

    private function dispatch(object $message): void
    {
        // Seeded past the entities
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message);
    }

    private function nobodyWrote(): Crawler
    {
        return $this->browser->request('GET', self::LENDING)->filter('[data-testid="lending-to-hand-over"] [data-testid="lending-nobody-wrote"]');
    }

    private function mayRead(string $request): bool
    {
        TestingLogin::asPlayer($this->browser, self::LIBRARIAN);
        $this->browser->request('GET', '/en/borrow-requests/' . $request);

        return $this->browser->getResponse()->isSuccessful();
    }

    /**
     * What somebody who may not read it is answered: the request's page, an answer to it, the tab "Requests"
     *
     * @return list<string>
     */
    private function refusal(string $request, string $player, bool $withPage = true): array
    {
        TestingLogin::asPlayer($this->browser, $player);
        $said = [];

        $addresses = [['GET', '/en/borrow-requests/' . $request], ['POST', '/en/borrow-requests/' . $request], ...($withPage ? [['GET', self::LENDING]] : [])];

        foreach ($addresses as [$method, $address]) {
            $page = $this->browser->request($method, $address, server: ['HTTP_ORIGIN' => 'http://localhost']);
            self::assertResponseStatusCodeSame(404);
            $said[] = $page->filter('title')->text();
        }

        return $said;
    }

    private function told(string $player): null|PlayerNotification
    {
        return array_find(
            self::getContainer()->get(GetNotifications::class)->forPlayer($player, 20),
            static fn (PlayerNotification $notification): bool => $notification->isBorrowRequestNotification(),
        );
    }

    private function push(string $player): string
    {
        $notification = $this->told($player);
        self::assertNotNull($notification);

        return json_encode(self::getContainer()->get(PushComposer::class)->forNotification($notification, Uuid::uuid7()->toString(), 'en'), JSON_THROW_ON_ERROR);
    }

    private function email(string $request, string $recipient): null|TemplatedEmail
    {
        $container = self::getContainer();
        $container->get(EntityManagerInterface::class)->clear();
        $mailer = new TestMailerSpy();
        $handler = new SendBorrowRequestEmailHandler(
            borrowRequestRepository: $container->get(BorrowRequestRepository::class),
            playerAccountEmail: $container->get(PlayerAccountEmail::class),
            emailPreferencesLinkGenerator: $container->get(EmailPreferencesLinkGenerator::class),
            unsubscribeUrl: $container->get(BorrowRequestEmailsUnsubscribeUrl::class),
            urlGenerator: $container->get(UrlGeneratorInterface::class),
            mailer: $mailer,
            translator: $container->get(TranslatorInterface::class),
            clock: $container->get(ClockInterface::class),
            secretPuzzleAccess: $container->get(SecretPuzzleAccess::class),
            getLibrariansAsks: $container->get(GetLibrariansAsks::class),
            playerRepository: $container->get(PlayerRepository::class),
        );
        $handler(new SendBorrowRequestEmail($request, $recipient));
        $email = $mailer->sent[0] ?? null;

        if ($email === null) {
            return null;
        }

        self::assertInstanceOf(TemplatedEmail::class, $email);
        (new BodyRenderer($container->get(Environment::class)))->render($email);

        return $email;
    }

    private function item(string $request, string $puzzle): string
    {
        $item = $this->database()->fetchOne('SELECT id FROM borrow_request_item WHERE request_id = :request AND puzzle_id = :puzzle', ['request' => $request, 'puzzle' => $puzzle]);
        self::assertIsString($item);

        return $item;
    }

    private function statusOf(string $item): mixed
    {
        return $this->database()->fetchOne('SELECT status FROM borrow_request_item WHERE id = :id', ['id' => $item]);
    }

    private function letLibrariansAnswer(bool $answer): void
    {
        $this->database()->executeStatement('UPDATE collection SET librarians_answer_requests = :answer WHERE id = :id', ['answer' => $answer ? 'true' : 'false', 'id' => $this->shelf]);
    }

    private function isOn(): bool
    {
        return $this->database()->fetchOne('SELECT librarians_answer_requests FROM collection WHERE id = :id', ['id' => $this->shelf]) === true;
    }

    private function makeLibrarian(string $player): void
    {
        $this->database()->insert('collection_librarian', ['id' => Uuid::uuid7()->toString(), 'collection_id' => $this->shelf, 'player_id' => $player, 'added_at' => TestClock::sqlParameter()]);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
