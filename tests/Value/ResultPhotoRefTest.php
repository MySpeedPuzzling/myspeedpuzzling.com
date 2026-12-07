<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\ResultPhotoRef;

/**
 * docs/features/result-photos.md - what the photo row sends is read so that nothing in it can throw or name anything
 * but a photo of the result
 */
final class ResultPhotoRefTest extends TestCase
{
    public function testWithoutThePresenceMarkerTheRequestSaysNothingAboutThePhotos(): void
    {
        self::assertNull(ResultPhotoRef::listFrom(['result_photos' => ['form']]));
        self::assertSame([], ResultPhotoRef::listFrom(['result_photos_present' => '1']));
    }

    public function testRefsAreReadStrictlyInOrder(): void
    {
        $token = str_repeat('ab', 16);
        $refs = ResultPhotoRef::listFrom([
            'result_photos_present' => '1',
            'result_photos' => [
                'form',
                'upload:' . $token,
                'upload:' . $token,
                'upload:not-a-token',
                'stored:players/abc/1.jpg',
                'stored:../../etc/passwd',
                'stored:players/x y.jpg',
                'form',
                ['nested'],
                'stored:players/abc/2.jpg',
                'stored:players/abc/3.jpg',
                'stored:players/abc/4.jpg',
            ],
        ]);

        self::assertNotNull($refs);
        self::assertSame(
            ['form', 'upload:' . $token, 'stored:players/abc/1.jpg', 'stored:players/abc/2.jpg', 'stored:players/abc/3.jpg'],
            array_map(static fn (ResultPhotoRef $ref): string => $ref->toString(), $refs),
        );
    }

    public function testFormCountsOnlyFirst(): void
    {
        $refs = ResultPhotoRef::listFrom(['result_photos_present' => '1', 'result_photos' => ['stored:a.jpg', 'form']]);

        self::assertNotNull($refs);
        self::assertSame(['stored:a.jpg'], array_map(static fn (ResultPhotoRef $ref): string => $ref->toString(), $refs));
    }

    public function testLeftOutIsANumberUpToFive(): void
    {
        self::assertSame(0, ResultPhotoRef::leftOutFrom([]));
        self::assertSame(2, ResultPhotoRef::leftOutFrom(['result_photos_left_out' => '2']));
        self::assertSame(5, ResultPhotoRef::leftOutFrom(['result_photos_left_out' => '40']));
        self::assertSame(0, ResultPhotoRef::leftOutFrom(['result_photos_left_out' => '-1']));
    }
}
