<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultPhotos;

use Closure;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Who sees a result's photos (docs/features/result-photos.md §4) - the one SQL fragment every reader that shows photos
 * to somebody else than whoever may edit the result goes through.
 *
 * A result's photos are shown to others when ALL of this holds:
 * - its player switched "Show to others" on (`result_media.photos_public`) - no row means private, whatever the
 *   player's default says (the default only pre-sets the form's switch);
 * - it is not an imported event result (those have no photos of their own);
 * - its puzzle is not hidden: neither `hide_until` nor `hide_image_until` in the future - a secret competition puzzle
 *   before its reveal and a placeholder hidden by hand alike (the raw dates on purpose: PuzzleSecrecy leaves approved
 *   placeholders out);
 * - it is no result of an online round without the box picture that is not over for everybody yet
 *   (UnboxedRoundPhotosHold);
 * - nobody of it is masked for the viewer: its tracker and every registered member of a pair/team is public or on
 *   the viewer's allow list (PrivateProfileAccess). A blocked member hides the whole result already
 *   (HiddenPlayers::sqlExcludeTeam() of the calling query).
 *
 * A result that needs verification keeps its photos on the result itself (the profile row, the result detail).
 */
final class ResultPhotosVisibility implements ResetInterface
{
    private bool $resolved = false;

    private null|string $viewerId = null;

    public function __construct(
        readonly private PrivateProfileAccess $privateProfileAccess,
        readonly private Security $security,
        /**
         * A closure, not the service, like PrivateProfileAccess's: the profile lookup must not be built for every query
         *
         * @var Closure(): RetrieveLoggedUserProfile
         */
        #[AutowireServiceClosure(RetrieveLoggedUserProfile::class)]
        readonly private Closure $retrieveLoggedUserProfile,
    ) {
    }

    /**
     * Boolean SQL for a reader that does not know its viewer (the profile's results): whoever may edit the result -
     * the signed-in player of this request, inlined - or sqlShownToOthers(). Without a signed-in web viewer (a guest,
     * the API, cron) only the latter.
     */
    public function sqlVisibleToViewer(string $pstAlias, string $puzzleAlias, string $nowParameter = ':now'): string
    {
        $shown = $this->sqlShownToOthers($pstAlias, $puzzleAlias, $nowParameter);
        $viewerId = $this->viewerId();
        $editable = $viewerId !== null ? ' WHEN ' . self::sqlEditableBy($pstAlias, "'{$viewerId}'") . ' THEN true' : '';

        // Only a result with a photo asks: nearly every result has none
        return "(CASE WHEN {$pstAlias}.finished_puzzle_photo IS NULL THEN false{$editable} ELSE {$shown} END)";
    }

    /**
     * sqlVisibleToViewer() in a list of `$profileParameter`'s own results (the profile's Solved puzzles): whoever may
     * edit the result sees its photos; others not those the player hid from their profile, with the eye or the setting
     * (ProfileHiddenResultPhotosRule::sqlHidden())
     */
    public function sqlVisibleOnProfile(string $pstAlias, string $puzzleAlias, string $profileParameter, string $nowParameter = ':now'): string
    {
        $visible = $this->sqlVisibleToViewer($pstAlias, $puzzleAlias, $nowParameter);
        $hidden = ProfileHiddenResultPhotosRule::sqlHidden($pstAlias, $profileParameter);

        return "(CASE WHEN {$pstAlias}.finished_puzzle_photo IS NULL THEN false"
            . " WHEN {$hidden} AND NOT {$this->sqlEditableByViewer($pstAlias)} THEN false ELSE {$visible} END)";
    }

    /**
     * Boolean SQL: the signed-in player of this request may edit the result (sqlEditableBy(), the viewer inlined as a
     * checked uuid) - false for a guest, the API, cron
     */
    public function sqlEditableByViewer(string $pstAlias): string
    {
        $viewerId = $this->viewerId();

        return $viewerId !== null ? self::sqlEditableBy($pstAlias, "'{$viewerId}'") : 'false';
    }

    public function reset(): void
    {
        $this->resolved = false;
        $this->viewerId = null;
    }

    private function viewerId(): null|string
    {
        if ($this->resolved === false) {
            $this->resolved = true;

            if ($this->security->getUser() instanceof UserAccount) {
                $playerId = ($this->retrieveLoggedUserProfile)()->getProfile()?->playerId;

                // Inlined into SQL: nothing but a uuid gets through
                $this->viewerId = $playerId !== null && Uuid::isValid($playerId) ? strtolower($playerId) : null;
            }
        }

        return $this->viewerId;
    }

    /**
     * Boolean SQL: the photos of `$pstAlias` (a puzzle_solving_time alias) may be shown to the current viewer as
     * somebody who may not edit it. `$puzzleAlias` is its puzzle; bind :now ('Y-m-d H:i:s').
     */
    public function sqlShownToOthers(string $pstAlias, string $puzzleAlias, string $nowParameter = ':now'): string
    {
        return self::sqlShown($pstAlias, $puzzleAlias, $nowParameter, $this->privateProfileAccess->sqlIsPrivate('photo_member'));
    }

