<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A claim of an artist page, a request of a new one or its decision cannot be done (docs/features/artists/README.md
 * "P6") - checked before anything is written. The message is a translation key (`artists.claim.refused.*`) the
 * forms show; it arrives unwrapped from the bus (UnwrapHttpExceptionMiddleware).
 */
final class ArtistClaimRefused extends UnprocessableEntityHttpException
{
    public const string ALREADY_MAINTAINER = 'artists.claim.refused.already_maintainer';
    public const string ALREADY_PENDING = 'artists.claim.refused.already_pending';
    public const string TOO_MANY_PENDING = 'artists.claim.refused.too_many_pending';
    public const string NOTE_REQUIRED = 'artists.claim.refused.note_required';
    public const string NOTE_TOO_LONG = 'artists.claim.refused.note_too_long';
    public const string PROOF_URL_INVALID = 'artists.claim.refused.proof_url_invalid';
    public const string NAME_REQUIRED = 'artists.claim.refused.name_required';
    public const string NAME_TOO_LONG = 'artists.claim.refused.name_too_long';
    public const string NOT_PENDING = 'artists.claim.refused.not_pending';
    public const string NOT_ADMIN = 'artists.claim.refused.not_admin';

    public function __construct(
        public readonly string $reason,
    ) {
        parent::__construct($reason);
    }
}
