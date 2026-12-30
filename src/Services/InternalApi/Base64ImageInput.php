<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\InternalApi;

use SpeedPuzzling\Web\Controller\InternalApi\InternalApiInput;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints\Image;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * An image inside a JSON body, there being no file upload in the internal API: base64, a `data:image/...;base64,`
 * prefix is allowed. Checked by the web forms' rule for logos (JPEG / PNG / GIF / WebP, at most 5 MB).
 */
final readonly class Base64ImageInput
{
    private const int MAX_BYTES = 5 * 1024 * 1024;

    public function __construct(
        private ValidatorInterface $validator,
    ) {
    }

    /**
     * @return null|UploadedFile a temporary file - the caller removes it once the message is handled; null when the
     *     field is not sent or invalid (the error is on the input)
     */
    public function read(InternalApiInput $input, string $field, bool $required = false): null|UploadedFile
    {
        $base64 = $input->string($field, required: $required);
        if ($base64 === null) {
            return null;
        }

        $base64 = preg_replace('/^data:image\/[a-z0-9.+-]+;base64,/i', '', $base64) ?? $base64;
        $bytes = base64_decode($base64, true);

        if ($bytes === false || $bytes === '') {
            $input->addError($field, 'must be a base64-encoded image.');

            return null;
        }

        if (strlen($bytes) > self::MAX_BYTES) {
            $input->addError($field, 'the image can be at most 5 MB.');

            return null;
        }

        $path = tempnam(sys_get_temp_dir(), 'api-image-');
        if ($path === false || file_put_contents($path, $bytes) === false) {
            throw new \RuntimeException('Could not write the image into a temporary file.');
        }

        $file = new UploadedFile($path, 'logo', null, null, true);
        $violations = $this->validator->validate($file, new Image(
            maxSize: '5M',
            mimeTypes: ['image/jpeg', 'image/png', 'image/gif', 'image/webp'],
        ));

        if (count($violations) > 0) {
            unlink($path);
            $input->addError($field, (string) $violations->get(0)->getMessage());

            return null;
        }

        return $file;
    }
}