    /**
     * sqlShownToOthers() for nobody in particular - the share card (ResultCardPhoto), which is the same for whoever
     * asks: a private member hides the photos whatever allow list there is. Bind :now ('Y-m-d H:i:s').
     */
    public static function sqlShownToEveryone(string $pstAlias, string $puzzleAlias, string $nowParameter = ':now'): string
    {
        return self::sqlShown($pstAlias, $puzzleAlias, $nowParameter, 'photo_member.is_private');
    }

    /**
     * sqlShownToOthers() inside a gallery of `$ownerExpr` (a uuid expression or parameter, docs/features/galleries.md
     * §3.1): the same, except that the gallery owner's OWN privacy is not asked - the gallery's gate
     * (GalleryAccess) already decided whether this viewer may see the owner. Every other member of a pair/team still
     * goes through PrivateProfileAccess, and the switch, "not imported" and "puzzle not hidden" all stay. Never loosens
     * anything for a result whose members do not include the owner: the owner is simply not one of them.
     */
    public function sqlShownInOwnersGallery(string $pstAlias, string $puzzleAlias, string $ownerExpr, string $nowParameter = ':now'): string
    {
        return self::sqlShown($pstAlias, $puzzleAlias, $nowParameter, $this->privateProfileAccess->sqlIsPrivate('photo_member'), $ownerExpr);
    }

    /**
     * sqlShownInOwnersGallery() for nobody in particular (the sqlShownToEveryone() precedent): every other member's
     * raw setting, nothing that depends on the viewer - the gallery's share card and the owner's own view of their link
     * (exactly what a guest with the link sees), so a cached card never carries an owner-only or allow-list-only photo.
     */
    public static function sqlShownInOwnersGalleryToEveryone(string $pstAlias, string $puzzleAlias, string $ownerExpr, string $nowParameter = ':now'): string
    {
        return self::sqlShown($pstAlias, $puzzleAlias, $nowParameter, 'photo_member.is_private', $ownerExpr);
    }

    /**
     * `$galleryOwnerExpr` null = everybody of the result is asked (the grids, the result card)
     */
    private static function sqlShown(string $pstAlias, string $puzzleAlias, string $nowParameter, string $memberPrivate, null|string $galleryOwnerExpr = null): string
    {
        $notTheGalleryOwner = $galleryOwnerExpr === null ? '' : " AND photo_member.id <> CAST({$galleryOwnerExpr} AS UUID)";

        $heldByItsRound = UnboxedRoundPhotosHold::sqlHeld($pstAlias, $nowParameter);

        // A CASE, so the cheap checks decide first (every result of a profile is asked): nearly every result has no row
        return "(CASE"
            . " WHEN NOT EXISTS (SELECT 1 FROM result_media photo_media WHERE photo_media.puzzle_solving_time_id = {$pstAlias}.id AND photo_media.photos_public) THEN false"
            . " WHEN {$pstAlias}.created_via IS NOT DISTINCT FROM 'event_import' THEN false"
            . " WHEN {$puzzleAlias}.hide_until IS NOT NULL AND {$puzzleAlias}.hide_until > {$nowParameter}::timestamp THEN false"
            . " WHEN {$puzzleAlias}.hide_image_until IS NOT NULL AND {$puzzleAlias}.hide_image_until > {$nowParameter}::timestamp THEN false"
            . " WHEN {$heldByItsRound} THEN false"
            . ' ELSE NOT EXISTS (SELECT 1 FROM player photo_member'
            . " WHERE (photo_member.id = {$pstAlias}.player_id OR photo_member.id IN ("
            . "SELECT (photo_slot.puzzler ->> 'player_id')::uuid FROM json_array_elements({$pstAlias}.team -> 'puzzlers') AS photo_slot(puzzler)"
            . " WHERE photo_slot.puzzler ->> 'player_id' IS NOT NULL))"
            . " AND {$memberPrivate}{$notTheGalleryOwner})"
            . ' END)';
    }

    /**
     * Boolean SQL: the viewer (`$viewerParameter`, a uuid or NULL) may edit the result - its tracker or a registered
     * member of its pair/team (PuzzleSolvingTime::canBeModifiedBy()). They see every photo, switched on or not.
     */
    public static function sqlEditableBy(string $pstAlias, string $viewerParameter = ':viewerId'): string
    {
        return "({$pstAlias}.player_id = CAST({$viewerParameter} AS UUID) OR EXISTS ("
            . "SELECT 1 FROM json_array_elements({$pstAlias}.team -> 'puzzlers') AS photo_editor(puzzler)"
            . " WHERE (photo_editor.puzzler ->> 'player_id') = CAST({$viewerParameter} AS VARCHAR)))";
    }
}
