<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Test replacement for `turnstile.http_client` (Cloudflare's siteverify), answering by the token the test posts:
 * PASSING_TOKEN = a person on our host, WRONG_ACTION_TOKEN = a token made for another form, anything else = failed,
 * DOWN_TOKEN = no answer. Records the posted bodies. Static, like SnsHttpMock - the test browser reboots the kernel.
 */
final class TurnstileHttpMock
{
    public const string PASSING_TOKEN = 'turnstile-passed';
    public const string WRONG_ACTION_TOKEN = 'turnstile-wrong-action';
    public const string DOWN_TOKEN = 'turnstile-down';
    // A person on our host, the join link's form (OnlineJoinController::TURNSTILE_ACTION)
    public const string PASSING_JOIN_TOKEN = 'turnstile-passed-online-join';
    // A person on our host, the online venue's check-in (OnlineVenueController::TURNSTILE_ACTION)
    public const string PASSING_VENUE_TOKEN = 'turnstile-passed-online-venue';

    // A person on our host, a round's private address for solving in advance (SolveAheadController::TURNSTILE_ACTION)
    public const string PASSING_ADVANCE_TOKEN = 'turnstile-passed-online-advance';

    // A person on our host, the login form after many wrong passwords (LoginFormAuthenticator::TURNSTILE_ACTION)
    public const string PASSING_LOGIN_TOKEN = 'turnstile-passed-login';

    // A person on our host, registering for an event without an account (GuestRegistrationChecks::TURNSTILE_ACTION)
    public const string PASSING_GUEST_TOKEN = 'turnstile-passed-guest-registration';

    // The venue's, good for one answer - as Cloudflare's real tokens are
    public const string SINGLE_USE_VENUE_TOKEN = 'turnstile-single-use-online-venue';

    /** @var list<string> */
    private static array $requestBodies = [];
    private static bool $singleUseIsSpent = false;

    public static function client(): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options): ResponseInterface {
            $body = is_string($options['body'] ?? null) ? $options['body'] : '';
            self::$requestBodies[] = $body;
            parse_str($body, $fields);

            if (($fields['response'] ?? null) === self::SINGLE_USE_VENUE_TOKEN) {
                $spent = self::$singleUseIsSpent;
                self::$singleUseIsSpent = true;

                return $spent
                    ? self::answer(['success' => false, 'error-codes' => ['timeout-or-duplicate']])
                    : self::answer(['success' => true, 'action' => 'online_venue', 'hostname' => 'localhost']);
            }

            return match ($fields['response'] ?? null) {
                self::PASSING_TOKEN => self::answer(['success' => true, 'action' => 'newsletter', 'hostname' => 'localhost']),
                self::PASSING_JOIN_TOKEN => self::answer(['success' => true, 'action' => 'online_join', 'hostname' => 'localhost']),
                self::PASSING_VENUE_TOKEN => self::answer(['success' => true, 'action' => 'online_venue', 'hostname' => 'localhost']),
                self::PASSING_ADVANCE_TOKEN => self::answer(['success' => true, 'action' => 'online_advance', 'hostname' => 'localhost']),
                self::PASSING_LOGIN_TOKEN => self::answer(['success' => true, 'action' => 'login', 'hostname' => 'localhost']),
                self::PASSING_GUEST_TOKEN => self::answer(['success' => true, 'action' => 'guest_registration', 'hostname' => 'localhost']),
                self::WRONG_ACTION_TOKEN => self::answer(['success' => true, 'action' => 'login', 'hostname' => 'localhost']),
                self::DOWN_TOKEN => new MockResponse('', ['error' => 'Connection refused']),
                default => self::answer(['success' => false, 'error-codes' => ['invalid-input-response']]),
            };
        });
    }

    public static function reset(): void
    {
        self::$requestBodies = [];
        self::$singleUseIsSpent = false;
    }

    /**
     * @phpstan-impure
     *
     * @return list<string>
     */
    public static function requestBodies(): array
    {
        return self::$requestBodies;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function answer(array $data): MockResponse
    {
        return new MockResponse((string) json_encode($data), ['response_headers' => ['content-type' => 'application/json']]);
    }
}
