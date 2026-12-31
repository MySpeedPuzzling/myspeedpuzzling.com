<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetPlayersPerCountry;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use SpeedPuzzling\Web\Services\RememberedPages;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\CountryFilterOptions;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\RecordsFilter;
use SpeedPuzzling\Web\Value\RecordsFilterPills;
use SpeedPuzzling\Web\Value\RecordsPeriod;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Records (docs/features/leaderboards.md "Records"): the fastest time of every puzzler - or pair, or team - for one
 * piece count, narrowed by the filters (RecordsFilter). The preset boards keep the paths the Times boards always had
 * (/ladder/solo/500-pieces …, indexed, in the sitemap; 300 and 2000 solo added); every other combination is /records
 * with query parameters, noindex, its canonical the board without filters.
 */
final class RecordsController extends AbstractController
{
    public function __construct(
        readonly private GetPlayersPerCountry $getPlayersPerCountry,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private EventsPageDates $eventsPageDates,
        readonly private ClockInterface $clock,
        readonly private RememberedPages $rememberedPages,
    ) {
    }

    #[Route(path: ['cs' => '/rekordy', 'en' => '/en/records', 'es' => '/es/records', 'ja' => '/ja/記録', 'fr' => '/fr/records', 'de' => '/de/rekorde'], name: 'records')]
    #[Route(path: ['cs' => '/zebricek/jednotlivci/500-dilku', 'en' => '/en/ladder/solo/500-pieces', 'es' => '/es/escalera/individual/500-piezas', 'ja' => '/ja/リーダーボード/個人/500ピース', 'fr' => '/fr/classement/solo/500-pieces', 'de' => '/de/rangliste/einzelspieler/500-teile'], name: 'ladder_solo_500_pieces')]
    #[Route(path: ['cs' => '/zebricek/jednotlivci/1000-dilku', 'en' => '/en/ladder/solo/1000-pieces', 'es' => '/es/escalera/individual/1000-piezas', 'ja' => '/ja/リーダーボード/個人/1000ピース', 'fr' => '/fr/classement/solo/1000-pieces', 'de' => '/de/rangliste/einzelspieler/1000-teile'], name: 'ladder_solo_1000_pieces')]
    #[Route(path: ['cs' => '/zebricek/pary/500-dilku', 'en' => '/en/ladder/pairs/500-pieces', 'es' => '/es/escalera/parejas/500-piezas', 'ja' => '/ja/リーダーボード/ペア/500ピース', 'fr' => '/fr/classement/paires/500-pieces', 'de' => '/de/rangliste/paare/500-teile'], name: 'ladder_pairs_500_pieces')]
    #[Route(path: ['cs' => '/zebricek/pary/1000-dilku', 'en' => '/en/ladder/pairs/1000-pieces', 'es' => '/es/escalera/parejas/1000-piezas', 'ja' => '/ja/リーダーボード/ペア/1000ピース', 'fr' => '/fr/classement/paires/1000-pieces', 'de' => '/de/rangliste/paare/1000-teile'], name: 'ladder_pairs_1000_pieces')]
    #[Route(path: ['cs' => '/zebricek/skupiny/500-dilku', 'en' => '/en/ladder/groups/500-pieces', 'es' => '/es/escalera/grupos/500-piezas', 'ja' => '/ja/リーダーボード/グループ/500ピース', 'fr' => '/fr/classement/groupes/500-pieces', 'de' => '/de/rangliste/gruppen/500-teile'], name: 'ladder_groups_500_pieces')]
    #[Route(path: ['cs' => '/zebricek/skupiny/1000-dilku', 'en' => '/en/ladder/groups/1000-pieces', 'es' => '/es/escalera/grupos/1000-piezas', 'ja' => '/ja/リーダーボード/グループ/1000ピース', 'fr' => '/fr/classement/groupes/1000-pieces', 'de' => '/de/rangliste/gruppen/1000-teile'], name: 'ladder_groups_1000_pieces')]
    #[Route(path: ['cs' => '/zebricek/jednotlivci/300-dilku', 'en' => '/en/ladder/solo/300-pieces', 'es' => '/es/escalera/individual/300-piezas', 'ja' => '/ja/リーダーボード/個人/300ピース', 'fr' => '/fr/classement/solo/300-pieces', 'de' => '/de/rangliste/einzelspieler/300-teile'], name: 'ladder_solo_300_pieces')]
    #[Route(path: ['cs' => '/zebricek/jednotlivci/2000-dilku', 'en' => '/en/ladder/solo/2000-pieces', 'es' => '/es/escalera/individual/2000-piezas', 'ja' => '/ja/リーダーボード/個人/2000ピース', 'fr' => '/fr/classement/solo/2000-pieces', 'de' => '/de/rangliste/einzelspieler/2000-teile'], name: 'ladder_solo_2000_pieces')]
    #[Route(path: ['cs' => '/zebricek/jednotlivci/500-dilku/zeme/{countryCode}', 'en' => '/en/ladder/solo/500-pieces/country/{countryCode}', 'es' => '/es/escalera/individual/500-piezas/pais/{countryCode}', 'ja' => '/ja/リーダーボード/個人/500ピース/国/{countryCode}', 'fr' => '/fr/classement/solo/500-pieces/pays/{countryCode}', 'de' => '/de/rangliste/einzelspieler/500-teile/land/{countryCode}'], name: 'ladder_solo_500_pieces_country')]
    #[Route(path: ['cs' => '/zebricek/jednotlivci/1000-dilku/zeme/{countryCode}', 'en' => '/en/ladder/solo/1000-pieces/country/{countryCode}', 'es' => '/es/escalera/individual/1000-piezas/pais/{countryCode}', 'ja' => '/ja/リーダーボード/個人/1000ピース/国/{countryCode}', 'fr' => '/fr/classement/solo/1000-pieces/pays/{countryCode}', 'de' => '/de/rangliste/einzelspieler/1000-teile/land/{countryCode}'], name: 'ladder_solo_1000_pieces_country')]
    #[Route(path: ['cs' => '/zebricek/pary/500-dilku/zeme/{countryCode}', 'en' => '/en/ladder/pairs/500-pieces/country/{countryCode}', 'es' => '/es/escalera/parejas/500-piezas/pais/{countryCode}', 'ja' => '/ja/リーダーボード/ペア/500ピース/国/{countryCode}', 'fr' => '/fr/classement/paires/500-pieces/pays/{countryCode}', 'de' => '/de/rangliste/paare/500-teile/land/{countryCode}'], name: 'ladder_pairs_500_pieces_country')]
    #[Route(path: ['cs' => '/zebricek/pary/1000-dilku/zeme/{countryCode}', 'en' => '/en/ladder/pairs/1000-pieces/country/{countryCode}', 'es' => '/es/escalera/parejas/1000-piezas/pais/{countryCode}', 'ja' => '/ja/リーダーボード/ペア/1000ピース/国/{countryCode}', 'fr' => '/fr/classement/paires/1000-pieces/pays/{countryCode}', 'de' => '/de/rangliste/paare/1000-teile/land/{countryCode}'], name: 'ladder_pairs_1000_pieces_country')]
    #[Route(path: ['cs' => '/zebricek/skupiny/500-dilku/zeme/{countryCode}', 'en' => '/en/ladder/groups/500-pieces/country/{countryCode}', 'es' => '/es/escalera/grupos/500-piezas/pais/{countryCode}', 'ja' => '/ja/リーダーボード/グループ/500ピース/国/{countryCode}', 'fr' => '/fr/classement/groupes/500-pieces/pays/{countryCode}', 'de' => '/de/rangliste/gruppen/500-teile/land/{countryCode}'], name: 'ladder_groups_500_pieces_country')]
    #[Route(path: ['cs' => '/zebricek/skupiny/1000-dilku/zeme/{countryCode}', 'en' => '/en/ladder/groups/1000-pieces/country/{countryCode}', 'es' => '/es/escalera/grupos/1000-piezas/pais/{countryCode}', 'ja' => '/ja/リーダーボード/グループ/1000ピース/国/{countryCode}', 'fr' => '/fr/classement/groupes/1000-pieces/pays/{countryCode}', 'de' => '/de/rangliste/gruppen/1000-teile/land/{countryCode}'], name: 'ladder_groups_1000_pieces_country')]
    #[Route(path: ['cs' => '/zebricek/jednotlivci/300-dilku/zeme/{countryCode}', 'en' => '/en/ladder/solo/300-pieces/country/{countryCode}', 'es' => '/es/escalera/individual/300-piezas/pais/{countryCode}', 'ja' => '/ja/リーダーボード/個人/300ピース/国/{countryCode}', 'fr' => '/fr/classement/solo/300-pieces/pays/{countryCode}', 'de' => '/de/rangliste/einzelspieler/300-teile/land/{countryCode}'], name: 'ladder_solo_300_pieces_country')]
    #[Route(path: ['cs' => '/zebricek/jednotlivci/2000-dilku/zeme/{countryCode}', 'en' => '/en/ladder/solo/2000-pieces/country/{countryCode}', 'es' => '/es/escalera/individual/2000-piezas/pais/{countryCode}', 'ja' => '/ja/リーダーボード/個人/2000ピース/国/{countryCode}', 'fr' => '/fr/classement/solo/2000-pieces/pays/{countryCode}', 'de' => '/de/rangliste/einzelspieler/2000-teile/land/{countryCode}'], name: 'ladder_solo_2000_pieces_country')]
    public function __invoke(Request $request, null|string $countryCode = null): Response
    {
        $route = $request->attributes->getString('_route');
        $pathCountry = null;

        if ($countryCode !== null) {
            $pathCountry = CountryCode::fromCode($countryCode);

            if ($pathCountry === null) {
                throw $this->createNotFoundException();
            }
        }

        $pathType = null;
        $pathPieces = null;

        if (preg_match('/^ladder_(solo|pairs|groups)_(\d+)_pieces/', $route, $matches) === 1) {
            $pathType = $matches[1];
            $pathPieces = (int) $matches[2];
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $isMember = $profile !== null && $profile->activeMembership;
        // A country in the path is a filter of the address like the others
        $asked = $pathCountry === null ? $this->rememberedPages->asked($request, 'records') : $request;
        $filter = RecordsFilter::fromRequest($asked, $isMember, $pathType, $pathPieces, $pathCountry);
        $remembered = $this->rememberedPages->page($request, $asked, 'records', $filter->filterParams(), $this->address($filter), $this->placesWithoutAFilter());

        // /records naming a preset board is that board, its filters with it (the sheet's form is sent to /records)
        if ($route === 'records' && $filter->presetRoute() !== null && ($filter->lockedAsked === [] || $asked !== $request)) {
            // That board's own address brings them in a cookie of its own (Value\RememberedFiltersCookie). In its address they would look
            // like a link somebody sent, and nothing would be said of last time
            $isByCookie = $asked !== $request && $request->headers->has(RequestedKeptRows::HEADER) === false;

            return $this->redirect($this->address($isByCookie ? RecordsFilter::fromRequest($request, $isMember, $pathType, $pathPieces, $pathCountry) : $filter));
        }

        $noFilters = $filter->with(period: RecordsPeriod::AllTime, firstTryOnly: false, unboxedOnly: false);

        $canonical = $filter->canonical();

        $response = $this->render('records/index.html.twig', [
            'records_filter' => $filter,
            'remembered' => $remembered,
            // Nobody asked for the filters of a membership that ended: they came from last time
            'locked_asked' => $asked === $request ? $filter->lockedAsked : [],
            'board_filter_params' => $filter->filterParams(withCountry: false),
            'canonical_url' => $this->generateUrl($canonical['route'], $canonical['params'], 0),
            // Only members pick a country
            'countries' => $isMember ? $this->countries($request->getLocale()) : [],
            'is_member' => $isMember,
            'periods' => RecordsPeriod::cases(),
            'filter_pills' => RecordsFilterPills::of($filter, $isMember, $this->clock->now(), $this->ownDates($filter), $request->getLocale(), $this->address(...)),
            'filters_clear_url' => $this->address($isMember ? $noFilters->withoutCountry() : $noFilters),
        ]);

        if ($filter->isIndexable() === false) {
            $response->headers->set('X-Robots-Tag', 'noindex, follow');
        }

        return $response;
    }

    /**
     * @return list<array{code: string, name: string, count: int}>
     */
    private function countries(string $locale): array
    {
        $playersByCode = [];

        foreach ($this->getPlayersPerCountry->count() as $players) {
            if ($players->countryCode !== null) {
                $playersByCode[$players->countryCode->name] = $players->playersCount;
            }
        }

        return CountryFilterOptions::withCounts($playersByCode, $locale);
    }

    /**
     * One switch for every type and piece count
     *
     * @return list<string>
     */
    private function placesWithoutAFilter(): array
    {
        $places = [$this->generateUrl('records')];

        foreach (RecordsFilter::PRESETS as $type => $pieces) {
            foreach ($pieces as $count) {
                $places[] = $this->generateUrl("ladder_{$type}_{$count}_pieces");
            }
        }

        return $places;
    }

    private function address(RecordsFilter $filter): string
    {
        $link = $filter->link();

        return $this->generateUrl($link['route'], $link['params']);
    }

    private function ownDates(RecordsFilter $filter): string
    {
        $day = fn (null|DateTimeImmutable $day): string => $day !== null ? $this->eventsPageDates->format($day, 'yMMMd') : '…';

        return $day($filter->customFrom) . ' – ' . $day($filter->customTo);
    }
}
