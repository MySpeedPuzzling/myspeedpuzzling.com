<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Gallery;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\EventSubscriber\SharedGalleryCacheSubscriber;
use SpeedPuzzling\Web\Results\GalleryView;
use SpeedPuzzling\Web\Services\Gallery\GalleryAccess;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\GalleryResolvedBy;
use SpeedPuzzling\Web\Value\GallerySource;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The matrix of docs/features/galleries.md §3.2 on hand-built GalleryView rows - both resolutions (by token, by id).
 * Every "no" has a "yes" next to it that differs in one thing only.
 */
final class GalleryAccessTest extends KernelTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string CHOSEN = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string OTHER = PlayerFixture::PLAYER_REGULAR;
    private const string ADMIN = PlayerFixture::PLAYER_ADMIN;

    /**
     * @param array<string, bool> $row
     */
    #[DataProvider('provideMatrix')]
    public function testTheMatrix(GalleryVisibility $visibility, null|string $viewer, array $row, bool $byToken, bool $byId, bool $locksTheCache): void
    {
        $access = $this->accessAs($viewer);
        $gallery = self::gallery($visibility, $viewer, ...$row);

        self::assertSame($byToken, $access->canView($gallery, GalleryResolvedBy::Token), 'By token');
        self::assertSame($locksTheCache, $access->hasShownSharedGallery(), 'The shared cache lock');
        self::assertSame($byId, $access->canView($gallery, GalleryResolvedBy::Id), 'By id');
    }

    /**
     * @return iterable<string, array{GalleryVisibility, null|string, array<string, bool>, bool, bool, bool}>
     */
    public static function provideMatrix(): iterable
    {
        foreach (GalleryVisibility::cases() as $visibility) {
            yield "{$visibility->value}: the owner sees everything" => [$visibility, self::OWNER, ['ownerIsPrivate' => true], true, true, false];
            yield "{$visibility->value}: the owner, hidden by moderators" => [$visibility, self::OWNER, ['hidden' => true], true, true, false];
            yield "{$visibility->value}: nobody else while hidden by moderators" => [$visibility, self::CHOSEN, ['hidden' => true, 'chosen' => true, 'allowList' => true], false, false, false];
            yield "{$visibility->value}: not an admin either while hidden" => [$visibility, self::ADMIN, ['hidden' => true], false, false, false];
            yield "{$visibility->value}: a blocked chosen viewer" => [$visibility, self::CHOSEN, ['blocked' => true, 'chosen' => true, 'allowList' => false], false, false, false];
        }

        yield 'only_me: a chosen row grants nothing' => [GalleryVisibility::OnlyMe, self::CHOSEN, ['chosen' => true], false, false, false];
        yield 'only_me: a guest' => [GalleryVisibility::OnlyMe, null, [], false, false, false];
        yield 'only_me: not an admin by id' => [GalleryVisibility::OnlyMe, self::ADMIN, [], false, false, false];

        yield 'chosen: the chosen viewer, public owner' => [GalleryVisibility::Chosen, self::CHOSEN, ['chosen' => true], true, true, true];
        yield 'chosen: somebody not chosen' => [GalleryVisibility::Chosen, self::OTHER, [], false, false, false];
        yield 'chosen: a guest with the link' => [GalleryVisibility::Chosen, null, [], false, false, false];
        yield 'chosen: private owner, chosen but not on the allow list' => [GalleryVisibility::Chosen, self::CHOSEN, ['chosen' => true, 'ownerIsPrivate' => true], false, false, false];
        yield 'chosen: private owner, chosen and on the allow list' => [GalleryVisibility::Chosen, self::CHOSEN, ['chosen' => true, 'ownerIsPrivate' => true, 'allowList' => true], true, true, true];
        yield 'chosen: on the allow list but not chosen' => [GalleryVisibility::Chosen, self::OTHER, ['ownerIsPrivate' => true, 'allowList' => true], false, false, false];

        yield 'link: a guest by token, never by id' => [GalleryVisibility::Link, null, [], true, false, false];
        yield 'link: another player by token, never by id' => [GalleryVisibility::Link, self::OTHER, [], true, false, false];
        yield 'link: a chosen row changes nothing' => [GalleryVisibility::Link, self::CHOSEN, ['chosen' => true], true, false, false];
        yield 'link: blocked either way' => [GalleryVisibility::Link, self::OTHER, ['blocked' => true], false, false, false];
        yield 'link: an admin by id (a report)' => [GalleryVisibility::Link, self::ADMIN, [], true, true, false];
        yield 'link: private owner who did not confirm' => [GalleryVisibility::Link, null, ['ownerIsPrivate' => true], false, false, false];
        yield 'link: private owner who did not confirm, allow-listed viewer' => [GalleryVisibility::Link, self::OTHER, ['ownerIsPrivate' => true, 'allowList' => true], false, false, false];
        yield 'link: private owner who confirmed' => [GalleryVisibility::Link, null, ['ownerIsPrivate' => true, 'linkConfirmed' => true], true, false, false];

        yield 'profile: a guest, public owner' => [GalleryVisibility::Profile, null, [], true, true, false];
        yield 'profile: another player, public owner' => [GalleryVisibility::Profile, self::OTHER, [], true, true, false];
        yield 'profile: blocked either way' => [GalleryVisibility::Profile, self::OTHER, ['blocked' => true], false, false, false];
        yield 'profile: a guest, private owner' => [GalleryVisibility::Profile, null, ['ownerIsPrivate' => true], false, false, false];
        yield 'profile: another player, private owner' => [GalleryVisibility::Profile, self::OTHER, ['ownerIsPrivate' => true], false, false, false];
        yield 'profile: on the private owner\'s allow list' => [GalleryVisibility::Profile, self::OTHER, ['ownerIsPrivate' => true, 'allowList' => true], true, true, true];
        yield 'profile: chosen counts as any other signed-in' => [GalleryVisibility::Profile, self::CHOSEN, ['ownerIsPrivate' => true, 'chosen' => true], false, false, false];
    }

    public function testARowReadForSomebodyElseDecidesNothing(): void
    {
        $access = $this->accessAs(self::CHOSEN);

        self::assertFalse($access->canView(self::gallery(GalleryVisibility::Link, self::OTHER), GalleryResolvedBy::Token));
        self::assertFalse($access->canView(self::gallery(GalleryVisibility::Link, null), GalleryResolvedBy::Token), 'A guest\'s row for a signed-in viewer');
        self::assertFalse($access->canView(self::gallery(GalleryVisibility::OnlyMe, self::OWNER), GalleryResolvedBy::Id), 'The owner\'s row in another viewer\'s hands');
        self::assertTrue($access->canView(self::gallery(GalleryVisibility::Link, strtoupper(self::CHOSEN)), GalleryResolvedBy::Token));

        $guest = $this->accessAs(null);
        self::assertFalse($guest->canView(self::gallery(GalleryVisibility::Link, self::OTHER), GalleryResolvedBy::Token), 'A signed-in viewer\'s row for a guest');
    }

    public function testOnlyTheOwnerEdits(): void
    {
        self::assertTrue($this->accessAs(self::OWNER)->canEdit(self::gallery(GalleryVisibility::Link, self::OWNER)));
        self::assertFalse($this->accessAs(self::ADMIN)->canEdit(self::gallery(GalleryVisibility::Link, self::ADMIN)));
        self::assertFalse($this->accessAs(self::CHOSEN)->canEdit(self::gallery(GalleryVisibility::Chosen, self::CHOSEN, chosen: true)));
        self::assertFalse($this->accessAs(null)->canEdit(self::gallery(GalleryVisibility::Link, null)));
    }

    public function testAGalleryShownBecauseOfWhoTheViewerIsNeverReachesASharedCache(): void
    {
        $access = $this->accessAs(self::CHOSEN);
        $subscriber = new SharedGalleryCacheSubscriber($access);

        $response = $this->respond($subscriber);
        self::assertNotSame('no-store, private', $response->headers->get('Cache-Control'));

        self::assertTrue($access->canView(self::gallery(GalleryVisibility::Chosen, self::CHOSEN, chosen: true), GalleryResolvedBy::Token));
        $response = $this->respond($subscriber);
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));

        $access->reset();
        self::assertFalse($access->hasShownSharedGallery(), 'Worker mode: the next request starts clean');
    }

    private function respond(SharedGalleryCacheSubscriber $subscriber): Response
    {
        $response = new Response();
        $response->setPublic();
        $response->setMaxAge(60);
        $subscriber->onResponse(new ResponseEvent(self::$kernel ?? throw new \LogicException(), new Request(), HttpKernelInterface::MAIN_REQUEST, $response));

        return $response;
    }

    private function accessAs(null|string $playerId): GalleryAccess
    {
        self::bootKernel();
        $container = self::getContainer();

        if ($playerId === null) {
            TestingViewer::signOut($container);
        } else {
            TestingViewer::signIn($container, $playerId);
        }

        $access = $container->get(GalleryAccess::class);
        $access->reset();

        return $access;
    }

    private static function gallery(
        GalleryVisibility $visibility,
        null|string $viewer,
        bool $ownerIsPrivate = false,
        bool $blocked = false,
        bool $allowList = false,
        bool $chosen = false,
        bool $hidden = false,
        bool $linkConfirmed = false,
    ): GalleryView {
        return new GalleryView(
            galleryId: '018d000a-0000-0000-0000-000000000001',
            source: GallerySource::Album,
            visibility: $visibility,
            title: 'Wasgij',
            description: null,
            shareToken: 'AbCdEfGhJkLmNpQrStUvWx',
            linkStoppedAt: null,
            coverSolvingTimeId: null,
            linkSharedWhilePrivate: $linkConfirmed,
            hiddenByModerators: $hidden,
            updatedAt: TestClock::now(),
            ownerId: self::OWNER,
            ownerName: 'Owner',
            ownerCode: 'owner',
            ownerAvatar: null,
            ownerIsPrivate: $ownerIsPrivate,
            viewerId: $viewer,
            blockedEitherWay: $blocked,
            viewerOnAllowList: $allowList,
            viewerChosen: $chosen,
        );
    }
}
