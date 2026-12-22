<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Api\V1;

/**
 * The absolute URL next to every storage path of API v1 (docs/features/api/README.md "Image URLs"): `image` +
 * `image_url`, `avatar` + `avatar_url`, … The path is what it always was; the URL is null exactly when the path is.
 */
trait ImageUrlAssertions
{
    /**
     * The path field holds exactly $expectedPath and its _url sibling the URL of that very path - null with null.
     *
     * @param array<array-key, mixed> $item
     */
    private static function assertImage(null|string $expectedPath, array $item, string $field = 'image'): void
    {
        self::assertArrayHasKey($field, $item);
        self::assertArrayHasKey($field . '_url', $item);
        self::assertSame($expectedPath, $item[$field], $field);
        self::assertSame($expectedPath === null ? null : self::expectedImageUrl($expectedPath, $field), $item[$field . '_url'], $field . '_url');
    }

    /**
     * Built here on purpose, not by the service under test
     */
    private static function expectedImageUrl(string $path, string $field): string
    {
        $host = self::getContainer()->getParameter('nginxProxyBaseUrl');
        self::assertMatchesRegularExpression('#^https?://#', $host);

        // A puzzle's picture is bigger than an avatar or a logo
        $preset = in_array($field, ['image', 'puzzle_image'], true) ? 'puzzle_medium' : 'puzzle_small';

        return $host . '/preset:' . $preset . '/plain/' . $path;
    }
}
