<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Sentry;

use Ramsey\Uuid\Uuid;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\SentryBundle\Integration\RequestFetcher;
use Sentry\SentryBundle\Sentry;
use Sentry\SentrySdk;
use Sentry\Stacktrace;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRegistrationAnswer;
use SpeedPuzzling\Web\Entity\CompetitionRegistrationQuestion;
use SpeedPuzzling\Web\Message\AddTeamPlaceName;
use SpeedPuzzling\Web\Message\AnswerForTeammate;
use SpeedPuzzling\Web\Message\ApplyParticipantSheetChanges;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Message\ChangeGuestRegistration;
use SpeedPuzzling\Web\Message\ChangeGuestRegistrationAnswers;
use SpeedPuzzling\Web\Message\ChangeRegistrationAnswers;
use SpeedPuzzling\Web\Message\ChangeRegistrationPhone;
use SpeedPuzzling\Web\Message\ChangeTeamPlaceName;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\DeclineTeamPlace;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\NameWholeTeam;
use SpeedPuzzling\Web\Message\RenameGuestRegistration;
use SpeedPuzzling\Web\Message\RequestGuestRegistration;
use SpeedPuzzling\Web\Message\RewriteWaitingTeam;
use SpeedPuzzling\Web\Results\PersonsRegistrationQuestions;
use SpeedPuzzling\Web\Results\RegistrationQuestionAsked;
use SpeedPuzzling\Web\Results\RegistrationQuestionField;
use SpeedPuzzling\Web\Services\Sentry\GenericObjectSerializer;
use SpeedPuzzling\Web\Services\Sentry\RegistrationSentryScrubber;
use SpeedPuzzling\Web\Services\Sentry\SentryBeforeSend;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestDouble\TracedSentry;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
use SpeedPuzzling\Web\Value\RegistrationNamedPerson;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\RegistrationPhoneQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\RegistrationQuestions;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\SheetChangeField;
use SpeedPuzzling\Web\Value\SheetChangeGroup;
use SpeedPuzzling\Web\Value\TeamToRegister;
use SpeedPuzzling\Web\Value\WholeTeamActor;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * Nothing typed into a form that registers somebody to an event reaches Sentry
 * (docs/features/competitions-management/registration.md "Who gets my data?").
 */
