<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetBadgeCatalog;
use SpeedPuzzling\Web\Query\GetBadges;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Services\AchievementCatalogueRows;
use SpeedPuzzling\Web\Services\AchievementRarityProvider;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Xp\XpFeatureGate;
use SpeedPuzzling\Web\Services\Badges\LaunchStampWindow;
use SpeedPuzzling\Web\Value\AchievementCatalogueFilter;
use SpeedPuzzling\Web\Value\AchievementOrder;
use SpeedPuzzling\Web\Value\BadgeType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A player's achievements - the "Achievements" tab of the player pages (docs/features/player-header.md): the same
 * layout as the catalogue (docs/features/xp-levels/ux-polish/design-spec.md §1) filled with that player's tiers and
 * progress - summary "13 of 16 achievements · 41 of 80 tiers" (tiered only), the closest next steps (the owner only,
 * design-spec §8.6: a visitor came to see what someone has), All / Earned / Next up / Rarest first and the shelf.
 *
 * Only members have achievements: a member's page is public (private profile and blocklist rules like every player
 * page), a non-member's page exists for its owner only (one line about membership), anybody else is sent to the
 * profile. Behind the launch switch (XpFeatureGate). Opting out of XP does not hide achievements - they are not XP
 * (the showcase on the profile follows the same rule). "Hide my achievements" does (docs/features/opt-out.md): anybody
 * else is sent to the profile, the owner gets one line saying where to show them again.
 */
final class PlayerAchievementsController extends AbstractController
{
    public function __construct(
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private GetBadges $getBadges,
        readonly private GetBadgeCatalog $getBadgeCatalog,
        readonly private AchievementRarityProvider $achievementRarityProvider,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private XpFeatureGate $xpFeatureGate,
        readonly private TranslatorInterface $translator,
        readonly private ClockInterface $clock,
        readonly private LaunchStampWindow $launchStampWindow,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/uspechy-hrace/{playerId}',
            'en' => '/en/player-achievements/{playerId}',
            'es' => '/es/logros-jugador/{playerId}',
            'ja' => '/ja/プレイヤー実績/{playerId}',
            'fr' => '/fr/succes-joueur/{playerId}',
            'de' => '/de/spieler-erfolge/{playerId}',
        ],
        name: 'player_achievements',
    )]
    public function __invoke(Request $request, string $playerId): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($this->xpFeatureGate->isVisibleFor($viewer) === false) {
            throw $this->createNotFoundException();
        }

        try {
            $player = $this->getPlayerProfile->byId($playerId);
        } catch (PlayerNotFound) {
            $this->addFlash('warning', $this->translator->trans('flashes.player_not_found'));

            return $this->redirectToRoute('players');
        }

        $isOwn = $viewer?->playerId === $player->playerId;

        if (($player->isPrivate && $isOwn === false) || ($player->activeMembership === false && $isOwn === false)) {
            return $this->redirectToRoute('player_profile', ['playerId' => $player->playerId]);
        }

        if ($player->achievementsOptedOut) {
            if ($isOwn === false) {
                return $this->redirectToRoute('player_profile', ['playerId' => $player->playerId]);
            }

            return $this->render('player_achievements_hidden.html.twig', [
                'player' => $player,
            ]);
        }

        $lists = null;
        /** @var list<BadgeType> $singleBadges */
        $singleBadges = [];
        /** @var list<string> $unrevealedSingles */
        $unrevealedSingles = [];

        if ($player->activeMembership) {
            // One read of the player's badge rows feeds both the catalogue groups and the single-tier ones
            $badges = $this->getBadges->allEarnedTiers($player->playerId);
            $catalog = $this->getBadgeCatalog->forPlayer($player->playerId, $badges);
            $lists = AchievementCatalogueRows::build(
                $catalog,
                $this->achievementRarityProvider->percentages(),
                personal: true,
                revealFlow: $isOwn,
                newSince: $isOwn ? $this->clock->now()->modify('-' . BadgesOverviewController::NEW_FOR_DAYS . ' days') : null,
                heldAtLaunch: $this->launchStampWindow->current(),
                // Everybody sees the progress (Jan 2026-10-11, over design-spec §8.6) - except the streak numbers of an
                // owner who switched streaks off
                hideProgressOf: $isOwn === false && $player->streakOptedOut ? [BadgeType::Streak] : [],
            );

            // The single-tier ones (Early Adopter, Santa Claus) are no catalogue rows - the held ones are shelved with
            // the earned ones
            $singleBadges = BadgeType::heldSingleTier($badges);

            // The owner's unrevealed one is the "?" cell leading to the reveal page, like an unrevealed tier - never
            // the finished badge before its reveal (everyone else always sees the finished badge)
            foreach ($badges as $badge) {
                if ($isOwn && $badge->type->isTiered() === false && $badge->isRevealed() === false) {
                    $unrevealedSingles[] = $badge->type->value;
                }
            }
        }

        // The owner picks what is shown (All · Earned · Next up) and its order; a visitor gets one list, rarest first -
        // what the player holds, the rarest leading, the single-tier ones before everything (Jan 2026-10-11)
        if ($isOwn) {
            $filters = BadgesOverviewController::MEMBER_FILTERS;
            $show = $request->query->getString('show');
            $filter = AchievementCatalogueFilter::tryFrom($show) ?? AchievementCatalogueFilter::All;
            // "Rarest first" was one of the filters: links to it keep working
            $order = AchievementOrder::tryFrom($show === 'rarest' ? $show : $request->query->getString('order')) ?? AchievementOrder::Usual;
        } else {
            $filters = [];
            $filter = AchievementCatalogueFilter::All;
            $order = AchievementOrder::RarestFirst;
        }

        return $this->render('player_achievements.html.twig', [
            'player' => $player,
            'is_own' => $isOwn,
            'filter' => $filter,
            'filters' => $filters,
            'order' => $order,
            'lists' => $lists,
            'rows' => $lists?->rows($filter, $order) ?? [],
            'filter_counts' => [
                AchievementCatalogueFilter::All->value => ($lists?->count(AchievementCatalogueFilter::All) ?? 0) + count($singleBadges),
                AchievementCatalogueFilter::Earned->value => ($lists?->count(AchievementCatalogueFilter::Earned) ?? 0) + count($singleBadges),
                AchievementCatalogueFilter::NextUp->value => $lists?->count(AchievementCatalogueFilter::NextUp) ?? 0,
            ],
            // The held single-tier ones sit with the earned ones (All, Earned) - they have no progress nor rarity
            'single_badges' => $singleBadges,
            'singles_first' => $order === AchievementOrder::RarestFirst,
            'unrevealed_singles' => $unrevealedSingles,
            'shown_singles' => $filter === AchievementCatalogueFilter::NextUp ? [] : $singleBadges,
        ]);
    }
}
