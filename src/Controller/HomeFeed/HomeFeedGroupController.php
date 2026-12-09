<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\HomeFeed;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCard;
use SpeedPuzzling\Web\Services\HomeFeed\FeedSettingsProvider;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedFeature;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedReader;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\FeedRowIds;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A group card's expanded rows ("N more", a busy player, a puzzle's group), loaded into the card's frame when it is
 * opened (templates/home_feed/_group_body.html.twig, docs/features/home-feed/ranking.md "Group rows load on open"): the first page no
 * longer renders hundreds of rows nobody opened. The rows come as feed_event ids (FeedRowIds) and are read again
 * through every condition of the feed - personal, never shared-cached.
 */
final class HomeFeedGroupController extends AbstractController
{
    private const array TYPES = [FeedCard::MORE, FeedCard::BUSY, FeedCard::PUZZLE_GROUP];

    public function __construct(
        readonly private HomeFeedFeature $homeFeedFeature,
        readonly private HomeFeedReader $reader,
        readonly private FeedSettingsProvider $settingsProvider,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(path: '/{_locale}/hub/feed/group', name: 'hub_feed_group', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        if ($this->homeFeedFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $type = $request->query->getString('type');
        $frame = $request->query->getString('frame');

        if (in_array($type, self::TYPES, true) === false || preg_match('/^feed-[a-z]+-[0-9a-f-]{36}-rows$/', $frame) !== 1) {
            throw $this->createNotFoundException();
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $rows = $this->reader->groupRows($viewer, $this->settingsProvider->forViewer($viewer), FeedRowIds::decode($request->query->getString('rows')));

        $response = $this->render('home_feed/group_frame.html.twig', [
            'frame_id' => $frame,
            'card' => new FeedCard(type: $type, domId: substr($frame, 0, -5), at: $rows[0]->occurredAt ?? new DateTimeImmutable('@0'), rows: $rows),
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }
}
