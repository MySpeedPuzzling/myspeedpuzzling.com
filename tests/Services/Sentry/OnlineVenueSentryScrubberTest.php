<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Sentry;

use Ramsey\Uuid\Uuid;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\Stacktrace;
use SpeedPuzzling\Web\Message\AnswerVenueCheckInRequest;
use SpeedPuzzling\Web\Message\CheckInToVenue;
use SpeedPuzzling\Web\Message\UpdateOnlineVenue;
use SpeedPuzzling\Web\Services\Sentry\GenericObjectSerializer;
use SpeedPuzzling\Web\Services\Sentry\OnlineVenueSentryScrubber;
use SpeedPuzzling\Web\Services\Sentry\SentryBeforeSend;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\VenueTeam;

/**
 * Neither the online venue's passcode nor a name typed at its door reaches Sentry - not with the request's body, not in a
 * stack frame, not as a Messenger message (docs/features/online-competitions/venue.md §3). Every route of the venue in
 * every language, taken from the router, so that a new one is never forgotten.
 */
final class OnlineVenueSentryScrubberTest extends KernelTestCase
{
    private const string PASSCODE = 'quoll-umbrella-7';
    private const string NAME = 'Wilhelmina Typed-Here';

    public function testEveryVenueRouteInEveryLanguageWithholdsWhatWasTyped(): void
    {
        self::bootKernel();
        $beforeSend = self::getContainer()->get(SentryBeforeSend::class)->beforeSend();
        $router = self::getContainer()->get(RouterInterface::class);
        $checked = 0;

        foreach ($router->getRouteCollection()->all() as $name => $route) {
            if (str_starts_with($name, 'online_venue') === false) {
                continue;
            }

            // The settings form, the check-in form, the hosts' answers: a path is enough, whatever the ids are
            $path = (string) preg_replace('/\{[^}]+\}/', '018d0050-0000-0000-0000-000000000001', $route->getPath());
            $event = Event::createEvent();
            $event->setRequest([
                'url' => 'https://myspeedpuzzling.com' . $path,
                'method' => 'POST',
                'data' => ['passcode' => self::PASSCODE, 'name' => self::NAME, 'instead_of' => self::NAME],
            ]);
            $event->setExceptions([new ExceptionDataBag(new \RuntimeException('Boom'), new Stacktrace([
                new Frame('handler', 'handler.php', 1, 'SpeedPuzzling\\Web\\Anything::checkedName', vars: ['name' => self::NAME]),
            ]))]);

            $scrubbed = $beforeSend($event, null);
            $sent = (string) json_encode([$scrubbed->getRequest(), $scrubbed->getExceptions()[0]->getStacktrace()?->getFrame(0)->getVars()]);

            self::assertStringNotContainsString(self::PASSCODE, $sent, $name);
            self::assertStringNotContainsString(self::NAME, $sent, $name);
            $checked++;
        }

        self::assertGreaterThanOrEqual(30, $checked);
    }

    public function testOtherPagesKeepTheirBody(): void
    {
        foreach (['/en/marketplace', '/en/online-competitions/018d0050-0000-0000-0000-000000000001/links', '/en/player/hrat', '/en/display/x'] as $path) {
            $event = Event::createEvent();
            $event->setRequest(['url' => 'https://myspeedpuzzling.com' . $path, 'data' => ['search' => 'cats']]);

            self::assertSame(['search' => 'cats'], new OnlineVenueSentryScrubber()->scrub($event)->getRequest()['data'] ?? null, $path);
        }
    }

    public function testTheMessagesAreSerialisedWithoutThem(): void
    {
        $serializer = new GenericObjectSerializer();
        $competitionId = Uuid::uuid7()->toString();
        $sent = (string) json_encode([
            $serializer(new CheckInToVenue(Uuid::uuid7()->toString(), Uuid::uuid7()->toString(), $competitionId, self::PASSCODE, null, self::NAME, self::NAME, 'WaitingBrowsersSecret1', teams: [new VenueTeam(Uuid::uuid7()->toString(), [new OnlineJoinMember(self::NAME)], self::NAME)])),
            $serializer(new AnswerVenueCheckInRequest($competitionId, Uuid::uuid7()->toString(), Uuid::uuid7()->toString(), true, shownName: self::NAME, partnerNames: [$competitionId => [self::NAME]])),
            $serializer(new UpdateOnlineVenue(Uuid::uuid7()->toString(), 'riverbend', self::PASSCODE)),
        ]);

        foreach ([self::PASSCODE, self::NAME, 'WaitingBrowsersSecret1'] as $secret) {
            self::assertStringNotContainsString($secret, $sent);
        }

        self::assertStringContainsString($competitionId, $sent, 'The ids stay - they explain the failure');
    }
}
