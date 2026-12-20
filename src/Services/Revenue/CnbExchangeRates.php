<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Revenue;

use DateTimeImmutable;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The Czech National Bank's daily fixing (docs/features/revenue.md): one plain-text file per day, published on working
 * days after 14:30 Prague time - a weekend or holiday answers with the last fixing before it, the date in its first
 * line says which. Read by the revenue sync only, stored as ExchangeRate rows.
 */
final readonly class CnbExchangeRates
{
    private const string URL = 'https://www.cnb.cz/en/financial-markets/foreign-exchange-market/central-bank-exchange-rate-fixing/central-bank-exchange-rate-fixing/daily.txt';

    public function __construct(
        private HttpClientInterface $httpClient,
    ) {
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
