<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Exceptions\InvalidEmbeddingPayload;
use SpeedPuzzling\Web\Tests\Siglip2Payloads;
use SpeedPuzzling\Web\Value\Siglip2Embedding;

final class Siglip2EmbeddingTest extends TestCase
{
    public function testDecodesThePipelinesPayload(): void
    {
        $embedding = Siglip2Embedding::fromAnalysisResult(Siglip2Payloads::result([1.0, -1.0, 0.5, 0.25]));

        self::assertCount(1152, $embedding->vector);
        self::assertSame(Siglip2Payloads::vector([1.0, -1.0, 0.5, 0.25]), $embedding->vector);
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('invalidPayloads')]
    public function testRefuses(array $change, string $reason): void
    {
        $this->expectException(InvalidEmbeddingPayload::class);
        $this->expectExceptionMessage($reason);

        Siglip2Embedding::fromAnalysisResult(array_merge(Siglip2Payloads::result([1.0]), $change));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidPayloads(): iterable
    {
        yield 'another schema' => [['schema' => 2], 'schema'];
        yield 'float32' => [['dtype' => 'f32'], 'dtype'];
        yield 'another dimension' => [['dim' => 768], 'dim'];
        yield 'dim as a string' => [['dim' => '1152'], 'dim'];
        yield 'no vector' => [['vector' => null], 'base64'];
        yield 'not base64' => [['vector' => '!!!'], 'base64'];
        yield 'too short' => [['vector' => base64_encode(Siglip2Payloads::pack([1.0], 768))], 'bytes'];
        yield 'odd byte count' => [['vector' => base64_encode(Siglip2Payloads::pack([1.0], 1152) . "\x00")], 'bytes'];
        yield 'NaN' => [['vector' => base64_encode("\x00\x7E" . Siglip2Payloads::pack([1.0], 1151))], 'NaN'];
        yield 'infinity' => [['vector' => base64_encode("\x00\x7C" . Siglip2Payloads::pack([1.0], 1151))], 'infinity'];
        yield 'all zeros' => [['vector' => base64_encode(Siglip2Payloads::pack([], 1152))], 'zeros'];
    }
}