final class RegistrationSentryScrubberTest extends WebTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
    private const string TYPED = 'Wilhelmina Typed-Here';
    private const string EMAIL = 'typed-here@example.com';
    private const string PHONE = '012 345 678';

    private const array ROUTES = ['guest_registration', 'guest_registration_link', 'join_competition', 'choose_registration_rounds', 'my_registration', 'my_whole_team', 'guest_registration_link_team', 'participants_sheet_changes'];

    public function testEveryRegistrationFormInEveryLanguageWithholdsWhatWasTyped(): void
    {
        self::bootKernel();
        $beforeSend = self::getContainer()->get(SentryBeforeSend::class)->beforeSend();
        $checked = 0;

        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection()->all() as $name => $route) {
            if (in_array($route->getDefault('_canonical_route') ?? $name, self::ROUTES, true) === false) {
                continue;
            }

            $path = (string) preg_replace('/\{[^}]+\}/', '018d0050-0000-0000-0000-000000000001', str_replace('{_locale}', 'en', $route->getPath()));

            // A browser sends イベント参加 percent-encoded
            foreach ([$path, implode('/', array_map(rawurlencode(...), explode('/', $path)))] as $sentPath) {
                $event = Event::createEvent();
                $event->setRequest(['url' => 'https://myspeedpuzzling.com' . $sentPath, 'method' => 'POST', 'data' => ['name' => self::TYPED]]);
                $event->setExceptions([new ExceptionDataBag(new \RuntimeException('Boom'), new Stacktrace([
                    new Frame('handler', 'handler.php', 1, 'SpeedPuzzling\\Web\\Anything::read', vars: ['name' => self::TYPED]),
                ]))]);

                self::assertStringNotContainsString(self::TYPED, self::sent($beforeSend($event, null)), $sentPath);
            }

            $checked++;
        }

        // The internal API's questions about the name of one person have no language and no name of their own
        foreach (['find', 'hide', 'delete'] as $action) {
            $event = Event::createEvent();
            $event->setRequest(['url' => 'https://myspeedpuzzling.com/internal-api/person-names/' . $action, 'method' => 'POST', 'data' => ['name' => self::TYPED]]);
            self::assertStringNotContainsString(self::TYPED, self::sent($beforeSend($event, null)), $action);
        }

        self::assertSame(43, $checked, 'Seven forms in six languages, and what the organisers type into their sheet');
    }

    public function testOtherPagesKeepTheirBody(): void
    {
        foreach (['/en/marketplace', '/internal-api/puzzles', '/en/registrations-by-round/x', '/en/events/registration'] as $path) {
            $event = Event::createEvent();
            $event->setRequest(['url' => 'https://myspeedpuzzling.com' . $path, 'data' => ['search' => 'cats']]);

            self::assertSame(['search' => 'cats'], new RegistrationSentryScrubber()->scrub($event)->getRequest()['data'] ?? null, $path);
        }
    }

    public function testTheMessagesAreSerialisedWithoutThem(): void
    {
        $serializer = new GenericObjectSerializer();
        $own = new RegistrationOwnAnswers([self::EVENT => new RegistrationOwnAnswer(self::TYPED, people: RegistrationNamedPerson::typed(self::TYPED))]);
        $participant = new CompetitionParticipant(Uuid::uuid7(), 'Kim', null, self::createStub(Competition::class));
        $answered = new CompetitionRegistrationAnswer(Uuid::uuid7(), self::createStub(CompetitionRegistrationQuestion::class), $participant, $own->to(self::EVENT), new \DateTimeImmutable('2026-10-14 12:00:00'));
        $participant->ownRegistrationAnswers->add($answered);
        $actor = new WholeTeamActor(self::EVENT, self::EVENT, PlayerFixture::PLAYER_ADMIN);
        $sent = (string) json_encode([
            $serializer(new RequestGuestRegistration(competitionId: self::EVENT, name: self::TYPED, email: self::EMAIL, country: null, locale: 'en', answers: new RegistrationAnswers(phone: self::PHONE))),
            $serializer(new JoinCompetition(self::EVENT, PlayerFixture::PLAYER_ADMIN, answers: new RegistrationAnswers(phone: self::PHONE))),
            $serializer(new ChooseRegistrationRounds(self::EVENT, PlayerFixture::PLAYER_ADMIN, [], answers: new RegistrationAnswers(phone: self::PHONE))),
            $serializer(new ChangeRegistrationPhone(self::EVENT, PlayerFixture::PLAYER_ADMIN, self::PHONE, self::PHONE)),
            $serializer(new ApplyParticipantSheetChanges(self::EVENT, PlayerFixture::PLAYER_ADMIN, null, [new SheetChangeGroup('a', [SheetChange::field(self::EVENT, SheetChangeField::Phone, self::PHONE, self::PHONE)])])),
            $serializer(new JoinCompetition(self::EVENT, PlayerFixture::PLAYER_ADMIN, answers: new RegistrationAnswers(ownAnswers: $own))),
            $serializer(new ChangeGuestRegistration(self::EVENT, self::EVENT, [], ownAnswers: $own)),
            $serializer(new ChangeGuestRegistrationAnswers(self::EVENT, self::EVENT, $own, $own)),
            $serializer(new ChangeRegistrationAnswers(self::EVENT, PlayerFixture::PLAYER_ADMIN, $own, $own)),
            $serializer($own),
            $serializer(new PersonsRegistrationQuestions([], false, $own)),
            $serializer(new RegistrationQuestionField(new RegistrationQuestionAsked(new RegistrationQuestion(self::EVENT, RegistrationQuestionKind::ShortText, 'Q')), $own->to(self::EVENT), false, shown: $own->to(self::EVENT))),
            $serializer($answered),
            $serializer($participant),
            $serializer(new RenameGuestRegistration(self::EVENT, Uuid::uuid7()->toString(), self::TYPED, null, self::TYPED, null, self::PHONE, self::PHONE)),
            $serializer(new ChooseRegistrationRounds(self::EVENT, PlayerFixture::PLAYER_ADMIN, [], teams: [self::EVENT => new TeamToRegister(self::TYPED, [self::TYPED])])),
            $serializer(new RewriteWaitingTeam($actor, new TeamToRegister(self::TYPED, [self::TYPED]))),
            $serializer(new AddTeamPlaceName($actor, self::TYPED)),
            $serializer(new ChangeTeamPlaceName($actor, self::EVENT, self::TYPED)),
            $serializer(new NameWholeTeam($actor, self::TYPED)),
            $serializer(new AnswerForTeammate($actor, self::EVENT, $own, $own)),
            $serializer(new DeclineTeamPlace(self::EVENT, self::TYPED)),
            $serializer(new JoinCompetition(self::EVENT, PlayerFixture::PLAYER_ADMIN, answers: new RegistrationAnswers(teams: $own))),
        ]);

        self::assertStringNotContainsString(self::TYPED, $sent);
        self::assertStringNotContainsString(self::EMAIL, $sent);
        self::assertStringNotContainsString(self::PHONE, $sent);
        self::assertStringContainsString(self::EVENT, $sent, 'The ids stay - they explain the failure');
    }

    /** The real form, sent by a browser, with an error in the middle of saving it */
    public function testAnErrorBehindTheFormWithoutAnAccount(): void
    {
        $browser = $this->browser();
        self::getContainer()->get('limiter.guest_registration_email')->create(self::EMAIL)->reset();
        $page = $browser->request('GET', '/en/register-without-account/' . self::EVENT);

        [$before, $after] = $this->withAnError($browser, '/en/register-without-account/' . self::EVENT, [
            '_token' => $page->filter('[data-guest-registration-form] input[name="_token"]')->attr('value'),
            'name' => self::TYPED,
            'email' => self::EMAIL,
            'country' => '',
            'phone' => self::PHONE,
            'cf-turnstile-response' => TurnstileHttpMock::PASSING_GUEST_TOKEN,
        ]);

        self::assertStringContainsString(self::EMAIL, $before, 'The error knows it - or this proves nothing');

        self::assertStringContainsString(self::PHONE, $before);

        foreach ([self::TYPED, self::EMAIL, self::PHONE] as $typed) {
            self::assertStringNotContainsString($typed, $after);
        }
    }

    public function testAnErrorBehindTheFormWithAnAccount(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $page = $browser->request('GET', '/en/join-event/' . self::EVENT);

        [$before, $after] = $this->withAnError($browser, '/en/join-event/' . self::EVENT, [
            '_token' => $page->filter('[data-registration-confirm] input[name="_token"]')->attr('value'),
            'self_join' => '1',
            'anything' => self::TYPED,
        ]);

        self::assertStringContainsString(self::TYPED, $before, 'The error knows it - or this proves nothing');
        self::assertStringNotContainsString(self::TYPED, $after);
    }

    private function browser(): KernelBrowser
    {
        $browser = self::createClient();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeCompetitionRegistrationSettings(
            competitionId: self::EVENT,
            registrationManaged: true,
            capacity: null,
            registrationOpensAt: null,
            registrationClosesAt: null,
            timezone: 'Europe/Prague',
            entryFeeText: null,
            paymentInstructions: null,
            withoutAccount: true,
            questions: new RegistrationQuestions(phoneQuestion: RegistrationPhoneQuestion::Optional),
        ));
        $browser->disableReboot();

        return $browser;
    }

    /**
     * @param array<string, null|string> $fields
     *
     * @return array{string, string} the event as the SDK made it, and as it is sent
     */
    private function withAnError(KernelBrowser $browser, string $url, array $fields): array
    {
        $dispatcher = self::getContainer()->get('event_dispatcher');
        // The e-mail is the last thing both forms do
        $dispatcher->addListener(MessageEvent::class, static fn () => throw new \RuntimeException('A made-up error'));

        $events = [];
        $requests = new RequestFetcher(self::getContainer()->get(RequestStack::class));
        $beforeSend = self::getContainer()->get(SentryBeforeSend::class)->beforeSend();
        $sentry = new Sentry();
        $clientBefore = SentrySdk::getGlobalScope()->getClient();
        $client = ClientBuilder::create([
            'dsn' => 'https://public@sentry.example.com/1',
            'default_integrations' => false,
            'before_send' => static function (Event $event, null|EventHint $hint) use (&$events, $beforeSend, $requests): Event {
                // What the SDK's RequestIntegration does; it is installed once in a process, whichever test came first
                $request = $requests->fetchRequest() ?? self::fail('No request');
                $event->setRequest(['url' => (string) $request->getUri(), 'method' => $request->getMethod(), 'data' => $request->getParsedBody()]);
                $events[] = self::sent($event);
                $scrubbed = $beforeSend($event, $hint);
                $events[] = self::sent($scrubbed);

                return $scrubbed;
            },
        ])->setTransport(new TracedSentry())->getClient();
        TracedSentry::endAll();
        // As the log handler of production does: while the request is there, its body is in the event
        $dispatcher->addListener(KernelEvents::EXCEPTION, static function (ExceptionEvent $event) use ($sentry, $client): void {
            $sentry->bindClient($client);
            $sentry->captureException($event->getThrowable());
        }, 1000);

        try {
            $browser->request('POST', $url, $fields);
        } finally {
            $sentry->bindClient($clientBefore);
        }

        self::assertResponseStatusCodeSame(500);
        self::assertCount(2, $events);

        return $events;
    }

    private static function sent(Event $event): string
    {
        $frames = [];

        foreach ($event->getExceptions() as $exception) {
            $frames[] = $exception->getValue();

            foreach ($exception->getStacktrace()?->getFrames() ?? [] as $frame) {
                $frames[] = $frame->getVars();
            }
        }

        return (string) json_encode([$event->getRequest(), $event->getExtra(), $event->getContexts(), $frames], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
