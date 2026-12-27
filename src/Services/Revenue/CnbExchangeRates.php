<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Revenue;

use DateTimeImmutable;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The Czech National Bank's daily fixing (docs/features/revenue.md): one plain-text file per day, published on working
 * days after 14:30 Prague time - a weekend or holiday answers with the last fixing before it, the date in its first
 * line says which. Read by the revenue sync only, stored as ExchangeRate rows.
 *
 * The daily file has about 30 currencies. The stores sell in more (the first: Chilean pesos, December 2026): the bank fixes
 * the other ones once a month, on its last working day, valid for the whole next month - the same format.
 */
final readonly class CnbExchangeRates
{
    private const string URL = 'https://www.cnb.cz/en/financial-markets/foreign-exchange-market/central-bank-exchange-rate-fixing/central-bank-exchange-rate-fixing/daily.txt';
    private const string OTHER_CURRENCIES_URL = 'https://www.cnb.cz/en/financial-markets/foreign-exchange-market/fx-rates-of-other-currencies/fx-rates-of-other-currencies/fx_rates.txt';

    /** What the daily file has (December 2026) - every other currency is fixed once a month */
    private const array DAILY = [
        'AUD', 'BRL', 'CAD', 'CHF', 'CNY', 'DKK', 'EUR', 'GBP', 'HKD', 'HUF', 'IDR', 'ILS', 'INR', 'ISK', 'JPY', 'KRW',
        'MXN', 'MYR', 'NOK', 'NZD', 'PHP', 'PLN', 'RON', 'SEK', 'SGD', 'THB', 'TRY', 'USD', 'XDR', 'ZAR',
    ];

    public function __construct(
        private HttpClientInterface $httpClient,
    ) {
    }

    public static function isFixedDaily(string $currency): bool
    {
        return in_array(strtoupper($currency), self::DAILY, true);
    }

    /**
     * @return array{day: DateTimeImmutable, rates: array<string, string>} CZK for one unit of each currency
     */
    public function fixingOn(DateTimeImmutable $day): array
    {
        $response = $this->httpClient->request('GET', self::URL, [
            'query' => ['date' => $day->format('d.m.Y')],
            'timeout' => 5,
            'max_duration' => 8,
        ]);

        return self::parse($response->getContent());
    }

    /**
     * The currencies the daily file does not have, as they are valid on the day: fixed at the end of the month before
     *
     * @return array{day: DateTimeImmutable, rates: array<string, string>} CZK for one unit of each currency
     */
    public function otherCurrenciesOn(DateTimeImmutable $day): array
    {
        $month = $day->modify('first day of last month');

        $response = $this->httpClient->request('GET', self::OTHER_CURRENCIES_URL, [
            'query' => ['year' => $month->format('Y'), 'month' => $month->format('n')],
            'timeout' => 5,
            'max_duration' => 8,
        ]);

        return self::parse($response->getContent());
    }

    /**
     * @return array{day: DateTimeImmutable, rates: array<string, string>}
     */
    public static function parse(string $content): array
    {
        $lines = preg_split('~\R~', trim($content)) ?: [];
        $header = array_shift($lines) ?? '';

        // The English file: "18 Dec 2026 #243", rates with a decimal point (the Czech one: "18.12.2026 #243", a comma)
        if (preg_match('~^(\d{1,2} [A-Z][a-z]{2} \d{4}|\d{1,2}\.\d{1,2}\.\d{4})\b~', $header, $matches) !== 1) {
            throw new \UnexpectedValueException('The Czech National Bank fixing has no date: ' . substr($header, 0, 40));
        }

        $day = new DateTimeImmutable($matches[1]);
        $rates = ['CZK' => '1'];

        foreach ($lines as $line) {
            $columns = explode('|', $line);

            if (count($columns) !== 5 || !is_numeric($columns[2]) || !is_numeric(str_replace(',', '.', $columns[4]))) {
                continue; // the column header
            }

            $amount = (float) $columns[2];
            $rate = (float) str_replace(',', '.', $columns[4]);

            if ($amount > 0 && $rate > 0) {
                $rates[strtoupper(trim($columns[3]))] = number_format($rate / $amount, 6, '.', '');
            }
        }

        return ['day' => $day, 'rates' => $rates];
    }
}
