<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Stopwatch;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\StopwatchesToJoin;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * STOPWATCH_SAME_CLOCK on for admins: it asks who made the stopwatch and nobody else. So the whole way, from the list to the result, with
 * somebody who is no admin on the other phone - and a stopwatch of theirs, which stays what it was
 */
final class SameClockForAdminsTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;
    use StopwatchesToJoin;

    private const string ADMIN = PlayerFixture::PLAYER_ADMIN;
    private const string EVA = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string NO_ADMIN = PlayerFixture::PLAYER_REGULAR;
    private const string PASSWORD = 'same-clock-for-admins-password';
    private const array WINDOW = ['HTTP_TURBO_FRAME' => 'modal-frame'];
    private const array SAME_SITE = ['HTTP_ORIGIN' => 'http://localhost'];

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');
        $this->overrideFeatureFlagEnvValue('STOPWATCH_SAME_CLOCK', 'admins');
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testSomebodyElseDoesEverythingOnAnAdminsStopwatch(): void
    {
        $browser = self::createClient();
        self::assertFalse($this->database()->fetchOne('SELECT is_admin FROM player WHERE id = ?', [self::EVA]));
        [$admin, $eva] = [$this->of(self::ADMIN, 'name'), $this->of(self::EVA, 'name')];

        // On the list without a message, then the code
        TestingLogin::asPlayer($browser, self::ADMIN);
        $id = $this->addedOnANewOne($browser, self::EVA);
        self::assertCount(1, $browser->request('GET', '/en/stopwatch/' . $id)->filter('[data-controller="stopwatch-first-join"]'));
        $codeAt = $browser->request('GET', '/en/stopwatch-people/' . $id, server: self::WINDOW)->filter('[data-testid="stopwatch-show-code"]')->attr('href');
        $browser->request('POST', (string) $codeAt, ['_token' => 'csrf-token'], server: self::SAME_SITE);
        self::assertStringContainsString('<svg', (string) $browser->getResponse()->getContent());

        // A browser where nobody is signed in: sign in, and the same code is there again
        $address = '/s/' . $this->joinCodeOf($id);
        $email = $this->account(self::EVA);
        $browser->getCookieJar()->clear();
        $signIn = $browser->request('GET', $address)->filter('[data-testid="stopwatch-join-signed-out"] a')->first()->link();
        $back = $browser->click($signIn)->filter('input[name="return"]')->attr('value');
        $browser->request('POST', '/login', ['email' => $email, 'password' => self::PASSWORD, '_csrf_token' => 'csrf-token', 'return' => $back], server: self::SAME_SITE);
        self::assertResponseRedirects($address);
        $join = $browser->followRedirect()->filter('[data-testid="stopwatch-join"]');
        self::assertStringContainsString($admin . ' wants to puzzle with you', $join->text());
        $browser->request('POST', (string) $join->filter('form')->attr('action'), ['_token' => 'csrf-token'], server: self::SAME_SITE);
        self::assertResponseRedirects('/en/stopwatch/' . $id, 303);

        $page = $browser->followRedirect();
        self::assertSame('With ' . $admin, $page->filter('.swp-with__names')->text());
        self::assertCount(1, $page->filter('[data-stopwatch-target="startBtn"]'));
        self::assertCount(1, $page->filter('[data-stopwatch-target="late"]'));
        self::assertCount(0, $page->filter('[data-stopwatch-target="tapLag"]'), 'the measuring line is for admins');

        // Taps of both. Each one's Stop comes two minutes late once, and the other one keeps going
        $now = TestClock::milliseconds();
        $last = $this->tap($browser, $id, self::ADMIN, 'start', $now - 600_000, null);
        foreach ([[self::EVA, self::ADMIN, 300_000], [self::ADMIN, self::EVA, 120_000]] as [$late, $asked, $agoMs]) {
            $stop = $this->tap($browser, $id, $late, 'stop', $now - $agoMs, $last['tapId']);
            self::assertSame('paused', $stop['status']);
            self::assertEqualsWithDelta($agoMs, $stop['tapLateMs'], 2_000, 'more than ten seconds: the page asks');
            $last = $this->tap($browser, $id, $asked, 'continue', $now - $agoMs, $stop['tapId']);
            self::assertSame(['running', true], [$last['status'], $last['keepsGoing']]);
        }
        $end = $this->tap($browser, $id, self::EVA, 'stop', $now, $last['tapId']);
        self::assertSame(['paused', 600_000], [$end['status'], $end['totalMs']], 'no second is missing');

        // Saved by who joined, for both
        $save = '/en/save-stopwatch/' . $id;
        $form = $browser->request('GET', $save);
        self::assertResponseIsSuccessful();
        self::assertContains('#' . strtoupper($this->of(self::ADMIN, 'code')), $form->filter('input[name="group_players[]"]')->extract(['value']));
        $timeId = (string) $form->filter('input[name="time_id"]')->attr('value');
        $browser->request('POST', $save, [
            'puzzle_add_form' => [
                '_token' => (string) $form->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
                'mode' => 'speed_puzzling',
                'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
                'puzzle' => PuzzleFixture::PUZZLE_500_01,
                'timeHours' => '0',
                'timeMinutes' => '55',
                'timeSeconds' => '0',
                'finishedAt' => TestClock::now()->format('d.m.Y'),
            ],
            'time_id' => $timeId,
            'group_players' => ['#' . strtoupper($this->of(self::ADMIN, 'code'))],
        ]);
        self::assertResponseRedirects('/en/time-added/' . $timeId);

        TestingLogin::asPlayer($browser, self::ADMIN);
        $page = $browser->request('GET', '/en/stopwatch/' . $id);
        self::assertSame($eva . ' saved the result', $page->filter('.swp-with__when')->text());
        $browser->click($page->filter('.stopwatch-actions a')->link());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($eva, (string) $browser->getResponse()->getContent());
    }

    public function testSomebodyElsesOwnOneStaysAnOrdinaryOne(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::NO_ADMIN);
        $id = $this->addedOnANewOne($browser, self::EVA);

        self::assertCount(0, $browser->request('GET', '/en/stopwatch/' . $id)->filter('[data-controller="stopwatch-first-join"]'));
        self::assertCount(0, $browser->request('GET', '/en/stopwatch-people/' . $id, server: self::WINDOW)->filter('[data-testid="stopwatch-show-code"]'));
        $add = "/en/stopwatch-people/{$id}/add";
        self::assertCount(0, $browser->request('GET', $add, server: self::WINDOW)->filter('[data-swp-silent], [data-stopwatch-people-invites-value]'));

        // A name on the list, for an admin's phone too
        foreach ([self::EVA, self::ADMIN] as $player) {
            TestingLogin::asPlayer($browser, $player);
            $browser->request('GET', '/en/stopwatch/' . $id);
            self::assertResponseRedirects('/en/stopwatch');
        }

        // Somebody joins it the way it is today: everybody has their own clock
        TestingLogin::asPlayer($browser, self::NO_ADMIN);
        $form = $browser->request('GET', $add, server: self::WINDOW)->filter('#stopwatch-people');
        $browser->request('POST', $add, ['_token' => $form->filter('[name="_token"]')->attr('value'), 'stopwatch' => $id, 'kind' => 'each'], server: self::WINDOW);
        $browser->request('POST', "/en/stopwatch-people/{$id}/code", ['_token' => 'csrf-token'], server: self::SAME_SITE);
        $address = '/s/' . $this->joinCodeOf($id);
        TestingLogin::asPlayer($browser, self::EVA);
        $join = $browser->request('GET', $address)->filter('[data-testid="stopwatch-join"]');
        self::assertStringContainsString($this->of(self::NO_ADMIN, 'name') . ' starts for everybody', $join->text());
        $browser->request('POST', $address, ['_token' => 'csrf-token'], server: self::SAME_SITE);
        self::assertResponseRedirects('/en/stopwatch/' . $id, 303);
        self::assertCount(1, $browser->followRedirect()->filter('[data-testid="stopwatch-waiting"]'));
        self::assertSame('each', $this->database()->fetchOne('SELECT kind FROM stopwatch WHERE id = ?', [$id]));
    }

    /**
     * "Add people" on an empty stopwatch, as the window sends it
     */
    private function addedOnANewOne(KernelBrowser $browser, string $playerId): string
    {
        $address = '/en/stopwatch-people/new?puzzle=' . PuzzleFixture::PUZZLE_500_01;
        $form = $browser->request('GET', $address, server: self::WINDOW)->filter('#stopwatch-people');
        $id = (string) $form->filter('[name="stopwatch"]')->attr('value');
        $browser->request('POST', (string) $form->attr('action'), [
            '_token' => $form->filter('[name="_token"]')->attr('value'),
            'stopwatch' => $id,
            'kind' => 'own',
            'people' => ['#' . strtoupper($this->of($playerId, 'code'))],
        ], server: self::WINDOW);
        self::assertSame(['own', 1], array_values((array) $this->database()->fetchAssociative('SELECT kind, (SELECT COUNT(*) FROM stopwatch_person WHERE stopwatch_id = stopwatch.id) FROM stopwatch WHERE id = ?', [$id])));

        return $id;
    }

    /**
     * @return array{status: string, totalMs: int, tapId: string, tapLateMs: int, keepsGoing: bool}
     */
    private function tap(KernelBrowser $browser, string $id, string $playerId, string $action, int $atMs, null|string $on): array
    {
        TestingLogin::asPlayer($browser, $playerId);
        $browser->request('POST', "/api/stopwatch/{$id}/taps", server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['id' => Uuid::uuid7()->toString(), 'on' => $on, 'action' => $action, 'atMs' => $atMs]));
        self::assertResponseIsSuccessful();
        /** @var array{outcome: string, clock: array{status: string, totalMs: int, tapId: string, tapLateMs: int, keepsGoing: bool}} $answer */
        $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('counted', $answer['outcome']);

        return $answer['clock'];
    }

    /**
     * @return string the address to sign in with
     */
    private function account(string $playerId): string
    {
        $account = self::getContainer()->get(UserAccountRepository::class)->findByUserId($this->of($playerId, 'user_id'));
        self::assertNotNull($account);
        $account->changePassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        return $account->email;
    }

    private function of(string $playerId, string $column): string
    {
        $value = $this->database()->fetchOne("SELECT {$column} FROM player WHERE id = ?", [$playerId]);
        self::assertIsString($value);

        return $value;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
