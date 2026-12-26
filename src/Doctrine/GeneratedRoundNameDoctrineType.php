<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Doctrine;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\JsonType;
use SpeedPuzzling\Web\Value\GeneratedRoundName;

final class GeneratedRoundNameDoctrineType extends JsonType
{
    public const string NAME = 'generated_round_name';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): null|GeneratedRoundName
    {
        return GeneratedRoundName::fromStored(parent::convertToPHPValue($value, $platform));
    }

    /**
     * @param null|GeneratedRoundName $value
     */
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): null|string
    {
        return parent::convertToDatabaseValue($value?->toStored(), $platform);
    }
}
