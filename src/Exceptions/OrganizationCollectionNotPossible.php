<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Attaching, detaching or handing over an organization's collection is not possible as asked
 * (docs/features/collections/organization-collections.md) - the page never offers it; the reason is a translation key
 * of the page (`organization_collection.refused.*`).
 */
final class OrganizationCollectionNotPossible extends UnprocessableEntityHttpException
{
    public function __construct(
        public readonly string $reason,
    ) {
        parent::__construct(sprintf('Not possible: %s.', $reason));
    }

    public static function notMyPuzzles(): self
    {
        return new self('not_my_puzzles');
    }

    public static function notOnTeam(): self
    {
        return new self('not_on_team');
    }

    public static function alreadyAttached(): self
    {
        return new self('already_attached');
    }

    public static function notAttached(): self
    {
        return new self('not_attached');
    }

    public static function notOnShelf(): self
    {
        return new self('not_on_shelf');
    }

    /**
     * "Borrow it myself" of a puzzle somebody has at home right now - only "Lend to player" hands a loan on (O20)
     */
    public static function lentOutAlready(): self
    {
        return new self('lent_out_already');
    }

    /**
     * A librarian lends what the organization has lent out of another collection (O23) - said without who has it
     */
    public static function lentOut(): self
    {
        return new self('lent_out');
    }

    public static function loansCanNotGoBack(): self
    {
        return new self('loans_can_not_go_back');
    }

    /**
     * The team looks after every collection of the organization anyway
     */
    public static function onTeamAlready(): self
    {
        return new self('on_team_already');
    }

    public static function tooManyLibrarians(): self
    {
        return new self('too_many_librarians');
    }

    /**
     * The organization's shelf is not deleted by whoever keeps it - it is taken out of the organization first
     */
    public static function stillAttached(): self
    {
        return new self('still_attached');
    }
}
