<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetBeatYourTime;
use SpeedPuzzling\Web\Query\GetFeedViewerSets;
use SpeedPuzzling\Web\Query\GetHomeFeedRows;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPlanContext;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPreferences;
use SpeedPuzzling\Web\Services\HomeFeed\FeedCountryBaseline;
use SpeedPuzzling\Web\Services\HomeFeed\FeedPlanner;
use SpeedPuzzling\Web\Services\HomeFeed\FeedSettingsProvider;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedView;
use SpeedPuzzling\Web\Value\FeedChip;
use SpeedPuzzling\Web\Value\FeedCursor;
use SpeedPuzzling\Web\Value\FeedQuery;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpFoundation\Request;

/**
 * Read-only (no message: it changes nothing) - docs/features/home-feed/ranking.md "How we'll know":
 * - the All chip's plan replayed over the last N full UTC days for a guest with the default settings: cards per 24 h,
 *   the kinds, the largest jump above a newer card, the longest run of one player;
 * - `--viewer=<id> --time=25`: the first page built N times for that player (no Twig), p50/p90 of the whole and of its
 *   statements - the production measurement of the < 150 ms / < 60 ms budget.
 */
#[AsCommand(
    name: 'myspeedpuzzling:feed:replay',
    description: 'Replay the Home feed ranking over the last days, or time a first page (read-only)',
)]
final class FeedReplayConsoleCommand extends Command
{
    public function __construct(
        private readonly GetHomeFeedRows $getHomeFeedRows,
        private readonly FeedPlanner $planner,
        private readonly FeedCountryBaseline $countryBaseline,
        private readonly HomeFeedView $homeFeedView,
        private readonly GetPlayerProfile $getPlayerProfile,
        private readonly GetBeatYourTime $getBeatYourTime,
        private readonly GetFeedViewerSets $getFeedViewerSets,
        private readonly FeedSettingsProvider $settingsProvider,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'Full UTC days back to replay', '7');
        $this->addOption('viewer', null, InputOption::VALUE_REQUIRED, 'Time the first page of this player instead');
        $this->addOption('time', null, InputOption::VALUE_REQUIRED, 'How many runs to time', '25');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $viewer = $input->getOption('viewer');

        if (is_string($viewer) && $viewer !== '') {
            $runs = $input->getOption('time');
            $this->time($io, $viewer, is_numeric($runs) ? max(1, (int) $runs) : 25);

            return Command::SUCCESS;
        }

        $days = $input->getOption('days');
        $this->replay($io, is_numeric($days) ? max(1, (int) $days) : 7);

        return Command::SUCCESS;
    }

    private function replay(SymfonyStyle $io, int $days): void
    {
        $baseline = $this->countryBaseline->get();
        $context = new FeedPlanContext(rareCountries: $baseline['rare'], bigCountries: $baseline['big']);
        $today = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0);
        $rows = [];

        for ($back = $days; $back >= 1; $back--) {
            $dayStart = $today->modify("-{$back} days");
            $query = new FeedQuery(
                viewerId: null,
                viewerCountry: null,
                followedIds: [],
                chip: FeedChip::All,
                preferences: new FeedPreferences(),
                before: new FeedCursor($dayStart->modify('+1 day'), '00000000-0000-0000-0000-000000000000'),
                after: null,
                notBefore: $dayStart,
                limit: 10_000,
            );
            $candidates = $this->getHomeFeedRows->candidates($query, firstPage: false)['rows'];
            $started = hrtime(true);
            $cards = $this->planner->plan($candidates, $context)->all();
            $planMs = (hrtime(true) - $started) / 1e6;

            $kinds = [];
            $jump = 0;
            $run = 0;
            $longest = 0;
            $last = null;

            foreach ($cards as $index => $card) {
                $kind = $card->type . ($card->reason !== '' ? ':' . $card->reason : '');
                $kinds[$kind] = ($kinds[$kind] ?? 0) + 1;

                foreach (array_slice($cards, $index + 1, 30) as $below) {
                    $jump = max($jump, intdiv($below->at->getTimestamp() - $card->at->getTimestamp(), 60));
                }

                $run = $card->actorId !== null && $card->actorId === $last ? $run + 1 : 1;
                $longest = $card->actorId !== null ? max($longest, $run) : $longest;
                $last = $card->actorId;
            }

            ksort($kinds);
            $rows[] = [
                $dayStart->format('D Y-m-d'),
                count($candidates),
                count($cards),
                $jump . ' min',
                $longest,
                number_format($planMs, 1) . ' ms',
                implode(', ', array_map(static fn (string $kind, int $count): string => "{$kind} {$count}", array_keys($kinds), $kinds)),
            ];
        }

        $io->table(['UTC day', 'finishes', 'cards', 'largest jump', 'longest run', 'planning', 'cards by kind'], $rows);
        $io->note('A guest with the default settings; every viewer adds own and followed cards.');
    }

    private function time(SymfonyStyle $io, string $viewerId, int $runs): void
    {
        $viewer = $this->getPlayerProfile->byId($viewerId);
        $preferences = $this->settingsProvider->forViewer($viewer);
        $request = Request::create('/en/hub');
        $now = $this->clock->now();
        $window = new FeedQuery(
            viewerId: $viewer->playerId,
            viewerCountry: $viewer->country,
            followedIds: array_values($viewer->favoritePlayers),
            chip: FeedChip::All,
            preferences: $preferences,
            before: null,
            after: null,
            notBefore: $now->modify('-24 hours'),
            limit: 5000,
        );

        /** @var array<string, list<float>> $timings */
        $timings = [];
        $cards = 0;

        for ($i = 0; $i < $runs; $i++) {
            $started = hrtime(true);
            $page = $this->homeFeedView->firstPage($request, $viewer);
            $timings['first page (all of it, no Twig)'][] = (hrtime(true) - $started) / 1e6;
            $cards = count($page['feed_page']->cards);

            $started = hrtime(true);
            $candidates = $this->getHomeFeedRows->candidates($window, firstPage: false)['rows'];
            $timings['  window rows (candidates)'][] = (hrtime(true) - $started) / 1e6;

            $started = hrtime(true);
            $sets = $this->getFeedViewerSets->forViewer($viewer->playerId);
            $timings['  viewer lists'][] = (hrtime(true) - $started) / 1e6;

            $started = hrtime(true);
            $this->planner->plan($candidates, new FeedPlanContext(viewerId: $viewer->playerId, sets: $sets, preferences: $preferences))->all();
            $timings['  planning (PHP)'][] = (hrtime(true) - $started) / 1e6;

            $started = hrtime(true);
            $this->getBeatYourTime->forViewer($viewer->playerId, $preferences->dismissedBeaten, $preferences->hiddenPlayerIds);
            $timings['  beat your time'][] = (hrtime(true) - $started) / 1e6;
        }

        $rows = [];

        foreach ($timings as $label => $values) {
            sort($values);
            $rows[] = [
                $label,
                number_format($values[intdiv(count($values), 2)], 1) . ' ms',
                number_format($values[(int) floor(0.9 * (count($values) - 1))], 1) . ' ms',
            ];
        }

        $io->table(['part', 'p50', 'p90'], $rows);
        $io->note(sprintf('%d runs, %d cards on the first page, viewer follows %d.', $runs, $cards, count($viewer->favoritePlayers)));
    }
}
