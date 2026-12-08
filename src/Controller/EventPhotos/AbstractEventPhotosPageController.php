<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventPhotos;

use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Exceptions\DraftNotVisible;
use SpeedPuzzling\Web\Query\GetEventPhotos;
use SpeedPuzzling\Web\Results\CompetitionReference;
use SpeedPuzzling\Web\Repository\EventPhotoRepository;
use SpeedPuzzling\Web\Results\EventPhotosCardFacts;
use SpeedPuzzling\Web\Results\EventPhotosSummary;
use SpeedPuzzling\Web\Results\SharedResultPhoto;
use SpeedPuzzling\Web\Results\SharedResultPhotoGroup;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\Card\PhotoCollageCard;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosFeature;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosHold;
use SpeedPuzzling\Web\Services\EventPhotos\GetEventPhotosCard;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\EventPhotosView;
use SpeedPuzzling\Web\Value\SharedResultPhotosPage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * An event's Photos page (docs/features/galleries.md §3.3, §6.2; E1, E2): two tabs, Official (the organisers' uploads -
 * the team uploads, arranges and deletes them there; one held for a reveal is the team's alone while it holds) and Community (the shared finish photos of the event's results; players' uploads - E3). Shared by the one-time event
 * and the series edition routes.
 *
 * - Event photos off (EVENT_PHOTOS): not found, before anything is read.
 * - A draft or an event that is not publicly visible exists only for its team (CompetitionEditVoter::COMPETITION_EDIT):
 *   DraftNotVisible for anybody else - checked by the concrete controller before the edition's redirect. The team gets a
 *   preview with a banner; its finishes appear once the event is public (nothing is published before).
 * - The team's Community tab lists the finishes it hid, marked, with Hide / Show again.
 * - Official opens only with photos or for the team; otherwise the page opens on Community (`?view=`).
 * - Never indexed. Guests may keep the shared 60 s cache (a hide reaches them that late at most - §3.4).
 *
 * Statements: the event, the summary, the tab's page (a guest: the event + 2) - the viewer's permissions besides for a
 * signed-in player, and for the team one more (how many photos it hid - EventPhotosSummary); on its Official tab one
 * more (whether it confirmed the rights before) and, while photos wait for a reveal, the rounds holding them.
 */
abstract class AbstractEventPhotosPageController extends AbstractController
{
    private GetEventPhotos $getEventPhotos;

    private EventPhotosFeature $eventPhotosFeature;

    private RetrieveLoggedUserProfile $retrieveLoggedUserProfile;

    private GetEventPhotosCard $getEventPhotosCard;

    private EventPhotosHold $eventPhotosHold;

    private EventPhotoRepository $eventPhotoRepository;

    #[Required]
    public function setEventPhotosPageServices(
        GetEventPhotos $getEventPhotos,
        EventPhotosFeature $eventPhotosFeature,
        RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        GetEventPhotosCard $getEventPhotosCard,
        EventPhotosHold $eventPhotosHold,
        EventPhotoRepository $eventPhotoRepository,
    ): void {
        $this->getEventPhotos = $getEventPhotos;
        $this->eventPhotosFeature = $eventPhotosFeature;
        $this->retrieveLoggedUserProfile = $retrieveLoggedUserProfile;
        $this->getEventPhotosCard = $getEventPhotosCard;
        $this->eventPhotosHold = $eventPhotosHold;
        $this->eventPhotoRepository = $eventPhotoRepository;
    }

    /**
     * @throws NotFoundHttpException with event photos off
     */
    protected function assertEnabled(): void
    {
        if ($this->eventPhotosFeature->isEnabled() === false) {
            throw $this->createNotFoundException();
        }
    }

