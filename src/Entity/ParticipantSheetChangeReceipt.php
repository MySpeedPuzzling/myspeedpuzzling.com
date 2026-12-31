<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use Closure;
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
use SpeedPuzzling\Web\Value\SheetChangeField;
use SpeedPuzzling\Web\Value\SheetChangeOp;

/**
 * One change set of the participants spreadsheet the server took (ApplyParticipantSheetChanges), under the page's own
 * `changesetId`. The same id sent again (an answer lost on the way) is answered from here and never applied again - so
 * a replay arriving after the organiser corrected the value cannot bring the old one back (the three-way check alone
 * would let it: the cell holds the change's `from` again). The RoundResultChangeReceipt rule, per change set.
 * docs/features/competitions-management/participants-spreadsheet.md.
 *
 * `outcomes` is the answer's group list as it was given, `versionBefore` / `versionAfter` the sheet state versions
 * around the write. Kept 90 days (`myspeedpuzzling:prune-round-result-change-receipts`), gone with the event.
 *
 * The receipts are the sheet's change trail too: who sent the change set (`actingPlayer`, gone with their account) and
 * what it asked for (`changes` - the request's groups as SheetChangesParser read them, SheetChangeGroup::toArray()), so
 * "who changed what" can be answered for 90 days - the raw material of the change log D11 leaves for later. A group that
 * approved a link request keeps there what it wrote too (`approval`, Services\ParticipantsSheet\Undo\ApprovalUndo): its
 * undo brings back exactly that. Never sent to a page - `outcomes` is.
 */
#[Entity]
#[Index(columns: ['received_at'])]
class ParticipantSheetChangeReceipt
{
    /**
     * @param list<array<string, mixed>> $outcomes
     * @param list<array{id: string, changes: list<array<string, null|string|int|bool>>, undoes?: array{changeset: string, group: string}, approval?: null|array<string, mixed>}> $changes
     */
    public function __construct(
        // The page's changesetId
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Competition $competition,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $receivedAt,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::JSON)]
        public array $outcomes,
        #[Immutable]
        #[Column(length: 64)]
        public string $versionBefore,
        #[Immutable]
        #[Column(length: 64)]
        public string $versionAfter,
        // Who sent it - null once their account is gone
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $actingPlayer = null,
        // The request's groups as received (after parsing): ids, ops, from/to - whatever the outcome
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::JSON)]
        public array $changes = [],
    ) {
    }

    /**
     * A person's name was deleted for good (hidden-names.md "Deleting a name"): it goes from what was asked and from what
     * was answered. Everything else stays, so the page's resend is still answered from here
     *
     * @param Closure(string): string $withoutName the text with the name replaced
     * @param list<string> $participantIds whose changes lose every value that says who they are (lower case)
     */
    public function deleteName(Closure $withoutName, array $participantIds): void
    {
        $changes = $this->changes;
        $aboutThem = [];

        foreach ($changes as $groupIndex => $group) {
            foreach ($group['changes'] as $index => $change) {
                $participantId = $change[$change['op'] === SheetChangeOp::NewParticipant->value ? 'id' : 'participant'] ?? null;

                if (is_string($participantId) === false || in_array(strtolower($participantId), $participantIds, true) === false) {
                    continue;
                }

                $aboutThem[$group['id'] . '|' . $index] = true;

                // Every field: an External ID can be the name as well
                if (SheetChangeField::tryFrom((string) ($change['field'] ?? '')) !== null) {
                    $change['from'] = $change['to'] = null;
                }

                if ($change['op'] === SheetChangeOp::NewParticipant->value) {
                    $change['name'] = $change['country'] = $change['externalId'] = null;
                }

                $group['changes'][$index] = $change;

                // What an approved link request wrote: with the link gone there is nothing to take back
                if (array_key_exists('approval', $group)) {
                    $group['approval'] = null;
                }
            }

            $changes[$groupIndex] = $group;
        }

        $outcomes = $this->outcomes;

        foreach ($outcomes as $groupIndex => $group) {
            $answered = is_array($group['changes'] ?? null) ? $group['changes'] : [];

            foreach ($answered as $position => $outcome) {
                $of = is_array($outcome) && is_string($group['id'] ?? null) && is_int($outcome['index'] ?? null) ? $group['id'] . '|' . $outcome['index'] : '';

                if (is_array($outcome) && isset($aboutThem[$of])) {
                    $answered[$position] = [...$outcome, 'current' => null];
                }
            }

            $outcomes[$groupIndex] = [...$group, 'changes' => $answered];
        }

        /** @var list<array{id: string, changes: list<array<string, null|string|int|bool>>, undoes?: array{changeset: string, group: string}, approval?: null|array<string, mixed>}> $changes */
        $changes = self::everyText($changes, $withoutName);
        /** @var list<array<string, mixed>> $outcomes */
        $outcomes = self::everyText($outcomes, $withoutName);
        $this->changes = $changes;
        $this->outcomes = $outcomes;
    }

    /**
     * @param array<mixed> $data
     * @param Closure(string): string $write
     *
     * @return array<mixed>
     */
    private static function everyText(array $data, Closure $write): array
    {
        return array_map(static fn (mixed $value): mixed => match (true) {
            is_array($value) => self::everyText($value, $write),
            is_string($value) => $write($value),
            default => $value,
        }, $data);
    }
}
