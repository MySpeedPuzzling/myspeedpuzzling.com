<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\ResultPhotos;

use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosVisibility;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingViewer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The gallery fragments of ResultPhotosVisibility (docs/features/galleries.md §3.1) - and the grids' fragments word for
 * word as they were before galleries (G0 added two fragments, it changed none). What they select is
 * GetSharedResultPhotosGalleriesTest's.
 */
final class ResultPhotosVisibilityGalleryTest extends KernelTestCase
{
    /** sqlShownToEveryone('pst', 'puzzle') at 462a6d36b, before G0 */
    private const string BEFORE_GALLERIES = "(CASE WHEN NOT EXISTS (SELECT 1 FROM result_media photo_media WHERE photo_media.puzzle_solving_time_id = pst.id AND photo_media.photos_public) THEN false WHEN pst.created_via IS NOT DISTINCT FROM 'event_import' THEN false WHEN puzzle.hide_until IS NOT NULL AND puzzle.hide_until > :now::timestamp THEN false WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN false ELSE NOT EXISTS (SELECT 1 FROM player photo_member WHERE (photo_member.id = pst.player_id OR photo_member.id IN (SELECT (photo_slot.puzzler ->> 'player_id')::uuid FROM json_array_elements(pst.team -> 'puzzlers') AS photo_slot(puzzler) WHERE photo_slot.puzzler ->> 'player_id' IS NOT NULL)) AND photo_member.is_private) END)";

    private const string NOT_THE_OWNER = " AND photo_member.id <> CAST(:ownerId AS UUID))";

    public function testTheGridsFragmentsAreWhatTheyWere(): void
    {
        self::bootKernel();
        $visibility = self::getContainer()->get(ResultPhotosVisibility::class);

        self::assertSame(self::BEFORE_GALLERIES, ResultPhotosVisibility::sqlShownToEveryone('pst', 'puzzle'));
        // Without a viewer nobody is revealed: the viewer's fragment is the same text
        self::assertSame(self::BEFORE_GALLERIES, $visibility->sqlShownToOthers('pst', 'puzzle'));
        self::assertStringNotContainsString('<>', $visibility->sqlShownToOthers('pst', 'puzzle'));
    }

    public function testInsideAGalleryOnlyTheOwnersOwnPrivacyIsNotAsked(): void
    {
        self::bootKernel();
        $visibility = self::getContainer()->get(ResultPhotosVisibility::class);
        $expected = substr(self::BEFORE_GALLERIES, 0, -strlen(') END)')) . self::NOT_THE_OWNER . ' END)';

        self::assertSame($expected, ResultPhotosVisibility::sqlShownInOwnersGalleryToEveryone('pst', 'puzzle', ':ownerId'));
        self::assertSame($expected, $visibility->sqlShownInOwnersGallery('pst', 'puzzle', ':ownerId'));
    }

    public function testEveryOtherMemberGoesThroughTheViewersAllowListOnlyInTheViewersFragment(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        // PLAYER_WITH_FAVORITES is on the private player's allow list (PrivateProfileViewerFixture)
        TestingViewer::signIn($container, PlayerFixture::PLAYER_WITH_FAVORITES);
        $visibility = $container->get(ResultPhotosVisibility::class);

        self::assertStringContainsString(PlayerFixture::PLAYER_PRIVATE, $visibility->sqlShownInOwnersGallery('pst', 'puzzle', ':ownerId'));
        self::assertStringContainsString(self::NOT_THE_OWNER, $visibility->sqlShownInOwnersGallery('pst', 'puzzle', ':ownerId'));
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, ResultPhotosVisibility::sqlShownInOwnersGalleryToEveryone('pst', 'puzzle', ':ownerId'), 'The card is the same for everybody');
    }
}
