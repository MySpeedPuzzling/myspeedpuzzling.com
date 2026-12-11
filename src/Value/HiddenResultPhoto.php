<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One photo of a hidden result, kept until the release in its owner's private storage
 * (`private/hidden-results/<playerId>/<id>/<n>`, never served by the images host) with what the browser read from it.
 */
readonly final class HiddenResultPhoto
{
    public function __construct(
        public string $path,
        public string $name,
        public string $mime,
        public null|UploadedImageMetadata $browserMetadata = null,
    ) {
    }

    /**
     * @return array{path: string, name: string, mime: string, browser_metadata: null|array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'path' => $this->path,
            'name' => $this->name,
            'mime' => $this->mime,
            'browser_metadata' => $this->browserMetadata?->toArray(),
        ];
    }

    public static function fromArray(mixed $data): null|self
    {
        if (!is_array($data) || !is_string($data['path'] ?? null) || $data['path'] === '') {
            return null;
        }

        $metadata = $data['browser_metadata'] ?? null;

        return new self(
            path: $data['path'],
            name: is_string($data['name'] ?? null) ? $data['name'] : 'photo.jpg',
            mime: is_string($data['mime'] ?? null) ? $data['mime'] : 'image/jpeg',
            browserMetadata: is_array($metadata) ? UploadedImageMetadata::fromArray($metadata) : null,
        );
    }
}
