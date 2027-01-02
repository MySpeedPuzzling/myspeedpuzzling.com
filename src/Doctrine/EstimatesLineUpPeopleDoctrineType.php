<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Doctrine;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\JsonbType;
use SpeedPuzzling\Web\Value\EstimatesLineUpPeople;

/**
 * player.estimates_line_up_people - JSONB in the database, EstimatesLineUpPeople in PHP
 */
final class EstimatesLineUpPeopleDoctrineType extends JsonbType
{
    public const string NAME = 'estimates_line_up_people';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): null|EstimatesLineUpPeople
    {
        $stored = parent::convertToPHPValue($value, $platform);

        return is_array($stored) ? EstimatesLineUpPeople::fromStored($stored) : null;
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): null|string
    {
        return parent::convertToDatabaseValue($value instanceof EstimatesLineUpPeople ? $value->toStored() : null, $platform);
    }
}
