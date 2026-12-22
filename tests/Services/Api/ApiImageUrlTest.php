<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\Api\ApiImageUrl;
use SpeedPuzzling\Web\Twig\ImageThumbnailTwigExtension;

final class ApiImageUrlTest extends TestCase
{
    #[DataProvider('providePaths')]
    public function testOf(null|string $path, null|string $expected): void
    {
        $imageUrl = new ApiImageUrl(new ImageThumbnailTwigExtension('https://img.example.com'));

        self::assertSame($expected, $imageUrl->of($path));
        // The same rules for a puzzle's picture, only bigger
        self::assertSame($expected === null ? null : str_replace('puzzle_small', 'puzzle_medium', $expected), $imageUrl->ofPuzzle($path));
    }

    /**
     * @return iterable<string, array{null|string, null|string}>
     */
    public static function providePaths(): iterable
    {
        yield 'no picture' => [null, null];
        yield 'an empty path is no picture' => ['', null];
        yield 'a blank path is no picture' => [' ', null];
        yield 'a path in a folder' => ['avatars/018b9c2b-1774311634.png', 'https://img.example.com/preset:puzzle_small/plain/avatars/018b9c2b-1774311634.png'];
        yield 'a leading slash' => ['/avatars/a.png', 'https://img.example.com/preset:puzzle_small/plain/avatars/a.png'];
        yield 'an old file name with spaces and brackets' => ['solar system-500.jpg (kopie).jpg', 'https://img.example.com/preset:puzzle_small/plain/solar%20system-500.jpg%20%28kopie%29.jpg'];
        yield 'an old file name with accents' => ['staw-gąsienicowy-500.png', 'https://img.example.com/preset:puzzle_small/plain/staw-g%C4%85sienicowy-500.png'];
    }
}
