<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Sentry;

use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\CaptionCopyPhoto;
use SpeedPuzzling\Web\Services\Sentry\GenericObjectSerializer;

/**
 * The caption of a photo of a copy is what the owner typed about their own puzzle (docs/features/collections/
 * home-collection/README.md "Photos of your copy") - a message carrying it, as Sentry sees it in a failed handler's
 * context, keeps everything else and withholds the caption.
 */
final class CopyPhotoCaptionSentryTest extends TestCase
{
    public function testTheCaptionIsWithheldFromSentry(): void
    {
        $itemId = Uuid::uuid7()->toString();
        $serialized = (string) json_encode(new GenericObjectSerializer()(new CaptionCopyPhoto($itemId, Uuid::uuid7()->toString(), Uuid::uuid7()->toString(), 'quoll-chewed-the-box')));

        self::assertStringNotContainsString('quoll-chewed-the-box', $serialized);
        self::assertStringContainsString($itemId, $serialized, 'The ids stay - they explain the failure');
    }
}
