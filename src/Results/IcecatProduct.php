<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What Open Icecat knows about a barcode (IcecatLookup) - shown to the player who scanned it as "Looks like…", never
 * stored (docs/features/barcode-scanner/missed-scan-suggestions.md, "Open Icecat").
 */
readonly final class IcecatProduct
{
    public function __construct(
        public string $brand,
        /** The product's name without the brand, the code and the piece count - null when Icecat has only a number */
        public null|string $name,
        public null|int $piecesCount,
        /** The brand's article number as Icecat lists it ("10556", "C-104116-2") */
        public null|string $brandCode,
    ) {
    }

    /**
     * @return array{brand: string, name: null|string, piecesCount: null|int, brandCode: null|string}
     */
    public function toArray(): array
    {
        return [
            'brand' => $this->brand,
            'name' => $this->name,
            'piecesCount' => $this->piecesCount,
            'brandCode' => $this->brandCode,
        ];
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): null|self
    {
        if (is_string($data['brand'] ?? null) === false || $data['brand'] === '') {
            return null;
        }

        return new self(
            brand: $data['brand'],
            name: is_string($data['name'] ?? null) ? $data['name'] : null,
            piecesCount: is_int($data['piecesCount'] ?? null) ? $data['piecesCount'] : null,
            brandCode: is_string($data['brandCode'] ?? null) ? $data['brandCode'] : null,
        );
    }
}
