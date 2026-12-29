<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Results\ControlRoomSecretPuzzles;
use SpeedPuzzling\Web\Services\RoundSecretPuzzles;
use SpeedPuzzling\Web\Services\SecretRevealPreview;
use SpeedPuzzling\Web\Value\RoundClock;
use Twig\Environment;

/**
 * The control room's secret puzzles, once for the page and once for its script: the same two templates drawn again for the
 * lines' own read (OnlineRoundSecretPuzzlesController) and for the answer to "Reveal now" - the page never loads again, a
 * host's live video and microphone would drop.
 */
readonly final class OnlineControlSecretPuzzles
{
    public function __construct(
        private RoundSecretPuzzles $roundSecretPuzzles,
        private SecretRevealPreview $secretRevealPreview,
        private Environment $twig,
    ) {
    }

    public function ofRound(CompetitionRound $round, DateTimeImmutable $now): ControlRoomSecretPuzzles
    {
        $secretPuzzles = $this->roundSecretPuzzles->ofRound($round, $now);
        $reveal = $secretPuzzles->puzzles === [] ? [] : $this->secretRevealPreview->byStopwatchStart($round, $now);

        return new ControlRoomSecretPuzzles(
            puzzles: $secretPuzzles->puzzles,
            atStart: RoundSecretPuzzles::atStopwatchStart($round, $reveal, $secretPuzzles),
            atStartHash: $reveal === [] ? null : SecretRevealPreview::stopwatchStartHash($reveal, $round),
            nextRevealAtMs: $secretPuzzles->nextRevealAtMs,
        );
    }

    /**
     * @return array{puzzles: string, atStart: null|string, status: string, nextRevealAtMs: null|int, serverNowMs: int}
     */
    public function answer(CompetitionRound $round, DateTimeImmutable $now): array
    {
        $secretPuzzles = $this->ofRound($round, $now);
        $status = RoundClock::fromRound($round, $now)->status;

        return [
            'puzzles' => $this->twig->render('online_rounds/_secret_puzzles.html.twig', [
                'puzzles' => $secretPuzzles->puzzles,
                'round' => $round,
                'now' => $now,
            ]),
            'atStart' => $secretPuzzles->atStart === [] ? null : $this->twig->render('online_rounds/_start_reveal_parts.html.twig', [
                'reveal' => $secretPuzzles->atStart,
                'reveal_hash' => $secretPuzzles->atStartHash,
                'status' => $status,
                'round' => $round,
            ]),
            'status' => $status,
            'nextRevealAtMs' => $secretPuzzles->nextRevealAtMs,
            'serverNowMs' => RoundClock::milliseconds($now),
        ];
    }
}
