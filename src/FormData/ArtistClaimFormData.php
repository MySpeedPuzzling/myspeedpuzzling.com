<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\ArtistClaim;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * "This is me" and "Request your artist page" (ArtistClaimFormType, docs/features/artists/README.md "P6"). The handlers
 * check the same again (ArtistClaimInput) - their refusals land on the fields too.
 */
final class ArtistClaimFormData
{
    public function __construct(
        // The claim's id from the first GET - a resent form is answered as saved (kept on a 422); a crafted one is a 422
        #[Assert\NotBlank(groups: ['Default', 'request'])]
        #[Assert\Uuid(groups: ['Default', 'request'])]
        public string $claimId = '',
        // The request only: the artist's name
        #[Assert\NotBlank(message: 'form_message.artist_name', groups: ['request'])]
        #[Assert\Length(max: Artist::MAX_NAME_LENGTH, groups: ['request'])]
        public null|string $name = null,
        #[Assert\NotBlank(message: 'form_message.artist_note', groups: ['Default', 'request'])]
        #[Assert\Length(max: ArtistClaim::MAX_NOTE_LENGTH, groups: ['Default', 'request'])]
        public null|string $note = null,
        #[Assert\Length(max: ArtistClaim::MAX_PROOF_URL_LENGTH, groups: ['Default', 'request'])]
        public null|string $proofUrl = null,
    ) {
        if (Uuid::isValid($this->claimId) === false) {
            $this->claimId = Uuid::uuid7()->toString();
        }
    }
}
