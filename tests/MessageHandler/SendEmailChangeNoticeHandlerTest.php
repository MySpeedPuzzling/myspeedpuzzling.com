<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Message\SendEmailChangeNotice;
use SpeedPuzzling\Web\MessageHandler\SendEmailChangeNoticeHandler;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class SendEmailChangeNoticeHandlerTest extends KernelTestCase
{
    private const string TOKEN = 'abababababababababababababababababababababababababababababababab';

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function locales(): iterable
    {
        yield 'en' => ['en', 'Your MySpeedPuzzling e-mail address was changed', 'Your MySpeedPuzzling e-mail address was changed back'];
        yield 'cs' => ['cs', 'E-mailová adresa tvého účtu MySpeedPuzzling se změnila', 'E-mailová adresa tvého účtu MySpeedPuzzling se vrátila na původní'];
        yield 'de' => ['de', 'Die E-Mail-Adresse deines MySpeedPuzzling-Kontos wurde geändert', 'Die E-Mail-Adresse deines MySpeedPuzzling-Kontos wurde zurückgeändert'];
        yield 'es' => ['es', 'Se ha cambiado la dirección de correo de tu cuenta de MySpeedPuzzling', 'La dirección de correo de tu cuenta de MySpeedPuzzling ha vuelto a la anterior'];
        yield 'fr' => ['fr', 'L\'adresse e-mail de votre compte MySpeedPuzzling a été changée', 'L\'adresse e-mail de votre compte MySpeedPuzzling a été rétablie'];
        yield 'ja' => ['ja', 'MySpeedPuzzlingアカウントのメールアドレスが変更されました', 'MySpeedPuzzlingアカウントのメールアドレスが元に戻されました'];
    }

    #[DataProvider('locales')]
    public function testItSaysWhatHappenedInTheOwnersLanguage(string $locale, string $changed, string $changedBack): void
    {
        self::bootKernel();
        $userId = $this->player($locale);

        $email = $this->send(new SendEmailChangeNotice($userId, 'a&b@example.com', 'somebody.else@example.org', TestClock::now(), self::TOKEN));
        $body = (string) $email->getHtmlBody();
        self::assertSame($changed, $email->getSubject());
        self::assertSame('a&b@example.com', $email->getTo()[0]->getAddress());
        self::assertSame('transactional', $email->getHeaders()->get('X-Transport')?->getBodyAsString());
        self::assertStringContainsString('/undo-email-change/' . self::TOKEN, $body);
        self::assertStringContainsString('a&amp;b@example.com', $body);
        self::assertStringNotContainsString('somebody.else@example.org', $body, 'The old mailbox may be a stranger\'s by now');
        self::assertStringContainsString('@example.org', $body);
        self::assertStringNotContainsString('email_changed', $body);
        self::assertStringNotContainsString('%', strip_tags((string) preg_replace('~<style.*?</style>~s', '', $body)), 'A value is missing');

        $email = $this->send(new SendEmailChangeNotice($userId, 'loses@example.com', 'owner@example.org', TestClock::now(), null));
        $body = (string) $email->getHtmlBody();
        self::assertSame($changedBack, $email->getSubject());
        self::assertStringNotContainsString('/undo-email-change/', $body, 'No link that would start it all over');
        $contact = self::getContainer()->get(UrlGeneratorInterface::class)->generate('contact', ['_locale' => $locale], UrlGeneratorInterface::ABSOLUTE_URL);
        self::assertStringContainsString('href="' . $contact . '"', $body, 'Where to write to us');
        self::assertStringNotContainsString('email_changed', $body);
        self::assertStringNotContainsString('%', strip_tags((string) preg_replace('~<style.*?</style>~s', '', $body)), 'A value is missing');
    }

    private function send(SendEmailChangeNotice $notice): Email
    {
        $before = count(self::getMailerMessages());
        self::getContainer()->get(SendEmailChangeNoticeHandler::class)($notice);
        $messages = self::getMailerMessages();
        self::assertCount($before + 1, $messages);
        $email = $messages[$before];
        self::assertInstanceOf(Email::class, $email);

        return $email;
    }

    private function player(string $locale): string
    {
        $userId = 'msp|' . Uuid::uuid7()->toString();
        $player = new Player(Uuid::uuid7(), 'EC' . bin2hex(random_bytes(3)), $userId, null, TestClock::now());
        $player->changeLocale($locale);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($player);
        $entityManager->flush();

        return $userId;
    }
}
