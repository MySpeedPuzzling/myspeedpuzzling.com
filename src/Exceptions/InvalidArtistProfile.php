<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * An artist page's edit (EditArtistProfileHandler) or a maintainer's removal cannot be done - checked before anything
 * is stored. The message is a translation key (`artists.edit.refused.*`); the form checks the same first, so this is
 * what a crafted request meets.
 */
final class InvalidArtistProfile extends UnprocessableEntityHttpException
{
    public const string NOT_ALLOWED = 'artists.edit.refused.not_allowed';
    public const string BIO_TOO_LONG = 'artists.edit.refused.bio_too_long';
    public const string UNKNOWN_COUNTRY = 'artists.edit.refused.unknown_country';
    public const string TOO_MANY_LINKS = 'artists.edit.refused.too_many_links';
    public const string INVALID_LINK = 'artists.edit.refused.invalid_link';

    public function __construct(
        public readonly string $reason,
    ) {
        parent::__construct($reason);
    }
}
