<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Validator;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Validator\NotCommonPassword;
use SpeedPuzzling\Web\Validator\NotCommonPasswordValidator;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * @extends ConstraintValidatorTestCase<NotCommonPasswordValidator>
 */
final class NotCommonPasswordValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): NotCommonPasswordValidator
    {
        return new NotCommonPasswordValidator();
    }

    #[DataProvider('commonPasswords')]
    public function testRefusesWhatEverybodyGuessesFirst(string $password): void
    {
        $this->validator->validate($password, new NotCommonPassword());

        $this->buildViolation('auth.password_too_common')->assertRaised();
    }

    /**
     * @return iterable<array{string}>
     */
    public static function commonPasswords(): iterable
    {
        yield ['password'];
        yield ['PassWord123'];
        yield ['12345678'];
        yield ['SpeedPuzzling'];
        yield ['aaaaaaaaa'];
    }

    #[DataProvider('finePasswords')]
    public function testLeavesEverythingElseAlone(string $password): void
    {
        $this->validator->validate($password, new NotCommonPassword());

        $this->assertNoViolation();
    }

    /**
     * @return iterable<array{string}>
     */
    public static function finePasswords(): iterable
    {
        // Empty and too short have messages of their own
        yield [''];
        yield ['aaa'];
        yield ['mypassword-and-more'];
        yield ['kocka-na-okne'];
        yield ['ラベンダー畑のパズル'];
    }
}
