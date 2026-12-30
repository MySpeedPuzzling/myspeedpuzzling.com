<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AskToBorrowPuzzles;
use SpeedPuzzling\Web\Message\SendBorrowRequestEmail;
use SpeedPuzzling\Web\Message\WithdrawBorrowRequest;
use SpeedPuzzling\Web\MessageHandler\SendBorrowRequestEmailHandler;
use SpeedPuzzling\Web\Query\GetLibrariansAsks;
use SpeedPuzzling\Web\Repository\BorrowRequestRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\BorrowRequest\BorrowRequestEmailsUnsubscribeUrl;
use SpeedPuzzling\Web\Services\EmailPreferencesLinkGenerator;
use SpeedPuzzling\Web\Services\PlayerAccountEmail;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Tests\BorrowSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bridge\Twig\Mime\BodyRenderer;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The e-mail to the owner about a borrow request (docs/features/wishlist-availability.md): read fresh, on the
 * notifications stream with a one-click unsubscribe; nothing when switched off or nothing waits any more.
 */
final class SendBorrowRequestEmailHandlerTest extends KernelTestCase
{
    use BorrowSeeding;

    private const string ASKER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string OWNER = PlayerFixture::PLAYER_REGULAR;

    private TestMailerSpy $mailer;
    private SendBorrowRequestEmailHandler $handler;
    private string $requestId;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->mailer = new TestMailerSpy();
        $this->handler = new SendBorrowRequestEmailHandler(
            borrowRequestRepository: $container->get(BorrowRequestRepository::class),
            playerAccountEmail: $container->get(PlayerAccountEmail::class),
            emailPreferencesLinkGenerator: $container->get(EmailPreferencesLinkGenerator::class),
            unsubscribeUrl: $container->get(BorrowRequestEmailsUnsubscribeUrl::class),
            urlGenerator: $container->get(UrlGeneratorInterface::class),
            mailer: $this->mailer,
            translator: $container->get(TranslatorInterface::class),
            clock: $container->get(ClockInterface::class),
            secretPuzzleAccess: $container->get(SecretPuzzleAccess::class),
            getLibrariansAsks: $container->get(GetLibrariansAsks::class),
            playerRepository: $container->get(PlayerRepository::class),
        );

        // PLAYER_WITH_FAVORITES follows PLAYER_REGULAR
        $puzzle = $this->seedPuzzle(1000, 'Lighthouse at Dusk');
        $this->seedCollectionVisibility(self::OWNER, true);
        $this->seedOwned(self::OWNER, $puzzle);
        $this->seedWished(self::ASKER, $puzzle);

        $container->get(MessageBusInterface::class)->dispatch(new AskToBorrowPuzzles(Uuid::uuid7()->toString(), self::ASKER, [self::OWNER => [$puzzle]], [self::OWNER => 'Saturday?']));

        $requestId = $container->get(Connection::class)->fetchOne('SELECT id FROM borrow_request WHERE asker_id = :asker', ['asker' => self::ASKER]);
        self::assertIsString($requestId);
        $this->requestId = $requestId;
    }

    public function testTheOwnerGetsAnEmailNamingWhoAsksAndWhichPuzzles(): void
    {
        ($this->handler)(new SendBorrowRequestEmail($this->requestId));

        self::assertCount(1, $this->mailer->sent);
        $email = $this->mailer->sent[0];
        self::assertInstanceOf(TemplatedEmail::class, $email);
        self::assertSame(PlayerFixture::PLAYER_REGULAR_EMAIL, $email->getTo()[0]->getAddress());
        self::assertSame('emails/borrow_request.html.twig', $email->getHtmlTemplate());
        self::assertSame('notifications', $email->getHeaders()->get('X-Transport')?->getBodyAsString());
        self::assertStringContainsString('/borrow-request-emails/unsubscribe/' . self::OWNER, (string) $email->getHeaders()->get('List-Unsubscribe')?->getBodyAsString());
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, (string) $email->getSubject());

        $context = $email->getContext();
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $context['askerName']);
        self::assertSame('Saturday?', $context['note']);
        self::assertSame([['image' => null, 'name' => 'Lighthouse at Dusk', 'pieces' => 1000, 'brand' => null]], $context['puzzles']);
        self::assertIsString($context['answerUrl']);
        self::assertStringContainsString('/borrow-requests/' . $this->requestId, $context['answerUrl']);
    }

    /**
     * Sent late: a round hid the puzzle after it was asked for
     */
    public function testAPuzzleHiddenMeanwhileIsNotNamed(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE puzzle SET hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '3 days', approved = false WHERE name = 'Lighthouse at Dusk'");
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();

        ($this->handler)(new SendBorrowRequestEmail($this->requestId));

        self::assertCount(1, $this->mailer->sent, 'The owner still learns that somebody asks');
        $email = $this->mailer->sent[0];
        self::assertInstanceOf(TemplatedEmail::class, $email);
        self::assertSame([['image' => null, 'name' => 'Secret puzzle', 'pieces' => null, 'brand' => null]], $email->getContext()['puzzles']);
        (new BodyRenderer(self::getContainer()->get(Environment::class)))->render($email);
        $html = (string) $email->getHtmlBody();
        self::assertStringContainsString('Secret puzzle', $html);
        self::assertStringNotContainsString('1000 pieces', $html);
        self::assertStringNotContainsString('Lighthouse', $html);
    }

    public function testNothingWhenTheOwnerSwitchedTheseEmailsOff(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET borrow_request_emails = false WHERE id = :id', ['id' => self::OWNER]);
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();

        ($this->handler)(new SendBorrowRequestEmail($this->requestId));

        self::assertSame([], $this->mailer->sent);
    }

    public function testNothingWhenTheAskerWithdrewMeanwhile(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new WithdrawBorrowRequest($this->requestId, self::ASKER));

        ($this->handler)(new SendBorrowRequestEmail($this->requestId));

        self::assertSame([], $this->mailer->sent);
    }
}
