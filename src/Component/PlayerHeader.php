<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use SpeedPuzzling\Web\Query\HasExistingConversation;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ComparisonSubjectRef;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\PlayerHeaderTab;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/**
 * The header of every page of one player (docs/features/player-header.md): who it is, what can be done with them and
 * their pages as tabs, or, on the owner's own form and history pages ($compact), a one-line strip.
 */
#[AsTwigComponent]
final class PlayerHeader
{
    /** The size the skill tier and the MSP Rating are of */
    public const int TIER_PIECES_COUNT = 500;

    public null|PlayerProfile $player = null;

    /** One of PlayerHeaderTab's values: the tab shown as the current one */
    public null|string $tab = null;

    /** The page belongs to its tab without being its page: the calendar, the achievements and the people one follows under Profile */
    public bool $within = false;

    /** The owner's form and history pages: a one-line strip instead of the header */
    public bool $compact = false;

    /** The player's name is the page's <h1> - on the pages without one of their own */
    public bool $heading = false;

    public null|PlayerHeaderTab $currentTab = null;

    /** @var list<PlayerHeaderTab> */
    public array $tabs = [];

    public bool $isOwnProfile = false;

    /** The profile itself, not a page behind it: the one with the owner's Share, and with Follow on a phone too */
    public bool $isProfile = false;

    /** Classes for a name that needs two lines on a phone (_player-header-slim.scss) */
    public string $nameLength = '';

    /** A private profile this viewer may not see (PrivateProfileAccess decided it in GetPlayerProfile) */
    public bool $isHidden = false;

    public bool $isInViewersFavorites = false;

    public bool $canMessage = false;

    /**
     * The compare button and its ⋯ menu items (docs/features/player-comparison.md, D11): 'add' (not in the viewer's
     * Solo line-up - a POST form), 'open' (in it - a link to the comparison), 'sign_in' (a guest) or null (own profile,
     * hidden private profile). Decided from the viewer's own profile row - no query.
     */
    public null|string $compare = null;

    /** ComparisonSubjectRef::toString() of this player - what the add/remove forms send */
    public null|string $comparisonRef = null;

    /**
     * The XP level ring around the avatar (docs/features/xp-levels/launch-2026-10.md): not for a player who opted out
     * of the experience system, nor for a private profile hidden from this viewer.
     */
    public bool $showLevelRing = false;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private HasExistingConversation $hasExistingConversation,
    ) {
    }

    #[PostMount]
    public function prepare(): void
    {
        $player = $this->player;
        assert($player !== null);

        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        $this->currentTab = $this->tab !== null ? PlayerHeaderTab::from($this->tab) : null;
        $this->isOwnProfile = $viewer !== null && $viewer->playerId === $player->playerId;
        $this->isHidden = $player->isPrivate && $this->isOwnProfile === false;
        $this->showLevelRing = $this->isHidden === false && $player->experienceSystemOptedOut === false;

        if ($this->compact) {
            return;
        }

        $this->isProfile = $this->currentTab === PlayerHeaderTab::Profile && $this->within === false;
        $this->nameLength = $this->isHidden ? '' : self::nameLength(PlayerDisplayName::of($player->playerName, $player->code));

        // A hidden private profile has nothing but its profile page
        if ($this->isHidden === false) {
            $this->tabs = array_values(array_filter(
                PlayerHeaderTab::cases(),
                fn (PlayerHeaderTab $tab): bool => $tab->isOwnerOnly() === false || $this->isOwnProfile,
            ));
        }

        if ($this->isOwnProfile === false && $this->isHidden === false) {
            $ref = ComparisonSubjectRef::player($player->playerId);
            $this->comparisonRef = $ref->toString();
            $this->compare = match (true) {
                $viewer === null => 'sign_in',
                $viewer->comparisonLineUp->contains($ref) => 'open',
                default => 'add',
            };
        }

        if ($viewer !== null && $this->isOwnProfile === false) {
            $this->isInViewersFavorites = in_array($player->playerId, $viewer->favoritePlayers, true);

            // The query only for the few who switched direct messages off
            $this->canMessage = $player->allowDirectMessages
                || $this->hasExistingConversation->acceptedBetween($viewer->playerId, $player->playerId);
        }
    }

    /** Beside two round buttons a phone has room for about 18 letters, the narrowest one for about 12; a capital takes half a letter more */
    private static function nameLength(string $name): string
    {
        // Letters twice as wide (Japanese) count twice
        $width = mb_strwidth($name) + intdiv((int) preg_match_all('/\p{Lu}/u', $name), 2);

        return ($width > 12 ? ' is-long' : '') . ($width > 18 ? ' is-longer' : '');
    }
}
