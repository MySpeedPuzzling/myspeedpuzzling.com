<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The Czech National Bank's daily fixing and its monthly list of other currencies in tests: fixed files dated by the
 * asked day or month, or - `$down` - no answer at all, as the bank often is. Records what was asked. Static: the test browser reboots the kernel.
 */
final class CnbHttpMock
{
    public static bool $down = false;

    /** @var list<string> */
    public static array $askedDays = [];

    /** @var list<string> */
    public static array $askedMonths = [];

    /** The bank answers 200 with an empty body for a month whose list is not out yet */
    public static bool $monthNotPublished = false;

    public static function reset(): void
    {
        self::$down = false;
        self::$askedDays = [];
        self::$askedMonths = [];
        self::$monthNotPublished = false;
    }

    public static function client(): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options): ResponseInterface {
            $query = [];
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            if (is_string($query['year'] ?? null) && is_string($query['month'] ?? null)) {
                return self::otherCurrencies($query['year'], $query['month']);
            }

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

    private static function otherCurrencies(string $year, string $month): MockResponse
    {
        self::$askedMonths[] = $year . '-' . $month;

        if (self::$down) {
            return new MockResponse('', ['error' => 'Could not resolve host: www.cnb.cz']);
        }

        if (self::$monthNotPublished) {
            return new MockResponse('');
        }

        $header = (new \DateTimeImmutable(sprintf('%d-%02d-01', (int) $year, (int) $month)))->modify('last day of this month')->format('d M Y');

        return new MockResponse(<<<TXT
{$header} #{$month}
Country|Currency|Amount|Code|Rate
Albania|lek|100|ALL|27.000
Chile|peso|100|CLP|2.500
TXT);
    }
}
