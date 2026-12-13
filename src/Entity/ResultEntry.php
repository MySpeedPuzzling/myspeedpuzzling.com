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
use Doctrine\ORM\Mapping\Table;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\ClientDevice;

/**
 * One row per result saved through the add-result form: from which app or kind of web device
 * (docs/features/activity-analytics.md "Apps and web devices") - whether the apps add results or only move them from
 * the mobile web. Its own table beside the result on purpose: the add form's messages and handlers know nothing of it
 * and a failed write here cannot touch a result (ResultEntrySubscriber writes it after the response is sent).
 *
 * `resultId` is the result's id - or the hidden result's, which becomes the result's - and no foreign key: a result
 * deleted later was still added. Results of the API and of imports have no row.
 */
#[Entity]
#[Table(name: 'result_entry')]
#[Index(columns: ['added_at'])]
class ResultEntry
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $resultId,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $player,
        #[Immutable]
        #[Column(length: 16, enumType: ClientDevice::class)]
        public ClientDevice $device,
        #[Immutable]
        #[Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public DateTimeImmutable $addedAt,
    ) {
    }
}
