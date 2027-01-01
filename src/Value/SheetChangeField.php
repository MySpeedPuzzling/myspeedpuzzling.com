<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A participant's own value a sheet `field` change sets.
 */
enum SheetChangeField: string
{
    case Name = 'name';
    case Country = 'country';
    case ExternalId = 'externalId';
    case Note = 'note';
    // The organiser's private address of the person (participant-linking.md §7.1) - for the claim invitation
    case Email = 'email';
    // Given at the registration (registration.md "Phone number"), the organiser may correct or delete it
    case Phone = 'phone';
    // Hidden from the public (hidden-names.md): NAME_IS_HIDDEN or null
    case NameHidden = 'nameHidden';

    public const string NAME_IS_HIDDEN = 'yes';

    /**
     * Never set again once the name was deleted for good (hidden-names.md "Deleting a name")
     */
    public function saysWhoItIs(): bool
    {
        return match ($this) {
            self::Name, self::Country, self::Email, self::Phone, self::NameHidden => true,
            self::ExternalId, self::Note => false,
        };
    }
}
