<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Message\HideMonthRecapCard;
use SpeedPuzzling\Web\Message\MarkMonthRecapShared;
use SpeedPuzzling\Web\Message\TellMonthReady;
use SpeedPuzzling\Web\Message\TellPortionOfMonthReady;
use SpeedPuzzling\Web\Controller\MonthRecap\MonthRecapController;
use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\MonthRecapSeeding;
use SpeedPuzzling\Web\Tests\PushPhoneSeeding;
use SpeedPuzzling\Web\Tests\QuietNoticeTesting;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\QuietNotice;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/quiet-notices.md "Your month is ready". The times are UTC, the reader lives in Prague (an hour ahead).
 */
final class TellMonthReadyTest extends WebTestCase
{
    use MonthRecapSeeding;
    use PushPhoneSeeding;
    use QuietNoticeTesting;

    private string $reader = PlayerFixture::PLAYER_REGULAR;

    protected function setUp(): void
    {
        $this->browserOn('2026-12-20 12:00');
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE player SET country = 'cz', locale = 'en' WHERE id = ?", [$this->reader]);
        $database->delete('notification', ['player_id' => $this->reader]);
        self::seedPhone($this->reader);
        $this->answer(QuietNotice::MonthReady, true);
        $this->solvedOn('2026-12-14 10:00:00');
    }

    public function testToldOnceOnTheFirstMorning(): void
    {
        foreach (['2026-12-31 12:00', '2026-12-31 23:30', '2027-01-01 07:59'] as $early) {
            $this->itIs($early);
            self::assertSame(0, $this->runJob(new TellMonthReady()), $early);
        }

        $this->itIs('2027-01-01 08:00');
        self::assertSame(1, $this->runJob(new TellMonthReady()));
        self::assertSame(['Your December is ready'], $this->said(NotificationType::MonthReady));
        self::assertSame('/en/my-month/2026-12', $this->lines(NotificationType::MonthReady)[0]->attr('href'));
        self::assertSame(1, $this->unread());

        $pushes = $this->pushes();
        self::assertCount(1, $pushes);
        self::assertSame(['Your month in puzzles', 'Your December is ready', PushCategory::MonthReady], [$pushes[0]->title, $pushes[0]->body, $pushes[0]->category]);
        self::assertStringStartsWith('/en/my-month/2026-12?', $pushes[0]->path);

        foreach (['2027-01-01 08:05', '2027-01-02 08:00', '2027-01-03 20:00', '2027-01-31 12:00', '2027-02-01 12:00'] as $later) {
            $this->itIs($later);
            self::assertSame(0, $this->runJob(new TellMonthReady()), "$later: once, and nothing without a solve in January");
        }

        // The next month with something in it: a line of its own
        $this->solvedOn('2027-02-10 10:00:00');
        $this->itIs('2027-03-02 12:00');
        self::assertSame(1, $this->runJob(new TellMonthReady()));
        self::assertSame(['Your February is ready', 'Your December is ready'], $this->said(NotificationType::MonthReady));
    }

    #[DataProvider('provideMoments')]
    public function testOnlyOnTheFirstDaysAndByDay(string $now, null|string $timezone, null|string $country, int $told): void
    {
        self::getContainer()->get(Connection::class)->update('player', ['timezone' => $timezone, 'country' => $country], ['id' => $this->reader]);
        $this->itIs($now);

        self::assertSame($told, $this->runJob(new TellMonthReady()));

        if ($told === 1) {
            self::assertSame(['Your December is ready'], $this->said(NotificationType::MonthReady));
        }
    }

    /**
     * @return iterable<string, array{string, null|string, null|string, int}> UTC now, time zone, country, told
     */
    public static function provideMoments(): iterable
    {
        yield 'the evening of the third' => ['2027-01-03 20:59', 'Europe/Prague', 'cz', 1];
        yield 'the night after it' => ['2027-01-03 21:00', 'Europe/Prague', 'cz', 0];
        yield 'the fourth' => ['2027-01-04 09:00', 'Europe/Prague', 'cz', 0];
        yield 'nine in the morning on Kiritimati, still December here' => ['2026-12-31 19:00', 'Pacific/Kiritimati', null, 1];
        yield 'the third in Honolulu, the fourth here' => ['2027-01-04 07:00', 'Pacific/Honolulu', null, 1];
        yield 'no zone: the country\'s' => ['2027-01-01 08:00', null, 'cz', 1];
        yield 'nothing known, still December somewhere' => ['2027-01-01 11:59', null, null, 0];
        yield 'nothing known, January everywhere' => ['2027-01-01 12:00', null, null, 1];
    }

    /**
     * A second run beside the first one read the same people before the first one told them
     */
    public function testNobodyTwiceByTwoRuns(): void
    {
        self::assertContains(HandledOutsideTransaction::class, class_implements(TellMonthReady::class));
        $this->itIs('2027-01-01 08:00');
        self::assertSame(1, $this->runJob(new TellPortionOfMonthReady([$this->reader])));
        self::assertSame(0, $this->runJob(new TellPortionOfMonthReady([$this->reader])));
        self::assertSame(0, $this->runJob(new TellMonthReady()));
        self::assertSame(1, $this->unread());
    }

    public function testNotToldOnceItWasSwitchedOffMeanwhile(): void
    {
        $this->itIs('2027-01-01 08:00');
        $this->answer(QuietNotice::MonthReady, false);
        self::assertSame(0, $this->runJob(new TellPortionOfMonthReady([$this->reader])));
    }

    public function testNextTimeIsTheNextMonth(): void
    {
        $this->itIs('2027-01-01 00:10');
        $this->answer(QuietNotice::MonthReady, false);
        $this->answer(QuietNotice::MonthReady, true);
        $this->solvedOn('2027-01-10 10:00:00');
        $this->itIs('2027-01-02 12:00');
        self::assertSame(0, $this->runJob(new TellMonthReady()), 'just seen');

        $this->itIs('2027-02-01 12:00');
        self::assertSame(1, $this->runJob(new TellMonthReady()));
        self::assertSame(['Your January is ready'], $this->said(NotificationType::MonthReady));

        $this->answer(QuietNotice::MonthReady, false);
        $this->solvedOn('2027-02-10 10:00:00');
        $this->itIs('2027-03-01 12:00');
        self::assertSame(0, $this->runJob(new TellMonthReady()));
    }

    /** The card did its work: no notice, and the one told before is gone from the list, the number and the phone */
    #[DataProvider('provideAnswers')]
    public function testNothingOnceTheCardWasHiddenOrShared(string $answer): void
    {
        $month = MonthRecapController::monthOf('2026-12');
        $done = $answer === 'hidden' ? new HideMonthRecapCard($this->reader, $month) : new MarkMonthRecapShared($this->reader, $month);
        $this->itIs('2027-01-01 08:00');
        self::assertSame(1, $this->runJob(new TellMonthReady()));
        self::getContainer()->get(MessageBusInterface::class)->dispatch($done);
        self::assertSame([], $this->said(NotificationType::MonthReady));
        self::assertSame(0, $this->unread());
        self::assertSame([], $this->pushes());

        self::getContainer()->get(Connection::class)->delete('notification', ['player_id' => $this->reader]);
        self::assertSame(0, $this->runJob(new TellMonthReady()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAnswers(): iterable
    {
        yield 'hidden' => ['hidden'];
        yield 'shared' => ['shared'];
    }
}
