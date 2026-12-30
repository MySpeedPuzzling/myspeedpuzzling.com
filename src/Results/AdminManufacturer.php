<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class AdminManufacturer
{
    public function __construct(
        public string $manufacturerId,
        public string $name,
        public null|string $slug,
        public bool $approved,
        public null|string $logo,
        public int $puzzlesCount,
    ) {
    }

    /**
     * @return array{manufacturerId: string, name: string, slug: null|string, approved: bool, logo: null|string, puzzlesCount: int}
     */
    public function toArray(): array
    {
        return [
            'manufacturerId' => $this->manufacturerId,
            'name' => $this->name,
            'slug' => $this->slug,
            'approved' => $this->approved,
            'logo' => $this->logo,
            'puzzlesCount' => $this->puzzlesCount,
        ];
    }
}
