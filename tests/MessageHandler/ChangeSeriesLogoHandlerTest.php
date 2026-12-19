<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use SpeedPuzzling\Web\Message\ChangeSeriesLogo;
use SpeedPuzzling\Web\Repository\CompetitionSeriesRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;

final class ChangeSeriesLogoHandlerTest extends KernelTestCase
{
    public function testANewLogoIsStoredThenRemoved(): void
    {
        self::bootKernel();
        $messageBus = self::getContainer()->get(MessageBusInterface::class);
        $repository = self::getContainer()->get(CompetitionSeriesRepository::class);

        $imagePath = tempnam(sys_get_temp_dir(), 'series_logo_') . '.png';
        $image = imagecreatetruecolor(10, 10);
        assert($image !== false);
        imagepng($image, $imagePath);

        try {
            $messageBus->dispatch(new ChangeSeriesLogo(
                seriesId: CompetitionSeriesFixture::SERIES_EJJ,
                logo: new UploadedFile($imagePath, 'logo.png', 'image/png', null, true),
            ));
        } finally {
            @unlink($imagePath);
        }

        $logo = $repository->get(CompetitionSeriesFixture::SERIES_EJJ)->logo;
        self::assertNotNull($logo);
        self::assertStringStartsWith('competitions/' . CompetitionSeriesFixture::SERIES_EJJ . '-', $logo);

        // Neither a file nor remove = nothing changes
        $messageBus->dispatch(new ChangeSeriesLogo(seriesId: CompetitionSeriesFixture::SERIES_EJJ, logo: null));
        self::assertSame($logo, $repository->get(CompetitionSeriesFixture::SERIES_EJJ)->logo);

        $messageBus->dispatch(new ChangeSeriesLogo(seriesId: CompetitionSeriesFixture::SERIES_EJJ, logo: null, remove: true));
        self::assertNull($repository->get(CompetitionSeriesFixture::SERIES_EJJ)->logo);
    }
}
