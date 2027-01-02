<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetStopwatch;
use SpeedPuzzling\Web\Results\StopwatchToJoin;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * What somebody sees of a stopwatch that is not theirs, at `/s/<code>` and at its own address: "Join", or that they are in and it
 * waits for its start. Looking changes nothing
 */
readonly final class StopwatchJoinPage
{
    public function __construct(
        private GetPuzzleOverview $getPuzzleOverview,
        private GetStopwatch $getStopwatch,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private UrlGeneratorInterface $urlGenerator,
        private Environment $twig,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param null|string $code the one they came with, null: they are on the list
     */
    public function show(StopwatchToJoin $stopwatch, null|string $code = null): Response
    {
        $now = $this->clock->now();
        $clock = $stopwatch->kind->isOneResult() ? $this->getStopwatch->byId($stopwatch->stopwatchId) : null;
        $isPuzzleShown = $stopwatch->puzzleId !== null && $this->secretPuzzleAccess->isHiddenFromViewer($stopwatch->puzzleId) === false;

        return $this->answer('stopwatch_people/join.html.twig', [
            'stopwatch' => $stopwatch,
            'puzzle' => $isPuzzleShown ? $this->getPuzzleOverview->byId((string) $stopwatch->puzzleId) : null,
            'join_url' => $code !== null
                ? $this->urlGenerator->generate('stopwatch_join_by_code', ['token' => $code])
                : $this->urlGenerator->generate('stopwatch_join_from_list', ['stopwatchId' => $stopwatch->stopwatchId]),
            'clock' => $clock,
            // Less than 0 while it is counted down to. One clock also stands still, and has run before
            'runs_for' => match (true) {
                $clock === null => $stopwatch->startsAt === null ? null : self::millisecondsBetween($stopwatch->startsAt, $now),
                $clock->status === StopwatchStatus::Running => $clock->totalMilliseconds + max(0, self::millisecondsBetween($clock->lastStart, $now)),
                default => null,
            },
        ]);
    }

    public function signInFirst(string $code): Response
    {
        return $this->answer('stopwatch_people/join_signed_out.html.twig', ['return' => $this->urlGenerator->generate('stopwatch_join', ['token' => $code])]);
    }

    public function joinedAlready(StopwatchToJoin $stopwatch): Response
    {
        return $this->answer('stopwatch_people/joined_already.html.twig', ['stopwatch_id' => $stopwatch->stopwatchId]);
    }

    public function deadCode(): Response
    {
        return $this->answer('stopwatch_join_dead_code.html.twig', []);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function answer(string $template, array $context): Response
    {
        $response = new Response($this->twig->render($template, $context));
        $response->headers->set('Cache-Control', 'no-store, private');
        // The address may hold a code: no other site gets it, and nobody finds the page
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    private static function millisecondsBetween(DateTimeInterface $from, DateTimeInterface $to): int
    {
        return (int) $to->format('Uv') - (int) $from->format('Uv');
    }
}
