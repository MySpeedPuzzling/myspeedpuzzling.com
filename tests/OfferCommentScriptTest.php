<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Show more" of a short comment on an offer's card (assets/controllers/offer_comment_controller.js). The marketplace has a
 * comment on many cards: a batch of cards is measured in one round, however many there are, or the browser works out the
 * whole page again for every card and "Show all" stands still.
 */
final class OfferCommentScriptTest extends TestCase
{
    public function testABatchOfCardsIsMeasuredInOneRound(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/offer-comment-harness.mjs']);
        $process->mustRun();
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        $more = 'Show more';
        $less = 'Show less';
        self::assertSame([
            // Two widths a card, all of them read before anything changes again
            'first' => ['links' => [null, $more, $more], 'reads' => 6, 'rounds' => 1],
            // The cards that were there are not measured again
            'nextCards' => ['links' => [null, $more, $more, null, $more], 'reads' => 4, 'rounds' => 1],
            'opened' => ['links' => [null, $less, $more, null, $more], 'reads' => 0, 'rounds' => 0],
            // An opened comment stays open, whatever happens around it
            'widerLine' => ['links' => [null, $less, $more, null, $more], 'reads' => 8, 'rounds' => 1],
            'lateFont' => ['links' => [null, $less, $more, null, $more], 'reads' => 8, 'rounds' => 1],
            'onAPhone' => ['links' => [null, $less, null, null, null], 'reads' => 0, 'rounds' => 0],
            'wideAgain' => ['links' => [null, $less, $more, null, $more], 'reads' => 8, 'rounds' => 1],
            'putInAnew' => ['links' => [null, $less, $less, null, $more], 'reads' => 8, 'rounds' => 1],
            'observers' => 1,
            'observed' => 5,
            'styleLeft' => 0,
        ], $facts);
    }
}