    /**
     * Its team (or an admin) - asked of a signed-in viewer only, so a guest pays no statement for it
     */
    protected function isTeam(Competition $competition): bool
    {
        return $this->retrieveLoggedUserProfile->getProfile() !== null
            && $this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $competition->id->toString());
    }

    /**
     * @throws DraftNotVisible a draft or an event that is not public, for anybody but its team
     */
    protected function assertVisible(Competition $competition, bool $isTeam): void
    {
        if ($competition->isPubliclyVisible() === false && $isTeam === false) {
            throw new DraftNotVisible();
        }
    }

    /**
     * @param string $route event_photos | edition_photos
     * @param array<string, string> $routeParameters
     * @param null|array{name: string, url: string} $series an edition's series, for the crumbs
     */
    protected function renderPhotos(
        Competition $competition,
        CompetitionReference $reference,
        bool $isTeam,
        string $route,
        array $routeParameters,
        string $eventUrl,
        null|array $series,
        Request $request,
    ): Response {
        $competitionId = $competition->id->toString();
        $isPubliclyVisible = $competition->isPubliclyVisible();
        $summary = $this->getEventPhotos->summary($competitionId, $isTeam);
        $officialShown = $isTeam || $summary->official > 0;
        $view = EventPhotosView::chosen($request->query->get('view'), $officialShown, $summary->official > 0);

        $page = SharedResultPhotosPage::fromRequest(
            $request->query->get('page'),
            $view === EventPhotosView::Community ? $summary->community : $summary->official,
        );
        $photos = $view === EventPhotosView::Community && $summary->community > 0
            ? $this->getEventPhotos->community($competitionId, $isTeam, SharedResultPhotosPage::PAGE_SIZE, $page->offset())
            : [];
        $officialPhotos = $view === EventPhotosView::Official && $summary->official > 0
            ? $this->getEventPhotos->official($competitionId, $isTeam, SharedResultPhotosPage::PAGE_SIZE, $page->offset())
            : [];
        $teamOnOfficial = $isTeam && $view === EventPhotosView::Official;

        $title = $reference->displayName();
        $locale = $request->getLocale();

        $response = $this->render('event_photos/page.html.twig', [
            'competition_id' => $competitionId,
            'event_name' => $title,
            'event_url' => $eventUrl,
            'series' => $series,
            'is_team' => $isTeam,
            'is_publicly_visible' => $isPubliclyVisible,
            'summary' => $summary,
            'official_shown' => $officialShown,
            'view' => $view,
            'page' => $page,
            'route' => $route,
            'route_parameters' => $routeParameters,
            'groups' => SharedResultPhotoGroup::group($photos),
            'official_photos' => $officialPhotos,
            // The team's Official tab (E2): the rounds that hold its new photos back - only asked when some wait
            'holding_rounds' => $teamOnOfficial && $summary->heldOfficial > 0 ? $this->eventPhotosHold->holdingRounds($competitionId) : [],
            // "I may publish these photos…" is asked once per player per event (§4.4)
            'rights_confirmed' => $teamOnOfficial && $this->hasConfirmedRights($competitionId),
            // The page itself, without the tab: whoever opens it lands on the tab that has photos
            'share_url' => $isPubliclyVisible ? $this->generateUrl($route, $routeParameters, UrlGeneratorInterface::ABSOLUTE_URL) : null,
            'card_url' => $isPubliclyVisible ? $this->cardUrl($competition, $title, $view, $page, $photos, $summary, $locale) : null,
        ]);

        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    private function hasConfirmedRights(string $competitionId): bool
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        return $profile !== null && $this->eventPhotoRepository->hasOfficialFrom($competitionId, $profile->playerId);
    }

    /**
     * The og:image of a tab's first page: its card's version comes from what the page read - for a guest (a chat app's or
     * a crawler's fetch) exactly the card's facts (GetEventPhotos::cardFacts()), so it costs no statement. The card shows
     * the first Official photos everybody sees (the summary reads them), else the newest Community finishes (the
     * Community page's own rows - so with no Official photo only the Community tab links it). A signed-in viewer's own
     * view may differ: their link then answers the kept card of the current facts, `no-cache` (EventPhotosCardController).
     *
     * @param list<SharedResultPhoto> $photos
     */
    private function cardUrl(
        Competition $competition,
        string $title,
        EventPhotosView $view,
        SharedResultPhotosPage $page,
        array $photos,
        EventPhotosSummary $summary,
        string $pageLocale,
    ): null|string {
        if ($page->number !== 1 || ($summary->officialCovers === [] && $view !== EventPhotosView::Community)) {
            return null;
        }

        $covers = [];

        foreach ($photos as $photo) {
            if ($photo->isCover() && count($covers) < PhotoCollageCard::MAX_PHOTOS) {
                $covers[] = $photo->path;
            }
        }

        $locale = GetEventPhotosCard::locale($pageLocale);
        $facts = new EventPhotosCardFacts(
            competitionId: strtolower($competition->id->toString()),
            title: $title,
            dateFrom: $competition->dateFrom,
            dateTo: $competition->dateTo,
            covers: GetEventPhotos::cardCovers($summary->officialCovers, $covers),
            count: $summary->officialForEverybody + $summary->shownCommunity(),
        );

        return $this->generateUrl('event_photos_card', [
            'competitionId' => $facts->competitionId,
            'cardLocale' => $locale,
            'version' => $this->getEventPhotosCard->version($facts, $locale),
        ], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
