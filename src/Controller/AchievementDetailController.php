<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\GetAchievementHolders;
use SpeedPuzzling\Web\Query\GetAchievementMedal;
use SpeedPuzzling\Web\Services\CountryFilterOptions;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Xp\XpFeatureGate;
use SpeedPuzzling\Web\Services\Badges\LaunchStampWindow;
use SpeedPuzzling\Web\Value\BadgeTier;
use SpeedPuzzling\Web\Value\BadgeType;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\FilterPill;
use SpeedPuzzling\Web\Value\KeptRows;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Achievement holders directory (docs/features/xp-levels/ux-polish/design-spec.md §1 "Holders page", §8.2): the
 * hero with the member viewer's tier and medal number ("You hold Gold · No. 80 of 82", or "held at launch"), the
 * 5-seal ladder with holder counts, the newest holders of each tier as rows with their date ("at launch" for the
 * launch backfill's), the country filter. A constant number of statements whatever the number of holders (pinned by
 * a budget test).
 */
final class AchievementDetailController extends AbstractController
{
    /** "Show 100 more" adds this many listed holders to a tier's section */
    public const int MORE_STEP = 100;

    /** "Show all" lists at most this many (a tier never lists more on one page) */
    public const int MAX_SHOWN = 5000;

    public function __construct(
        readonly private GetAchievementHolders $getAchievementHolders,
        readonly private GetAchievementMedal $getAchievementMedal,
        readonly private LaunchStampWindow $launchStampWindow,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private XpFeatureGate $xpFeatureGate,
        readonly private RequestedKeptRows $requestedKeptRows,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/uspechy/{type}',
            'en' => '/en/achievements/{type}',
            'es' => '/es/logros/{type}',
            'ja' => '/ja/実績/{type}',
            'fr' => '/fr/succes/{type}',
            'de' => '/de/erfolge/{type}',
        ],
        name: 'achievement_detail',
    )]
    public function __invoke(Request $request, string $type): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($this->xpFeatureGate->isVisibleFor($profile) === false) {
            throw $this->createNotFoundException();
        }

        $badgeType = BadgeType::tryFrom($type);

        if ($badgeType === null || $badgeType->isTiered() === false) {
            throw $this->createNotFoundException();
        }

        $country = $request->query->getString('country');
        $country = $country !== '' ? strtolower($country) : null;

        // "Show 100 more" / "Show all" of one tier's section (a Turbo Frame per tier): which tier, how many listed
        $expandedTier = BadgeTier::tryFrom($request->query->getInt('tier'));
        $shown = $expandedTier !== null
            ? min(self::MAX_SHOWN, max(GetAchievementHolders::LISTED_PER_TIER, $request->query->getInt('shown')))
            : GetAchievementHolders::LISTED_PER_TIER;

        $heldAtLaunch = $this->launchStampWindow->current();
        $listKey = $badgeType->value . '|' . $country;
        $keptPerTier = [];

        // Back: every tier as far as it was expanded (assets/kept_rows.js), the page's own request without a tier
        foreach ($expandedTier === null ? BadgeTier::cases() : [] as $tier) {
            $kept = $this->requestedKeptRows->of('holders-' . $tier->value);

            if ($kept?->list === $listKey) {
                $keptPerTier[$tier->value] = $kept->rows;
            }
        }

        $sections = $this->getAchievementHolders->forType($badgeType, $country, $heldAtLaunch, $expandedTier, $shown, $keptPerTier);
        $keptRows = [];

        foreach ($sections as $section) {
            $listed = count($section->holders);
            $keptRows[$section->tier->value] = $listed > GetAchievementHolders::LISTED_PER_TIER
                ? new KeptRows($listKey, $listed)->attribute('holders-' . $section->tier->value)
                : null;
        }

        // The hero is the viewer's own highest tier (members only - which tiers a player holds is a membership perk),
        // else Bronze: the picture says "this is where you are", never a Diamond nobody asked about. Its number is
        // the medal's (GetAchievementMedal - the one serial rule of design-spec §2, §8.1)
        $viewerMedal = null;

        if ($profile !== null && $profile->activeMembership && $profile->achievementsOptedOut === false) {
            $medals = $this->getAchievementMedal->forPlayerAndType($profile->playerId, $badgeType);
            $viewerMedal = $medals === [] ? null : $medals[max(array_keys($medals))];
        }

        $viewerTotal = 0;

        foreach ($sections as $section) {
            if ($viewerMedal !== null && $section->tier === $viewerMedal->tier) {
                // "No. 335 of 334" can't happen: a holder counted since the counts were read still fits
                $viewerTotal = max($section->allCount, $viewerMedal->serial);
            }
        }

        // A change of the country keeps where Back goes (docs/features/return-url.md)
        $wayBack = ReturnUrl::tryFrom($request->query->getString('return')) !== null
            ? ['return' => $request->query->getString('return'), 'return_title' => $request->query->getString('return_title')]
            : [];
        $everyCountryUrl = $this->generateUrl('achievement_detail', ['type' => $badgeType->value, ...$wayBack]);
        $countryCode = CountryCode::fromCode($country);

        $response = $this->render('achievement_detail.html.twig', [
            'type' => $badgeType,
            'hero_tier' => $viewerMedal->tier ?? BadgeTier::Bronze,
            'viewer_medal' => $viewerMedal,
            'viewer_held_at_launch' => $viewerMedal !== null && $heldAtLaunch->holds($viewerMedal->earnedAt),
            'viewer_total' => $viewerTotal,
            'tier_sections' => $sections,
            'kept_rows' => $keptRows,
            'countries' => CountryFilterOptions::fromCodes($this->getAchievementHolders->countries($badgeType), $request->getLocale()),
            'selected_country' => $country,
            'filter_pills' => [
                $country === null
                    ? FilterPill::opens('country', 'country', 'ladder.country')
                    : FilterPill::chosen('country', 'country', $countryCode?->localizedName($request->getLocale()) ?? $country, isName: true, flag: $countryCode?->name, removeUrl: $everyCountryUrl),
            ],
            'filters_clear_url' => $everyCountryUrl,
            'way_back' => $wayBack,
            'more_step' => self::MORE_STEP,
        ]);

        // An expanded list is a state of the page, not a page of its own
        if ($expandedTier !== null) {
            $response->headers->set('X-Robots-Tag', 'noindex, follow');
        }

        return $response;
    }
}
