<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;

#[ApiResource(
    shortName: 'MyHiddenResults',
    operations: [
        new Get(
            uriTemplate: '/v1/me/hidden-results',
            openapi: new OpenApiOperation(
                tags: ['My Results & Solving Times'],
                summary: 'Results of the token owner waiting to be shown',
                description: 'The website\'s "Hidden for now" (docs/features/hidden-results.md): results saved with hidden_until / hidden_until_round_id '
                    . 'that nobody else sees yet - needs_attention first, then the soonest. Not results yet: they are in none of the result lists, '
                    . 'the lookup or the tombstones; at hidden_until each one is saved with its id and appears in /me/results. '
                    . 'is_owner: the token owner tracked it and manages it (PATCH / DELETE /api/v1/me/hidden-results/{id}). '
                    . 'is_owner false: a registered co-puzzler tracked a duo/team result with the token owner in it - shown read-only, as on the website: '
                    . 'tracker_name (null for a private player), a blocked tracker\'s rows are left out, an event the tracker has not published is not named. '
                    . 'A puzzle a competition keeps secret from the token owner now: secret_puzzle true and no puzzle id, name, brand or pieces. '
                    . 'A secret puzzle the token owner sees (they organise it): waits_for_reveal true when it is shown no earlier than the puzzle\'s reveal, '
                    . 'which comes after hidden_until - reveals_at (UTC), or null while the organisers reveal it by hand. '
                    . 'status needs_attention: it could not be shown (failure first_try_taken - a first attempt was saved meanwhile, or refused) - '
                    . 'PATCH a new moment, release_now, or DELETE. At most 20 results wait per player. Works while new hidden results are switched off.',
            ),
            security: "is_granted('ROLE_PAT') or is_granted('ROLE_OAUTH2_RESULTS:READ') or is_granted('ROLE_OAUTH2_SOLVING-TIMES:WRITE')",
            provider: MyHiddenResultsResponseProvider::class,
        ),
    ],
)]
final class MyHiddenResultsResponse
{
    /**
     * @param list<HiddenResultResponse> $hiddenResults
     */
    public function __construct(
        public int $count,
        public array $hiddenResults,
    ) {
    }
}
