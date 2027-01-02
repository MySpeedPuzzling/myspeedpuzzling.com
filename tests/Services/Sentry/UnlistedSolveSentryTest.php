<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Sentry;

use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddUnlistedSolve;
use SpeedPuzzling\Web\Message\EditUnlistedSolve;
use SpeedPuzzling\Web\Services\Sentry\GenericObjectSerializer;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedSolve;

/**
 * A solve on a puzzle only the player sees is nobody else's business, a failed handler's context in Sentry included
 * (docs/features/data-import/unlisted-puzzles.md "The privacy rule").
 */
final class UnlistedSolveSentryTest extends TestCase
{
    public function testNothingOfTheSolveReachesSentry(): void
    {
        $solve = new UnlistedSolve(2345678, '2024-02-29', ['zq-quoll-name'], true, 'zq-quoll-words');
        $puzzleId = Uuid::uuid7()->toString();

        foreach ([new AddUnlistedSolve(Uuid::uuid7(), $puzzleId, Uuid::uuid7()->toString(), $solve), new EditUnlistedSolve(Uuid::uuid7()->toString(), $puzzleId, Uuid::uuid7()->toString(), $solve), $solve] as $sent) {
            $serialized = (string) json_encode(new GenericObjectSerializer()($sent));

            foreach (['2345678', '2024-02-29', 'zq-quoll-name', 'zq-quoll-words'] as $secret) {
                self::assertStringNotContainsString($secret, $serialized, $sent::class);
            }

            if ($sent !== $solve) {
                self::assertStringContainsString($puzzleId, $serialized, 'The ids stay - they explain the failure');
            }
        }
    }
}
