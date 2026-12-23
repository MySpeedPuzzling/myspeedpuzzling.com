<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\OnlineVenue;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineVenue;
use SpeedPuzzling\Web\Entity\Organization;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueAttempts;
use SpeedPuzzling\Web\Value\VenueAttempt;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * The online venue's limits (docs/features/online-competitions/venue.md §3) with small factories of their own: a hall
 * behind one address checks in, a guesser does not go on, the venue's own count refuses nobody, and a closed venue says
 * nothing about the passcode. The real numbers are config/packages/rate_limiter.php's.
 */
final class OnlineVenueAttemptsTest extends TestCase
{
    private const string PASSCODE = 'Tulip 7';

    public function testAHallBehindOneAddressIsNotHeldBackByTheWrongPasscodeLimit(): void
    {
        $attempts = $this->attempts(wrong: 2, all: 100, venue: 100);
        $venue = $this->venue();

        for ($person = 0; $person < 50; $person++) {
            self::assertSame(VenueAttempt::Passed, $attempts->attempt($venue, self::PASSCODE, '203.0.113.7'));
        }

        self::assertSame(VenueAttempt::Door, $attempts->attempt($venue, 'wrong', '203.0.113.7'));
        self::assertSame(VenueAttempt::Passed, $attempts->attempt($venue, self::PASSCODE, '203.0.113.7'));
    }

    public function testAGuesserWaitsAlsoWithTheRightPasscodeAndNobodyElseDoes(): void
    {
        $attempts = $this->attempts(wrong: 2, all: 100, venue: 100);
        $venue = $this->venue();

        self::assertSame(VenueAttempt::Door, $attempts->attempt($venue, 'one', '203.0.113.7'));
        self::assertSame(VenueAttempt::Door, $attempts->attempt($venue, 'two', '203.0.113.7'));
        self::assertSame(VenueAttempt::TooMany, $attempts->attempt($venue, 'three', '203.0.113.7'));
        // Otherwise the answer would tell them they found it
        self::assertSame(VenueAttempt::TooMany, $attempts->attempt($venue, self::PASSCODE, '203.0.113.7'));
        self::assertSame(VenueAttempt::Passed, $attempts->attempt($venue, self::PASSCODE, '203.0.113.8'));
    }

    public function testManyCheckInsFromOneAddressEndSomewhere(): void
    {
        $attempts = $this->attempts(wrong: 2, all: 3, venue: 100);
        $venue = $this->venue();

        for ($person = 0; $person < 3; $person++) {
            self::assertSame(VenueAttempt::Passed, $attempts->attempt($venue, self::PASSCODE, '203.0.113.7'));
        }

        self::assertSame(VenueAttempt::TooMany, $attempts->attempt($venue, self::PASSCODE, '203.0.113.7'));
    }

