<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Gallery;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\Gallery\GalleryReportProof;

final class GalleryReportProofTest extends TestCase
{
    private const string GALLERY = '018d000a-0000-0000-0000-000000000001';
    private const string TOKEN = 'AbCdEfGhJkLmNpQrStUvWx';

    public function testTheProofOpensTheReportOfThisGalleryWithThisLinkOnly(): void
    {
        $proof = new GalleryReportProof('secret');
        $value = $proof->of(self::GALLERY, self::TOKEN);

        self::assertSame(16, strlen($value));
        self::assertTrue($proof->isValid($value, strtoupper(self::GALLERY), self::TOKEN));
        self::assertFalse($proof->isValid($value, self::GALLERY, 'ZbCdEfGhJkLmNpQrStUvWx'), 'A reset link closes it');
        self::assertFalse($proof->isValid($value, '018d000a-0000-0000-0000-000000000002', self::TOKEN));
        self::assertFalse(new GalleryReportProof('another secret')->isValid($value, self::GALLERY, self::TOKEN));
        self::assertFalse($proof->isValid('', self::GALLERY, self::TOKEN));
    }
}
