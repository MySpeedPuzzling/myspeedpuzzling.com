<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\OneToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\StageSwitches;

/**
 * An event's switches of the Stage (A) and the Broadcast (B) (docs/features/online-competitions/venue-parts.md §3
 * "As built: A0"), one row per event - no row = everything off (OnlineStageSettingsRepository::switchesOf()):
 * - `spectatorsAllowed`: "Allow spectators" - the public "Watch the stage" page (and "Watch the broadcast" while the
 *   Broadcast has a YouTube link);
 * - `broadcastEnabled` + `broadcastEnabledAt`: "Broadcast" and since when it is on - the Live wall of the program page
 *   shows only cameras whose round consent was given later (the broadcast line was on the consent card then);
 * - `stageScreenShare`: "Screen share on the stage" - off = no Share on the Stage (StageActPolicy); on for an event new to
 *   online timing (OnlineRoundSetUp::presetEvent());
 * - `programTokenHash` / `programTokenCreatedAt`: the program page's link for OBS - only the hash of its 32 random bytes,
 *   made by RegenerateProgramToken while the Broadcast is on, gone when it is turned off;
 * - `youtubeUrl`: the organiser's YouTube watch link (never a stream key) - it makes "Watch the broadcast" exist;
 * - `youtubeEmbeddable`: what YouTube's oEmbed said of that link when it was saved (YoutubeEmbedCheck::embeddable()):
 *   false = its owner turned off "Allow embedding" - the watch page links out to YouTube instead of a player that cannot
 *   play; null = no verdict (private, YouTube not reached, a link saved before the check existed).
 * Changed only through ChangeOnlineStageSettings / RegenerateProgramToken; "Duplicate" copies the three switches only.
 */
#[Entity]
class OnlineStageSettings
{
    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $spectatorsAllowed = false;

    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $broadcastEnabled = false;

    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $stageScreenShare = false;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $broadcastEnabledAt = null;

    #[Column(length: 64, nullable: true)]
    public null|string $programTokenHash = null;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $programTokenCreatedAt = null;

    #[Column(length: 255, nullable: true)]
    public null|string $youtubeUrl = null;

    #[Column(type: Types::BOOLEAN, nullable: true)]
    public null|bool $youtubeEmbeddable = null;

    #[Column(type: Types::DATETIME_IMMUTABLE)]
    public DateTimeImmutable $changedAt;

    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $changedBy = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[OneToOne]
        #[JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
        public Competition $competition,
        DateTimeImmutable $now,
    ) {
        $this->changedAt = $now;
    }

    public function switches(): StageSwitches
    {
        return new StageSwitches($this->spectatorsAllowed, $this->broadcastEnabled, $this->stageScreenShare);
    }

    /**
     * The three switches as asked - the Broadcast's moment when it goes on; off takes its program link away
     */
    public function change(StageSwitches $switches, null|Player $by, DateTimeImmutable $now): void
    {
        if ($switches->broadcastEnabled && $this->broadcastEnabled === false) {
            $this->broadcastEnabledAt = $now;
        }

        if ($switches->broadcastEnabled === false) {
            $this->forgetProgramToken();
        }

        $this->spectatorsAllowed = $switches->spectatorsAllowed;
        $this->broadcastEnabled = $switches->broadcastEnabled;
        $this->stageScreenShare = $switches->stageScreenShare;
        $this->changed($by, $now);
    }

    public function newProgramToken(string $hash, null|Player $by, DateTimeImmutable $now): void
    {
        $this->programTokenHash = $hash;
        $this->programTokenCreatedAt = $now;
        $this->changed($by, $now);
    }

    /**
     * The organiser's YouTube stream - a plain watch link (YoutubeVideoId::watchUrl()) or null; it makes "Watch the
     * broadcast" exist while the Broadcast is on. Kept when the Broadcast goes off: turned on again, the page is back.
     * `$embeddable` = YouTube's verdict of this save (null = none): the same link saved again without a verdict keeps the
     * one it had (YouTube unreachable says nothing new), another link or none starts without one
     */
    public function youtubeStream(null|string $watchUrl, null|bool $embeddable, null|Player $by, DateTimeImmutable $now): void
    {
        if ($embeddable === null && $watchUrl !== null && $watchUrl === $this->youtubeUrl) {
            $embeddable = $this->youtubeEmbeddable;
        }

        $this->youtubeUrl = $watchUrl;
        $this->youtubeEmbeddable = $watchUrl === null ? null : $embeddable;
        $this->changed($by, $now);
    }

    private function forgetProgramToken(): void
    {
        $this->programTokenHash = null;
        $this->programTokenCreatedAt = null;
    }

    private function changed(null|Player $by, DateTimeImmutable $now): void
    {
        $this->changedBy = $by;
        $this->changedAt = $now;
    }
}
