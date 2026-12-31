<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Remember my filters" as the browser says it: the entry in the header of a page's request (assets/remembered_lists.js, assets/kept_rows.js)
 * and what a list says of itself.
 *
 * @phpstan-type State array{chosen: string, private: null, opened: bool, typed: bool}
 * @phpstan-type Entry array{chosen: string, private: null, seen: array{newest: string, rows: int}, player: string}
 */
trait RememberedFiltersRequests
{
    /**
     * @param list<mixed> $lists
     *
     * @return array<string, string>
     */
    private static function header(array $lists): array
    {
        return ['HTTP_' . str_replace('-', '_', strtoupper(RequestedKeptRows::HEADER)) => rawurlencode(json_encode($lists, JSON_THROW_ON_ERROR))];
    }

    /**
     * @return Entry
     */
    private function entry(string $chosen, string $player = PlayerFixture::PLAYER_WITH_STRIPE): array
    {
        return ['chosen' => $chosen, 'private' => null, 'seen' => ['newest' => '', 'rows' => 0], 'player' => $player];
    }

    /**
     * @return State
     */
    private function state(Crawler $list): array
    {
        /** @var State $state */
        $state = json_decode((string) $list->filter('[data-remembered-list-target="state"]')->attr('data-state'), true, flags: JSON_THROW_ON_ERROR);

        return $state;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function said(Crawler $list): array
    {
        parse_str($this->state($list)['chosen'], $said);

        return $said;
    }

    /**
     * @param list<string> $urls
     */
    private function assertTheAppsHaveTheLine(KernelBrowser $client, array $urls): void
    {
        foreach (['iOS', 'Android'] as $app) {
            $agent = "MySpeedPuzzling {$app}/1.4.0; Hotwire Native {$app}; Turbo Native {$app}; bridge-components: [appearance button search top-bar]";

            foreach ($urls as $url) {
                $client->request('GET', $url, server: ['HTTP_USER_AGENT' => $agent]);
                self::assertResponseIsSuccessful();
                $lines = $client->getCrawler()->filter('.filter-sheet .filter-part');
                self::assertCount(1, $lines->last()->filter('[data-testid="remember-filters"]'), "{$app}, {$url}: the last line of the filters");
            }
        }
    }
}
