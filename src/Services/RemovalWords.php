<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Results\SelectedItemContents;
use SpeedPuzzling\Web\Results\UserPuzzleStatuses;
use SpeedPuzzling\Web\Value\ItemContents;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What the site says when a puzzle leaves one of the player's lists (docs/features/undo.md): nothing is lost = a message
 * that names it, with Undo; something of the player's goes too = a question that names exactly what.
 */
readonly final class RemovalWords
{
    /** Of a puzzle, in a message: with the longest ones it stays within five lines on the smallest phone. A Japanese letter counts as two */
    private const int NAME_UP_TO = 60;

    public function __construct(
        private TranslatorInterface $translator,
        private GetPuzzleOverview $getPuzzleOverview,
        private SecretPuzzleAccess $secretPuzzleAccess,
    ) {
    }

    /**
     * @param bool $wasThere false = there was nothing to remove, any id may have been sent: nothing is named
     */
    public function leftWishlist(string $puzzleId, bool $wasThere): string
    {
        $name = $wasThere ? $this->nameOf($puzzleId) : null;

        return $name === null
            ? $this->translator->trans('wish_list.remove.success')
            : $this->translator->trans('removal.left_wishlist', ['%puzzle%' => $name]);
    }

    /**
     * @param bool $wasThere false = there was nothing to remove, any id may have been sent: nothing is named
     */
    public function leftCollection(string $puzzleId, null|string $collectionName, bool $wasThere): string
    {
        $name = $wasThere ? $this->nameOf($puzzleId) : null;

        return $name === null
            ? $this->translator->trans('collections.flash.puzzle_removed')
            : $this->translator->trans('removal.left_collection', ['%puzzle%' => $name, '%collection%' => $this->collection($collectionName)]);
    }

    public function backOnWishlist(string $puzzleId): string
    {
        return $this->translator->trans('removal.back_on_wishlist', ['%puzzle%' => $this->nameOf($puzzleId) ?? '']);
    }

    public function backInCollection(string $puzzleId, null|string $collectionName): string
    {
        return $this->translator->trans('removal.back_in_collection', [
            '%puzzle%' => $this->nameOf($puzzleId) ?? '',
            '%collection%' => $this->collection($collectionName),
        ]);
    }

    /**
     * The question behind "Remove from X" (data-turbo-confirm): "Remove Camp Sight? Your comment and 3 photos of your copy
     * go with it. You can't take it back." The part after the last question mark becomes the text (assets/question.js).
     */
    public function question(UserPuzzleStatuses $statuses, string $puzzleId, string $collectionId, null|string $puzzleName): string
    {
        $collection = $this->collection($statuses->puzzleCollections[$puzzleId][$collectionId] ?? null);

        if ($statuses->isOfOrganization($collectionId)) {
            // Nobody's own copy, and its team looks after it
            return $this->translator->trans('collections.remove_confirm', ['%collection%' => $collection]);
        }

        $sentences = [$puzzleName === null || $puzzleName === ''
            ? $this->translator->trans('removal.title_without_name')
            : $this->translator->trans('removal.title', ['%puzzle%' => self::cut($puzzleName)])];
        $contents = $statuses->contentsOf($puzzleId, $collectionId);

        $sentences[] = $contents === null || $contents->isEmpty()
            ? $this->translator->trans('removal.leaves', ['%collection%' => $collection])
            : $this->goesWithIt($contents);

        if ($statuses->isNotOwnedList($collectionId) === false) {
            if (in_array($puzzleId, $statuses->sellSwap, true)) {
                $sentences[] = $this->translator->trans('removal.offer_stays');
            }

            if ($statuses->isLent($puzzleId)) {
                $sentences[] = $this->translator->trans('removal.loan_stays');
            }
        }

        if ($contents !== null) {
            if ($contents->addedBySomeoneElse) {
                $sentences[] = $this->translator->trans('removal.added_by_someone_else');
            }

            $sentences[] = $this->translator->trans('removal.for_good');
        }

        return $this->sentences($sentences);
    }

    /**
     * What the question about several ticked puzzles adds: "3 of 12 have your comments or photos. You can't take it back."
     * Null = they hold nothing.
     */
    public function selected(SelectedItemContents $contents, int $selected): null|string
    {
        $kinds = array_keys(array_filter([
            'comments' => $contents->comments,
            'photos' => $contents->photos,
            'copies' => $contents->copies,
            'own_fields' => $contents->ownFields,
        ]));

        if ($contents->holding === 0 || $kinds === []) {
            return null;
        }

        $words = array_map(fn (string $kind): string => $this->translator->trans('removal.selected.' . $kind), $kinds);

        return $this->sentences([
            $this->translator->trans($selected === 1 ? 'removal.selected.the_one_holds' : 'removal.selected.hold', [
                '%count%' => $contents->holding,
                '%total%' => $selected,
                '%things%' => $this->joined($words, 'removal.or'),
            ]),
            $this->translator->trans('removal.selected.goes_too'),
            $this->translator->trans('removal.for_good'),
        ]);
    }

    private function goesWithIt(ItemContents $contents): string
    {
        $things = [];

        if ($contents->comment) {
            $things[] = $this->translator->trans('removal.comment');
        }

        if ($contents->copies > 1) {
            $things[] = $this->translator->trans('removal.copies', ['%count%' => $contents->copies]);
        }

        if ($contents->photos > 0) {
            $things[] = $this->translator->trans('removal.photos', ['%count%' => $contents->photos]);
        }

        if ($contents->ownFields) {
            $things[] = $this->translator->trans('removal.own_fields');
        }

        // "goes" or "go"
        $number = count($things) > 1 || $contents->copies > 1 ? 2 : max(1, $contents->photos);

        return mb_ucfirst($this->translator->trans('removal.go_with_it', ['%things%' => $this->joined($things, 'removal.and'), '%count%' => $number]));
    }

    /**
     * @param array<string> $words
     * @param 'removal.and'|'removal.or' $lastJoin
     */
    private function joined(array $words, string $lastJoin): string
    {
        $last = array_pop($words);

        return $words === [] ? (string) $last : $this->translator->trans($lastJoin, [
            '%first%' => implode($this->translator->trans('removal.comma'), $words),
            '%last%' => $last,
        ]);
    }

    /**
     * What the return of a loan with a note asks; no name = the puzzle is not named there.
     */
    public function returnQuestion(null|string $puzzleName = null): string
    {
        return $this->sentences([
            $puzzleName === null || $puzzleName === ''
                ? $this->translator->trans('puzzle_selection.lend_borrow.return.title', ['%count%' => 1])
                : $this->translator->trans('lend_borrow.return.confirm_message', ['%puzzle%' => self::cut($puzzleName)]),
            $this->translator->trans('lend_borrow.return.note_goes'),
        ]);
    }

    /**
     * Before a result is deleted from its row's list: which one. No time = "this result".
     */
    public function deleteResultQuestion(null|string $time, string $puzzleName): string
    {
        return $time === null
            ? $this->translator->trans('edit_time.delete_named_result', ['%puzzle%' => self::cut($puzzleName)])
            : $this->translator->trans('edit_time.delete_named', ['%time%' => $time, '%puzzle%' => self::cut($puzzleName)]);
    }

    /**
     * What goes with several loans returned at once, null = none of them has a note.
     */
    public function loanNotes(int $withNote, int $returned): null|string
    {
        return match (true) {
            $withNote === 0 => null,
            $returned === 1 => $this->translator->trans('lend_borrow.return.note_goes'),
            default => $this->translator->trans('puzzle_selection.lend_borrow.return.notes', ['%count%' => $withNote]),
        };
    }

    /**
     * The question of the camera's "Return 3", null = nothing is lost.
     */
    public function returnedTogether(int $withNote, int $returned): null|string
    {
        $notes = $this->loanNotes($withNote, $returned);

        return $notes === null ? null : $this->sentences([
            $this->translator->trans('puzzle_selection.lend_borrow.return.title', ['%count%' => $returned]),
            $notes,
        ]);
    }

    /**
     * No space between two Japanese sentences.
     *
     * @param array<string> $sentences
     */
    private function sentences(array $sentences): string
    {
        return implode($this->translator->getLocale() === 'ja' ? '' : ' ', $sentences);
    }

    /**
     * Null = a competition keeps it secret from the player since, or it is gone.
     */
    private function nameOf(string $puzzleId): null|string
    {
        if ($this->secretPuzzleAccess->isHiddenFromViewer($puzzleId)) {
            return null;
        }

        try {
            $name = $this->getPuzzleOverview->byId($puzzleId)->puzzleName;
        } catch (PuzzleNotFound) {
            return null;
        }

        return self::cut($name);
    }

    /**
     * The name of a puzzle as a message or a question says it
     */
    public static function cut(string $name): string
    {
        return mb_strwidth($name) <= self::NAME_UP_TO ? $name : rtrim(mb_strimwidth($name, 0, self::NAME_UP_TO - 1)) . '…';
    }

    private function collection(null|string $name): string
    {
        return $name === null || $name === '__system_collection__' ? $this->translator->trans('collections.system_name') : $name;
    }
}
