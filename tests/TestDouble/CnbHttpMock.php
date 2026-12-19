<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The Czech National Bank's daily fixing in tests: a fixed file dated by the asked day, or - `$down` - no answer at all,
 * as the bank often is. Records the asked days. Static: the test browser reboots the kernel.
 */
final class CnbHttpMock
{
    public static bool $down = false;

    /** @var list<string> */
    public static array $askedDays = [];

    public static function reset(): void
    {
        self::$down = false;
        self::$askedDays = [];
    }

    public static function client(): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options): ResponseInterface {
            $query = [];
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $day = is_string($query['date'] ?? null) ? $query['date'] : '01.01.2026';
            self::$askedDays[] = $day;

            if (self::$down) {
                return new MockResponse('', ['error' => 'Could not resolve host: www.cnb.cz']);
            }

            // The English file's own format: "18 Dec 2026 #243", decimal points
            $header = (new \DateTimeImmutable($day))->format('d M Y');

            return new MockResponse(<<<TXT
{$header} #245
Country|Currency|Amount|Code|Rate
Australia|dollar|1|AUD|14.000
EMU|euro|1|EUR|25.000
Japan|yen|100|JPY|16.000
United Kingdom|pound|1|GBP|30.000
USA|dollar|1|USD|24.000
TXT);
        });
    }
}
