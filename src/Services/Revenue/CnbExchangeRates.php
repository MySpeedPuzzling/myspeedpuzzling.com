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
 * The fixing holds some 30 currencies. All others (a payment in Chilean pesos) are in the bank's monthly list "FX rates
 * of other currencies", in the same format: out on a month's last working day, valid for the month after it.
 */
final readonly class CnbExchangeRates
{
    private const string URL = 'https://www.cnb.cz/en/financial-markets/foreign-exchange-market/central-bank-exchange-rate-fixing/central-bank-exchange-rate-fixing/daily.txt';

    private const string MONTHLY_URL = 'https://www.cnb.cz/en/financial-markets/foreign-exchange-market/fx-rates-of-other-currencies/fx-rates-of-other-currencies/fx_rates.txt';

    /** The currencies of the daily fixing (December 2026) */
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
        return $this->read(self::URL, ['date' => $day->format('d.m.Y')]);
    }

    /**
     * The list of other currencies that is valid on the day: the one of the month before it
     *
     * @return array{day: DateTimeImmutable, rates: array<string, string>} CZK for one unit of each currency
     */
    public function otherCurrenciesOn(DateTimeImmutable $day): array
    {
        $month = $day->modify('first day of previous month');

        return $this->read(self::MONTHLY_URL, ['year' => $month->format('Y'), 'month' => $month->format('n')]);
    }

    /**
     * @param array<string, string> $query
     *
     * @return array{day: DateTimeImmutable, rates: array<string, string>}
     */
    private function read(string $url, array $query): array
    {
        $response = $this->httpClient->request('GET', $url, [
            'query' => $query,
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
