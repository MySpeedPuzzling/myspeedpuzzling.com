<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What goes with a collection item that is not bare (BareCollectionItem) when it leaves its list - the words of the question
 * (templates/puzzle/_removal_question.html.twig). Of the player's own fields only that there is something in them.
 */
readonly final class ItemContents
{
    public function __construct(
        public bool $comment = false,
        public int $copies = 1,
        public int $photos = 0,
        public bool $ownFields = false,
        public bool $addedBySomeoneElse = false,
    ) {
    }

    /**
     * SELECT fragment, null for a bare item: `$alias` = the collection_item row.
     */
    public static function sql(string $alias): string
    {
        $bare = BareCollectionItem::condition($alias);

        return "CASE WHEN {$bare} THEN NULL ELSE json_build_object("
            . "'comment', COALESCE({$alias}.comment, '') <> '', 'copies', {$alias}.copies,"
            . " 'photos', (SELECT COUNT(*) FROM copy_photo photo_of_copy WHERE photo_of_copy.collection_item_id = {$alias}.id),"
            . " 'own_fields', {$alias}.custom_values IS NOT NULL, 'added_by_someone_else', {$alias}.added_by_someone_else)::text END";
    }

    public static function fromJson(string $json): self
    {
        /** @var array{comment: bool, copies: int, photos: int, own_fields: bool, added_by_someone_else: bool} $row */
        $row = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return new self($row['comment'], $row['copies'], $row['photos'], $row['own_fields'], $row['added_by_someone_else']);
    }

    /**
     * Is there something of the player's own to name?
     */
    public function isEmpty(): bool
    {
        return $this->comment === false && $this->copies === 1 && $this->photos === 0 && $this->ownFields === false;
    }
}
