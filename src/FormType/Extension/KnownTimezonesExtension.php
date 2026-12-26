<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType\Extension;

use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\Extension\Core\Type\TimezoneType;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Symfony's time zone list is PHP's; a zone ICU does not know could be picked there and never printed afterwards
 * (TimezoneIdentifier).
 */
final class KnownTimezonesExtension extends AbstractTypeExtension
{
    /**
     * @return iterable<class-string>
     */
    public static function getExtendedTypes(): iterable
    {
        return [TimezoneType::class];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('choice_filter', static fn (mixed $zone): bool => is_string($zone) === false || TimezoneIdentifier::isListed($zone));
    }
}
