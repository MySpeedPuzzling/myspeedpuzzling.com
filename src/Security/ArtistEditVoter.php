<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Security;

use SpeedPuzzling\Web\Query\GetArtistMaintainers;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Who edits an artist page's own details - photo, bio, country, links (docs/features/artists/README.md "P6"): its
 * maintainers (approved claims), admins and community moderators. The subject is the artist's id.
 * EditArtistProfileHandler checks the same again.
 *
 * @extends Voter<string, string>
 */
final class ArtistEditVoter extends Voter
{
    public const string ARTIST_EDIT = 'ARTIST_EDIT';

    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly GetArtistMaintainers $getArtistMaintainers,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::ARTIST_EDIT && is_string($subject);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, null|Vote $vote = null): bool
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return false;
        }

        if ($profile->isAdmin === true || $profile->isModerator === true) {
            return true;
        }

        return $this->getArtistMaintainers->isMaintainer($subject, $profile->playerId);
    }
}
