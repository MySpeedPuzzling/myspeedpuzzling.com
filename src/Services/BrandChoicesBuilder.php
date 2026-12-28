<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetManufacturers;
use SpeedPuzzling\Web\Results\ManufacturerOverview;
use SpeedPuzzling\Web\Twig\ImageThumbnailTwigExtension;
use SpeedPuzzling\Web\Value\SearchText;

readonly final class BrandChoicesBuilder
{
    /**
     * Tom Select's `searchField` for these options. Never `text`: that one is markup, so typing "img" or a puzzle count
     * matched brands. `loose` = the name without its punctuation: "dtoys" finds "D-Toys", and a typed "cobble-hill" finds
     * "Cobble Hill" (assets/tom_select_punctuation.js). It weighs next to nothing: what the name itself finds keeps its order.
     */
    public const array SEARCH_FIELDS = [
        ['field' => 'name', 'weight' => 1],
        ['field' => 'eanPrefix', 'weight' => 1],
        ['field' => 'loose', 'weight' => 0.01],
    ];

    public function __construct(
        private GetManufacturers $getManufacturers,
        private ImageThumbnailTwigExtension $imageThumbnail,
    ) {
    }

    /**
     * Every brand, approved or not - a brand missing here gets typed again and becomes a
     * duplicate (docs/features/brand-duplicates.md). `text` is the option's HTML; `name` is the
     * plain brand name the picker compares typed text against.
     *
     * @param null|string $secretPuzzlesOfCompetitionId the add-to-round form: also the brands of this competition's
     *                                                 secret round puzzles (GetManufacturers::allIncludingUnapproved())
     *
     * @return array<array{value: string, text: string, name: string, eanPrefix: string, loose: string}>
     */
    public function build(null|string $secretPuzzlesOfCompetitionId = null, null|string $secretPuzzlesAddedByPlayerId = null): array
    {
        $brandChoices = [];

        foreach ($this->getManufacturers->allIncludingUnapproved($secretPuzzlesOfCompetitionId, $secretPuzzlesAddedByPlayerId) as $manufacturer) {
            $brandChoices[] = $this->choice($manufacturer);
        }

        return $brandChoices;
    }

    /**
     * The one option of the brand the add form opens with (a puzzle given, a refused submit) - the rest of the list is
     * fetched by the page (AddFormBrandsController). Nothing for a typed name or a brand the list leaves out.
     *
     * @return list<array{value: string, text: string, name: string, eanPrefix: string, loose: string}>
     */
    public function selected(null|string $brandId): array
    {
        if ($brandId === null || Uuid::isValid($brandId) === false) {
            return [];
        }

        foreach ($this->getManufacturers->allIncludingUnapproved() as $manufacturer) {
            if (strtolower($manufacturer->manufacturerId) === strtolower($brandId)) {
                return [$this->choice($manufacturer)];
            }
        }

        return [];
    }

    /**
     * @return array{value: string, text: string, name: string, eanPrefix: string, loose: string}
     */
    private function choice(ManufacturerOverview $manufacturer): array
    {
        $img = '';
        if ($manufacturer->manufacturerLogo !== null) {
            $img = <<<HTML
<img alt="Logo" class="img-fluid rounded-2"
    style="max-width: 40px; max-height: 40px;"
    src="{$this->imageThumbnail->thumbnailUrl($manufacturer->manufacturerLogo, 'puzzle_small')}"
/>
HTML;
        }

        // Rendered as HTML, and the name is whatever a player typed
        $name = htmlspecialchars($manufacturer->manufacturerName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $html = <<<HTML
<div class="py-1 d-flex low-line-height align-items-center">
    <div class="icon me-2">{$img}</div>
    <div class="pe-1">{$name} ({$manufacturer->puzzlesCount})</div>
</div>
HTML;

        return [
            'value' => $manufacturer->manufacturerId,
            'text' => $html,
            'name' => $manufacturer->manufacturerName,
            'eanPrefix' => $manufacturer->manufacturerEanPrefix ?? '',
            'loose' => SearchText::withoutPunctuation([$manufacturer->manufacturerName]),
        ];
    }
}
