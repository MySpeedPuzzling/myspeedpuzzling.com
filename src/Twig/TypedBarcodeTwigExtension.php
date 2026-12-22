<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `typed_barcode_enabled()` - whether the add form offers typing a barcode and suggests an unknown code for the puzzle
 * picked by name (the kill switch TYPED_BARCODE, docs/features/barcode-scanner/typed-barcode.md)
 */
final class TypedBarcodeTwigExtension extends AbstractExtension
{
    public function __construct(
        #[Autowire(param: 'typedBarcode')]
        readonly private bool $enabled,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('typed_barcode_enabled', fn (): bool => $this->enabled),
        ];
    }
}
