<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\GuestRegistrationMemo;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\GuestRegistrationForm;
use SpeedPuzzling\Web\Value\RegistrationNamedPerson;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * docs/features/competitions-management/registration.md "Without an account" step 2 - what the pages do with it is
 * GuestRegistrationControllerTest's
 */
final class GuestRegistrationMemoTest extends TestCase
{
    private const string EVENT = '018d0004-0000-0000-0000-00000000000A';

    private MockClock $clock;
    private ArrayAdapter $cache;
    private GuestRegistrationMemo $memo;
    private Request $browser;

    protected function setUp(): void
    {
        $this->clock = new MockClock(TestClock::now());
        $this->cache = new ArrayAdapter(clock: $this->clock);
        $this->memo = new GuestRegistrationMemo($this->cache);
        $session = new Session(new MockArraySessionStorage());
        $this->browser = Request::create('/', cookies: [$session->getName() => 'known']);
        $this->browser->setSession($session);
    }

    public function testTheSessionHoldsNothingThePersonTypedAndTheCacheOnlyForADay(): void
    {
        $this->memo->rememberSent($this->browser, self::EVENT, $this->form(), isAsked: true);
        $this->memo->startAnew($this->browser, 'another-event', $this->form()->withoutEmail());

        $session = (string) json_encode($this->browser->getSession()->all());
        self::assertStringNotContainsString('Robin', $session);
        self::assertStringNotContainsString('robin@example.com', $session);

        $this->clock->modify('+23 hours');
        self::assertSame('robin@example.com', $this->memo->sentForm($this->browser, self::EVENT)?->email);
        self::assertTrue($this->memo->isAsked($this->browser, self::EVENT));

        $this->clock->modify('+61 minutes');
        self::assertNull($this->memo->sentForm($this->browser, self::EVENT));
        self::assertFalse($this->memo->isAsked($this->browser, self::EVENT));
        self::assertNull($this->memo->takeStart($this->browser, 'another-event'));
    }

    public function testOneBrowserRemembersTheLastFiveEvents(): void
    {
        foreach (['1', '2', '3', '1', '4', '5', '6'] as $event) {
            $this->memo->rememberSent($this->browser, $event, $this->form(), isAsked: true);
        }

        $remembered = array_filter(['1', '2', '3', '4', '5', '6'], fn (string $event): bool => $this->memo->sentForm($this->browser, $event) !== null);
        self::assertSame(['1', '3', '4', '5', '6'], array_values($remembered));
        self::assertCount(5, $this->entriesWithTheAddress());
    }

    public function testStartedAnewOrSignedInNothingIsLeftOfThem(): void
    {
        $this->memo->rememberSent($this->browser, self::EVENT, $this->form(), isAsked: true);
        $this->memo->startAnew($this->browser, self::EVENT, $this->form()->withoutEmail());
        self::assertSame([], $this->entriesWithTheAddress());

        // The form begins with the rest, once
        self::assertSame(['Robin Reed', ''], [$this->memo->takeStart($this->browser, self::EVENT)?->name, $this->memo->takeStart($this->browser, self::EVENT)->name ?? '']);

        $this->memo->rememberSent($this->browser, self::EVENT, $this->form(), isAsked: true);
        $this->memo->startAnew($this->browser, 'another-event', $this->form());
        $this->memo->forgetAll($this->browser);
        self::assertSame([], $this->cache->getValues());
        self::assertSame([], $this->browser->getSession()->all());
    }

    public function testAnEntryTheCacheLostIsNothingRemembered(): void
    {
        $this->memo->rememberSent($this->browser, self::EVENT, $this->form(), isAsked: true);
        $this->cache->clear();

        self::assertNull($this->memo->sentForm($this->browser, self::EVENT));
        self::assertNull($this->memo->takeStart($this->browser, self::EVENT));
        $this->memo->rememberSent($this->browser, self::EVENT, $this->form(), isAsked: false);
        self::assertFalse($this->memo->isAsked($this->browser, self::EVENT));
        self::assertNotNull($this->memo->sentForm($this->browser, self::EVENT));
    }

    /** Kept unchecked, a robot's too: never more of an answer than a question takes */
    public function testTheAnswersComeBackWithTheFormAndNoLongerThanTheyMayBe(): void
    {
        $question = '018d0005-0000-0000-0000-000000000002';
        $answer = new RegistrationOwnAnswer(str_repeat('é', 5000), ['018d0005-0000-0000-0000-000000000003'], RegistrationNamedPerson::typed('Kim', str_repeat('n', 500)));
        $form = new GuestRegistrationForm('Robin Reed', 'robin@example.com', '', [], '', ownAnswers: new RegistrationOwnAnswers([$question => $answer]));
        $this->memo->rememberSent($this->browser, self::EVENT, $form, isAsked: true);
        $this->memo->startAnew($this->browser, 'another-event', $form->withoutEmail());
        $kept = new RegistrationOwnAnswers([$question => new RegistrationOwnAnswer(
            str_repeat('é', RegistrationQuestion::LONG_TEXT_MAX_LENGTH),
            $answer->optionIds,
            RegistrationNamedPerson::typed('Kim', str_repeat('n', RegistrationQuestion::PERSON_NAME_MAX_LENGTH)),
        )]);

        self::assertEquals($kept, $this->memo->sentForm($this->browser, self::EVENT)?->ownAnswers);
        self::assertEquals($kept, $this->memo->takeStart($this->browser, 'another-event')?->ownAnswers);
    }

    private function form(): GuestRegistrationForm
    {
        return new GuestRegistrationForm('Robin Reed', 'robin@example.com', 'ca', ['018d0005-0000-0000-0000-000000000001'], '');
    }

    /**
     * @return array<string> what is really in the cache
     */
    private function entriesWithTheAddress(): array
    {
        return array_filter(array_map(serialize(...), $this->cache->getValues()), static fn (string $value): bool => str_contains($value, 'robin@example.com'));
    }
}
