<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `shared_barcode_enabled()` - whether the add form lets a player say that their box is another puzzle than the one
 * the scanned code finds (the kill switch ADD_FORM_SHARED_BARCODE, docs/features/barcode-scanner/shared-barcodes.md):
 * off, the form carries no texts for it, and its script does what it did before
 */
final class SharedBarcodeTwigExtension extends AbstractExtension
{
    public function __construct(
        #[Autowire(param: 'addFormSharedBarcode')]
        readonly private bool $enabled,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('shared_barcode_enabled', fn (): bool => $this->enabled),
        ];
    }
}
