<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Validator;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * A short fixed list, compared without upper/lower case, plus one character repeated. On purpose no strength estimator
 * and no breach lookup: both refused passwords people considered fine (decision of 2026-07-30, StrongPassword).
 * Only passwords of StrongPassword::MINIMUM_LENGTH and more are listed - shorter ones are refused anyway.
 */
final class NotCommonPasswordValidator extends ConstraintValidator
{
    private const array COMMON = [
        // Digits
        '12345678', '123456789', '1234567890', '12345678910', '0123456789', '123123123', '87654321', '987654321',
        '9876543210', '0987654321', '11223344', '1122334455', '12344321', '12341234', '123454321', '147258369',
        '789456123', '123321123', '12121212', '11112222', '123456123', '123456123456',
        // Keyboard rows
        'qwertyui', 'qwertyuiop', 'qwerty12', 'qwerty123', 'qwerty1234', 'qwerty12345', 'qwerty123456', 'qwertz123',
        'qwertzui', 'qwertzuiop', 'azerty123', 'azertyuiop', 'asdfghjk', 'asdfghjkl', 'asdfasdf', 'asdf1234',
        '1q2w3e4r', '1q2w3e4r5t', '1q2w3e4r5t6y', '1qaz2wsx', '1qaz2wsx3edc', 'zaq12wsx', 'q1w2e3r4', 'q1w2e3r4t5',
        'qazwsxedc', 'qazwsx123', 'zxcvbnm1', 'zxcvbnm123',
        // Letters and digits
        'abcdefgh', 'abcdefghi', 'abcd1234', 'abc12345', 'abc123456', 'abc123abc', 'a1b2c3d4', 'a1b2c3d4e5',
        'a12345678', 'a123456789', '12345678a', '123456789a', '1234abcd', '123456abc', 'aa123456', 'aa12345678',
        // Words
        'password', 'password1', 'password12', 'password123', 'password1234', 'password!', 'password1!', 'passw0rd',
        'p@ssword', 'p@ssw0rd', 'p@ssword1', 'p@ssw0rd1', 'passwort', 'passwort1', 'passwort123', 'motdepasse',
        'motdepasse1', 'contraseña', 'contrasena', 'heslo123', 'heslo1234', 'heslo12345', 'mojeheslo', 'iloveyou',
        'iloveyou1', 'iloveyou2', 'welcome1', 'welcome123', 'sunshine', 'sunshine1', 'princess', 'princess1',
        'football', 'football1', 'baseball', 'baseball1', 'superman', 'superman1', 'trustno1', 'letmein1', 'letmein123',
        'whatever', 'computer', 'internet', 'starwars', 'pokemon123', 'michelle', 'jennifer', 'changeme', 'changeme1',
        'admin123', 'admin1234', 'administrator', 'monkey123', 'dragon123', 'secret123', 'test1234', 'testtest',
        // This site
        'speedpuzzling', 'speedpuzzling1', 'speedpuzzling123', 'myspeedpuzzling', 'myspeedpuzzling1',
        'speedpuzzle', 'speedpuzzler', 'puzzle123', 'puzzle1234', 'puzzles1', 'puzzles123', 'puzzling', 'puzzling1',
        'puzzling123', 'ravensburger', 'jigsaw123', 'jigsawpuzzle',
    ];

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof NotCommonPassword) {
            throw new UnexpectedTypeException($constraint, NotCommonPassword::class);
        }

        if (!is_string($value) || $value === '') {
            return;
        }

        $folded = mb_strtolower($value);
        $oneCharacterRepeated = mb_strlen($folded) >= StrongPassword::MINIMUM_LENGTH
            && count(array_unique(mb_str_split($folded))) === 1;

        if ($oneCharacterRepeated || in_array($folded, self::COMMON, true)) {
            $this->context->buildViolation($constraint->message)->addViolation();
        }
    }
}
