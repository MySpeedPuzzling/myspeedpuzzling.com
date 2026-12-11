<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Doctrine\HalfvecDoctrineType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class HalfvecDoctrineTypeTest extends KernelTestCase
{
    public function testDeclaresTheDimensionFromTheLength(): void
    {
        $type = new HalfvecDoctrineType();
        $platform = new PostgreSQLPlatform();

        self::assertSame('halfvec(1152)', $type->getSQLDeclaration(['length' => 1152], $platform));
        self::assertSame('halfvec', $type->getSQLDeclaration([], $platform));
    }

    public function testRoundTripsThroughPostgres(): void
    {
        self::bootKernel();
        $database = self::getContainer()->get(Connection::class);
        $platform = $database->getDatabasePlatform();
        $type = new HalfvecDoctrineType();

        // Values half precision holds exactly - any other comes back rounded to 3-4 significant digits
        $vector = [0.5, -0.25, 1.0, 0.0, 65504.0, -2.0, 5.9604644775390625E-8];
        $written = $type->convertToDatabaseValue($vector, $platform);
        self::assertSame('[0.5,-0.25,1.0,0.0,65504.0,-2.0,5.960464477539063e-8]', $written);

        $stored = $database->fetchOne('SELECT CAST(CAST(:vector AS halfvec(7)) AS text)', ['vector' => $written]);

        self::assertSame($vector, $type->convertToPHPValue($stored, $platform));
        self::assertNull($type->convertToPHPValue(null, $platform));
        self::assertNull($type->convertToDatabaseValue(null, $platform));
    }

    #[DataProvider('valuesPgvectorWouldRefuse')]
    public function testRefusesWhatPgvectorWouldRefuse(mixed $invalid): void
    {
        $this->expectException(InvalidType::class);

        (new HalfvecDoctrineType())->convertToDatabaseValue($invalid, new PostgreSQLPlatform());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function valuesPgvectorWouldRefuse(): iterable
    {
        yield 'NaN' => [[NAN]];
        yield 'infinity' => [[INF]];
        yield 'empty' => [[]];
        yield 'not a list' => [['a' => 1.0]];
        yield 'a numeric string' => [['0.5']];
        yield 'not an array' => ['string'];
    }

    public function testRefusesAnUnreadableDatabaseValue(): void
    {
        $this->expectException(ValueNotConvertible::class);

        (new HalfvecDoctrineType())->convertToPHPValue('[1,x]', new PostgreSQLPlatform());
    }
}
