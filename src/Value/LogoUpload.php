<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Symfony\Component\Validator\Constraints\Image;

/**
 * What a logo of an event, a series or an organization may be - the one rule of every logo upload form
 * (CompetitionFormType: the event wizard's "More details", the event and series edit forms; OrganizationFormType), said
 * under the field (HELP, `logo_upload.help`) in the same words as its refusals (validators `logo_upload.*`). The logo
 * goes up as it is: no browser shrinking on these forms, so the size is the file's own.
 */
final class LogoUpload
{
    public const string MAX_SIZE = '5M';

    /** Under the field - keep in step with MAX_SIZE and MIME_TYPES */
    public const string HELP = 'logo_upload.help';

    public const array MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
    ];

    public static function constraint(): Image
    {
        return new Image(
            maxSize: self::MAX_SIZE,
            mimeTypes: self::MIME_TYPES,
            maxSizeMessage: 'logo_upload.too_big',
            mimeTypesMessage: 'logo_upload.wrong_type',
            // A file that says it is a picture but cannot be read as one
            sizeNotDetectedMessage: 'logo_upload.wrong_type',
        );
    }

    /**
     * The file field's options (label aside): the help line, the rule, and the types the file picker offers (a phone
     * converts a HEIC photo to JPEG for it)
     *
     * @return array{help: string, constraints: list<Image>, attr: array{accept: string}}
     */
    public static function fieldOptions(): array
    {
        return [
            'help' => self::HELP,
            'constraints' => [self::constraint()],
            'attr' => ['accept' => implode(',', self::MIME_TYPES)],
        ];
    }
}
