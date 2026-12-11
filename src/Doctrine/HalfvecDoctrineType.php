<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Doctrine;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\Type;

/**
 * pgvector's `halfvec(N)` - a vector of N half-precision floats (docs/features/insights/ai-opportunities/05-pgvector.md).
 * PHP side a list<float>, database side pgvector's text form `[0.5,-0.25,1.0]`. The dimension is the column's length
 * (`#[Column(type: HalfvecDoctrineType::NAME, length: 1152)]` → `halfvec(1152)`); reading the schema back,
 * CustomIndexFilteringPostgreSQLSchemaManager takes it from the column's type, so the diff stays empty.
 *
 * Half precision keeps about 3 significant digits: a value read back equals the written one only when it is a half
 * float already (0.5, -0.25, a decoded f16 embedding) - then exactly. pgvector refuses NaN, ±infinity and values
 * beyond ±65504 - convertToDatabaseValue() refuses the first two itself, so no statement fails half way through a
 * transaction.
 */
final class HalfvecDoctrineType extends Type
{
    public const string NAME = 'halfvec';

    /**
     * @param array<string, mixed> $column
     */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        $length = $column['length'] ?? null;

        return is_int($length) && $length > 0 ? sprintf('halfvec(%d)', $length) : 'halfvec';
    }

    /**
     * @throws InvalidType
     */
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): null|string
    {
        if ($value === null) {
            return null;
        }

        if (!is_array($value) || !array_is_list($value) || $value === []) {
            throw InvalidType::new($value, self::NAME, ['null', 'list<float>']);
        }

        foreach ($value as $element) {
            if ((!is_float($element) && !is_int($element)) || !is_finite((float) $element)) {
                throw InvalidType::new($value, self::NAME, ['null', 'list<float> of finite numbers']);
            }
        }

        // json_encode writes the shortest exact form of each double ("0.5", "5.960464477539063e-8") - pgvector's input
        // syntax; JSON_PRESERVE_ZERO_FRACTION only keeps "1.0" a float for the reader's eye
        return json_encode(array_map(floatval(...), $value), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @return null|list<float>
     *
     * @throws ValueNotConvertible
     */
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): null|array
    {
        if ($value === null) {
            return null;
        }

        if (!is_string($value) || !str_starts_with($value, '[') || !str_ends_with($value, ']') || strlen($value) < 3) {
            throw ValueNotConvertible::new($value, self::NAME);
        }

        $elements = [];

        foreach (explode(',', substr($value, 1, -1)) as $element) {
            if (!is_numeric($element)) {
                throw ValueNotConvertible::new($value, self::NAME);
            }

            $elements[] = (float) $element;
        }

        // pgvector prints each element as the shortest decimal of its float32 value ("5.9604645E-8"); back through
        // float32 it is that value exactly - every half float is a float32, so a written half float reads back as itself
        $float32 = unpack('g*', pack('g*', ...$elements));
        assert(is_array($float32));
        $vector = [];

        foreach ($float32 as $element) {
            assert(is_float($element));
            $vector[] = $element;
        }

        return $vector;
    }
}
