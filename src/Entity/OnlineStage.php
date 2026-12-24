<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\StageKind;
use SpeedPuzzling\Web\Value\StageScene;
use SpeedPuzzling\Web\Value\StageSource;

/**
 * The stage of an event day (docs/features/online-competitions/venue-parts.md §3): not a video we mix, a small state
 * every page lays out itself ("scene: presentation, slide 4, on air: Eva").
 *
 * **Keyed on the event and its day, never on an online round** (§3 "Keep the door open", rule 2): the stage stays on
 * between two rounds of a day, like the hall. `label` is null for the day's one stage; a later release may give an event
 * several stages a day (two halls) by their label. There is no unique index (Postgres counts NULL labels as distinct):
 * a stage is found or made under StageLock only (OnlineStageRepository::ofDay()).
 *
 * - `scene` (StageScene), `live` ("Go live" / "Off air" - off air mutes the hosts for everybody at once, slides and
 *   results go on), `slide` (the slide on air in Presentation);
 * - `onAir`, `spotlight`, `screen`: **typed source references** (StageSource, jsonb) - the hosts on camera (the first
 *   speaks), the people asked to the stage, whose screen is shared. Only `participant` and `host` are written today;
 * - `version`: the state's number - a click made on an older one is refused (StageRefusal::Outdated);
 * - `changedAt` / `changedBy`: the last change;
 * - `kind` (StageKind, 2026-12-24): `stage` = the Stage (A), where `scene` is not chosen any more and `live` is derived
 *   (StageOnAir::forStage(); the column stays for the rows from before), or `broadcast` = the Broadcast (B) of the same
 *   day, its own scene, slide pointer and on-air list over the same slide deck. Every row from before is a `stage`;
 * - `overlays`: the Broadcast's overlays (name pill, clock, results strip, logo, "Starting soon") - drawn by the program
 *   page as HTML, never into a video; `{}` = none, never read for a `stage` row.
 */
#[Entity]
#[Index(columns: ['competition_id', 'day', 'kind'])]
class OnlineStage
{
    #[Column(length: 16, enumType: StageScene::class, options: ['default' => 'host'])]
    public StageScene $scene = StageScene::Host;

    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $live = false;

    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|OnlineSlide $slide = null;

    /** @var list<array{kind: string, id: string}> */
    #[Column(type: Types::JSON, options: ['jsonb' => true, 'default' => '[]'])]
    private array $onAir = [];

    /** @var list<array{kind: string, id: string}> */
    #[Column(type: Types::JSON, options: ['jsonb' => true, 'default' => '[]'])]
    private array $spotlight = [];

    /** @var null|array{kind: string, id: string} */
    #[Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    private null|array $screen = null;

    #[Column(type: Types::INTEGER, options: ['default' => 0])]
    public int $version = 0;

    /** @var array<string, mixed> */
    #[Column(type: Types::JSON, options: ['jsonb' => true, 'default' => '{}'])]
    public array $overlays = [];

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
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Competition $competition,
        #[Immutable]
        #[Column(type: Types::DATE_IMMUTABLE)]
        public DateTimeImmutable $day,
        #[Immutable]
        #[Column(length: 60, nullable: true)]
        public null|string $label,
        DateTimeImmutable $now,
        #[Immutable]
        #[Column(length: 16, enumType: StageKind::class, options: ['default' => 'stage'])]
        public StageKind $kind = StageKind::Stage,
    ) {
        $this->changedAt = $now;
    }

    /**
     * @return list<StageSource>
     */
    public function onAir(): array
    {
        return StageSource::listFrom($this->onAir);
    }

    /**
     * @return list<StageSource>
     */
    public function spotlight(): array
    {
        return StageSource::listFrom($this->spotlight);
    }

    public function screen(): null|StageSource
    {
        return StageSource::fromArray($this->screen);
    }

    /**
     * @param list<StageSource> $sources
     */
    public function putOnAir(array $sources): void
    {
        $this->onAir = self::unique($sources);
    }

    /**
     * @param list<StageSource> $sources
     */
    public function putInSpotlight(array $sources): void
    {
        $this->spotlight = self::unique($sources);
    }

    public function shareScreen(null|StageSource $source): void
    {
        $this->screen = $source?->toArray();
    }

    /**
     * Every change is a new number, by whom and when
     */
    public function changed(null|Player $by, DateTimeImmutable $now): void
    {
        $this->version++;
        $this->changedBy = $by;
        $this->changedAt = $now;
    }

    /**
     * @param list<StageSource> $sources
     * @return list<array{kind: string, id: string}>
     */
    private static function unique(array $sources): array
    {
        $kept = [];

        foreach ($sources as $source) {
            foreach ($kept as $already) {
                if ($already->equals($source)) {
                    continue 2;
                }
            }

            $kept[] = $source;
        }

        return array_map(static fn (StageSource $source): array => $source->toArray(), $kept);
    }
}
