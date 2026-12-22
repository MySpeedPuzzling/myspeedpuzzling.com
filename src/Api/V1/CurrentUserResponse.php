<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use SpeedPuzzling\Web\Services\Api\ApiImageUrl;

#[ApiResource(
    shortName: 'CurrentUser',
    operations: [
        new Get(
            uriTemplate: '/v1/me',
            openapi: new OpenApiOperation(
                tags: ['My Profile'],
                summary: 'Profile of the token owner',
                description: 'has_active_membership and the three opt-out flags (time_predictions_opted_out, ranking_opted_out, streak_opted_out) '
                    . 'tell an app why a members-only block elsewhere in the API is null: not a member, or the player opted out on the website. '
                    . 'membership_ends_at is the ISO-8601 end of the current membership (for a Stripe subscription: the end of the paid billing period, '
                    . 'which renews), null when the owner has no active membership. '
                    . 'The profile insights are what the owner\'s profile page shows: "rating" is the MSP Rating per piece count '
                    . '(points = the rating the website displays, rank and total_players among the ranked players; null when the owner '
                    . 'opted out of rankings, an empty list when not ranked yet), "skill" the skill tier per piece count '
                    . '(enthusiast, apprentice, proficient, advanced, expert, master, legend; members only and null when opted out '
                    . 'of rankings, an empty list when there is no tier yet), "badges" the badge tokens the owner earned. '
                    . 'favorites_count and followers_count are the sizes of /me/favorites (players the owner follows) and '
                    . '/me/followers (players who have the owner in their favorites). '
                    . 'timezone is the owner\'s IANA time zone set in their profile (e.g. America/Chicago), null while not known. '
                    . 'It is for display only: finished_at of a result is a calendar day and is never converted with it.',
            ),
            security: "is_granted('ROLE_PAT') or is_granted('ROLE_OAUTH2_PROFILE:READ')",
            provider: CurrentUserResponseProvider::class,
        ),
    ],
)]
final class CurrentUserResponse
{
    /**
     * @param null|list<PlayerRatingResponse> $rating null when the owner opted out of rankings
     * @param null|list<PlayerSkillResponse> $skill null unless the owner is a member who has not opted out of rankings
     * @param list<string> $badges
     */
    public function __construct(
        public string $id,
        public null|string $name,
        public null|string $email,
        public string $code,
        #[ApiProperty(description: ApiImageUrl::PATH_DESCRIPTION, deprecationReason: ApiImageUrl::PATH_DEPRECATION)]
        public null|string $avatar,
        #[ApiProperty(description: ApiImageUrl::URL_DESCRIPTION)]
        public null|string $avatarUrl,
        public null|string $country,
        public null|string $city,
        public null|string $bio,
        public null|string $facebook,
        public null|string $instagram,
        public bool $isPrivate,
        public bool $hasActiveMembership,
        public null|string $membershipEndsAt,
        public bool $timePredictionsOptedOut,
        public bool $rankingOptedOut,
        public bool $streakOptedOut,
        public null|array $rating,
        public null|array $skill,
        public array $badges,
        public int $favoritesCount,
        public int $followersCount,
        // Additive (2026-11): the owner's IANA time zone, null while not known (docs/features/player-timezone.md)
        public null|string $timezone = null,
    ) {
    }
}