    public function testGuessingFromManyAddressesIsReportedOnceAndLocksNobodyOut(): void
    {
        $warnings = new class extends AbstractLogger {
            /** @var list<string> */
            public array $levels = [];

            /**
             * @param array<mixed> $context
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->levels[] = is_string($level) ? $level : 'unknown';
            }
        };
        $attempts = $this->attempts(wrong: 2, all: 100, venue: 3, logger: $warnings);
        $venue = $this->venue();

        for ($address = 1; $address <= 10; $address++) {
            self::assertSame(VenueAttempt::Door, $attempts->attempt($venue, 'wrong', '198.51.100.' . $address));
        }

        self::assertSame(['warning'], $warnings->levels);
        self::assertSame(VenueAttempt::Passed, $attempts->attempt($venue, self::PASSCODE, '203.0.113.7'));
    }

    public function testAClosedVenueAnswersEveryPasscodeTheSameHoweverOften(): void
    {
        $attempts = $this->attempts(wrong: 2, all: 100, venue: 100);
        $venue = $this->venue(open: false);

        foreach ([self::PASSCODE, 'wrong'] as $passcode) {
            for ($i = 0; $i < 5; $i++) {
                self::assertSame(VenueAttempt::Door, $attempts->attempt($venue, $passcode, '203.0.113.7'));
            }
        }

        // Who typed it too early is not a guesser once the organiser opens
        self::assertSame(VenueAttempt::Passed, $attempts->attempt($this->venue(), self::PASSCODE, '203.0.113.7'));
    }

    /**
     * A late time (venue-parts.md §5 "As built: late times"): closing check-in stops only new arrivals, so the passcode
     * opens "Send your time" while check-in is closed - and a guesser there is counted and stopped as at an open door
     */
    public function testALateTimeIgnoresAClosedCheckInAndAGuesserThereStillWaits(): void
    {
        $attempts = $this->attempts(wrong: 2, all: 100, venue: 100);
        $closed = $this->venue(open: false);

        self::assertSame(VenueAttempt::Passed, $attempts->attemptLateTime($closed, self::PASSCODE, '203.0.113.7'));
        self::assertSame(VenueAttempt::Door, $attempts->attempt($closed, self::PASSCODE, '203.0.113.7'), 'a check-in stays refused');

        self::assertSame(VenueAttempt::Door, $attempts->attemptLateTime($closed, 'one', '203.0.113.8'));
        self::assertSame(VenueAttempt::Door, $attempts->attemptLateTime($closed, 'two', '203.0.113.8'));
        self::assertSame(VenueAttempt::TooMany, $attempts->attemptLateTime($closed, 'three', '203.0.113.8'));
        self::assertSame(VenueAttempt::TooMany, $attempts->attemptLateTime($closed, self::PASSCODE, '203.0.113.8'));
        self::assertSame(VenueAttempt::Passed, $attempts->attemptLateTime($closed, self::PASSCODE, '203.0.113.9'));
    }

    public function testADeviceThatNamesPartnersAgainAndAgainStopsAloneAndAnAddressEndsSomewhere(): void
    {
        $attempts = $this->attempts(wrong: 100, all: 100, venue: 100, partners: 2, partnersOfAddress: 4, partnersUnknown: 3);

        self::assertTrue($attempts->namesPartners(null, 'phone-a', '203.0.113.7'));
        self::assertTrue($attempts->namesPartners(null, 'phone-a', '203.0.113.7'));

        for ($i = 0; $i < 5; $i++) {
            self::assertFalse($attempts->namesPartners(null, 'phone-a', '203.0.113.7'));
        }

        // The hall around it goes on: the refused tries took nothing from the address
        self::assertTrue($attempts->namesPartners(null, 'phone-b', '203.0.113.7'));
        self::assertTrue($attempts->namesPartners('a-player', null, '203.0.113.7'));
        self::assertFalse($attempts->namesPartners(null, 'phone-c', '203.0.113.7'), 'New devices of one address end as well');
        self::assertTrue($attempts->namesPartners(null, 'phone-d', '203.0.113.8'));

        // No device number of ours and no account: a room of their own, the devices we know are not in it
        for ($i = 0; $i < 3; $i++) {
            self::assertTrue($attempts->namesPartners(null, null, '203.0.113.9'));
        }

        self::assertFalse($attempts->namesPartners(null, null, '203.0.113.9'));
        self::assertTrue($attempts->namesPartners(null, 'phone-e', '203.0.113.9'));
    }

    /**
     * With the numbers of config/packages/rate_limiter.php, everybody behind one address, within one window - harder than
     * the hall's quarter of an hour: teams of four where all four check in themselves and the first one names the others
     */
    public function testAHallOfAHundredAndFiftyGetsInWithItsPartnersNextToAPrankster(): void
    {
        $attempts = $this->attempts(wrong: 30, all: 300, venue: 1500);

        // One device that does nothing else: ten forms of ten new people each
        for ($form = 0; $form < 11; $form++) {
            self::assertSame($form < 10, $attempts->namesPartners(null, 'prankster', '203.0.113.7'));
            $form < 10 && $attempts->partnersCame('203.0.113.7', 11);
        }

        for ($person = 0; $person < 150; $person++) {
            self::assertTrue($attempts->namesPartners(null, 'phone-' . $person, '203.0.113.7'), (string) $person);
            $attempts->partnersCame('203.0.113.7', $person % 4 === 0 ? 4 : 1);
        }
    }

    /**
     * A script with a new device number each time: the people of its address end, nobody else's check-in is refused for it
     */
    public function testNewDeviceNumbersDoNotMakePeopleWithoutEnd(): void
    {
        $attempts = $this->attempts(wrong: 30, all: 300, venue: 1500);
        $made = 0;

        for ($form = 0; $form < 100; $form++) {
            self::assertTrue($attempts->namesPartners(null, 'made-up-' . $form, '203.0.113.7'));
            $new = min(10, $attempts->roomForNewPeople('203.0.113.7'));
            $attempts->partnersCame('203.0.113.7', 1 + $new);
            $made += $new;
        }

        self::assertSame(364, $made, '400 with the 36 who sent the forms');
        self::assertSame(0, $attempts->roomForNewPeople('203.0.113.7'));
        self::assertSame(400, $attempts->roomForNewPeople('203.0.113.8'));
    }

    public function testAnAddressOfIpv6IsItsNetwork(): void
    {
        self::assertSame('203.0.113.7', OnlineVenueAttempts::addressOf('203.0.113.7'));
        self::assertSame(
            OnlineVenueAttempts::addressOf('2001:db8:1:2:aaaa::1'),
            OnlineVenueAttempts::addressOf('2001:db8:1:2:bbbb:cccc:dddd:eeee'),
        );
        self::assertNotSame(OnlineVenueAttempts::addressOf('2001:db8:1:2::1'), OnlineVenueAttempts::addressOf('2001:db8:1:3::1'));
        self::assertSame('unknown', OnlineVenueAttempts::addressOf(null));
    }

    /**
     * The policy production uses - the warning is said once per window only with a fixed one
     */
    private function policyOf(string $limiter): string
    {
        $config = (string) file_get_contents(__DIR__ . '/../../../config/packages/rate_limiter.php');
        self::assertSame(1, preg_match("/'{$limiter}' => \\[\\s*'policy' => '(\\w+)'/", $config, $matches));
        self::assertSame('fixed_window', $matches[1]);

        return $matches[1];
    }

    private static function limitOf(string $limiter): int
    {
        $config = (string) file_get_contents(__DIR__ . '/../../../config/packages/rate_limiter.php');
        self::assertSame(1, preg_match("/'{$limiter}' => \\[[^]]*'limit' => (\\d+),\\s*'interval' => '10 minutes'/", $config, $matches));

        return (int) $matches[1];
    }

    private function attempts(int $wrong, int $all, int $venue, null|AbstractLogger $logger = null, null|int $partners = null, null|int $partnersOfAddress = null, null|int $partnersUnknown = null): OnlineVenueAttempts
    {
        $storage = new InMemoryStorage();
        $factory = static fn (string $id, int $limit, string $policy = 'sliding_window'): RateLimiterFactory => new RateLimiterFactory(
            ['id' => $id, 'policy' => $policy, 'limit' => $limit, 'interval' => '10 minutes'],
            $storage,
        );

        return new OnlineVenueAttempts($factory('wrong', $wrong), $factory('ip', $all), $factory('venue', $venue, $this->policyOf('online_venue_venue')), $factory('partners', $partners ?? self::limitOf('online_venue_partners')), $factory('unknown', $partnersUnknown ?? self::limitOf('online_venue_partners_unknown')), $factory('partners_ip', $partnersOfAddress ?? self::limitOf('online_venue_partners_ip')), $factory('people', self::limitOf('online_venue_partners_people')), $logger ?? new NullLogger());
    }

    private function venue(bool $open = true): OnlineVenue
    {
        $now = new DateTimeImmutable('2026-12-17 12:00:00');
        $venue = new OnlineVenue(
            id: Uuid::uuid7(),
            organization: new \ReflectionClass(Organization::class)->newInstanceWithoutConstructor(),
            slug: 'riverbend',
            passcode: self::PASSCODE,
            createdAt: $now,
            passcodeChangedAt: $now,
        );

        if ($open) {
            $venue->open();
        }

        return $venue;
    }
}
