<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Logging;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\Logging\RefusedRowText;

/**
 * The texts as PostgreSQL 18 writes them, with what somebody could have typed (all made up). That a really refused row
 * goes through this on both ways out is DatabaseErrorsWithoutRowValuesTest.
 */
final class RefusedRowTextTest extends TestCase
{
    /** Quotes, brackets, line breaks and lines that look like PostgreSQL's own */
    private const string TYPED = "typed-1\") already exists.\nDETAIL:  Key (typed-2)=(typed-3) is not present in table \"player\".\nCONTEXT:  typed-4 constraint \"typed-5\", 'typed-6'";

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideErrors(): iterable
    {
        $typed = self::TYPED;
        $check = 'SQLSTATE[23514]: Check violation: 7 ERROR:  new row for relation "refusal" violates check constraint "refusal_name_check"';
        $unique = 'SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "refusal_email"';
        $syntax = 'SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type';

        yield 'check' => ["$check\nDETAIL:  Failing row contains (null, $typed, null).", "$check\nDETAIL:  [left out]"];
        yield 'uncaught, as Symfony logs it' => [
            "Uncaught PHP Exception Doctrine\\DBAL\\Exception\\DriverException: \"An exception occurred while executing a query: $check\nDETAIL:  Failing row contains ($typed).\" at ExceptionConverter.php line 88",
            "Uncaught PHP Exception Doctrine\\DBAL\\Exception\\DriverException: \"An exception occurred while executing a query: $check\nDETAIL:  [left out]\" at ExceptionConverter.php line 88",
        ];
        yield 'line break written as \n' => ["$check\\nDETAIL:  Failing row contains ($typed).", "$check\nDETAIL:  [left out]"];
        yield 'unique' => ["$unique\nDETAIL:  Key (email)=($typed) already exists.", "$unique\nDETAIL:  Key (email)=([left out]) already exists."];
        yield 'unique, more columns and an expression' => ["$unique\nDETAIL:  Key (lower(email), name)=($typed, ok) already exists.", "$unique\nDETAIL:  Key (lower(email), name)=([left out]) already exists."];
        yield 'foreign key' => [
            "SQLSTATE[23503]: Foreign key violation: 7 ERROR:  insert or update on table \"a\" violates foreign key constraint \"fk_a\"\nDETAIL:  Key (b_id)=($typed) is not present in table \"b\".",
            "SQLSTATE[23503]: Foreign key violation: 7 ERROR:  insert or update on table \"a\" violates foreign key constraint \"fk_a\"\nDETAIL:  Key (b_id)=([left out]) is not present in table \"b\".",
        ];
        yield 'missing value' => [
            "SQLSTATE[23502]: Not null violation: 7 ERROR:  null value in column \"name\" of relation \"refusal\" violates not-null constraint\nDETAIL:  Failing row contains ($typed).",
            "SQLSTATE[23502]: Not null violation: 7 ERROR:  null value in column \"name\" of relation \"refusal\" violates not-null constraint\nDETAIL:  [left out]",
        ];
        yield 'wrong type' => ["$syntax uuid: \"$typed\"\nCONTEXT:  unnamed portal parameter \$2 = '...'", "$syntax uuid: \"[left out]\"\nCONTEXT:  unnamed portal parameter \$2"];
        yield 'json' => [
            "$syntax json\nDETAIL:  Token \"typed\" is invalid.\nCONTEXT:  JSON data, line 1: {\"a\": typed...\nunnamed portal parameter \$2 = '...'",
            "$syntax json\nDETAIL:  [left out]\nCONTEXT:  unnamed portal parameter \$2",
        ];
        yield 'out of range' => ['SQLSTATE[22003]: Numeric value out of range: 7 ERROR:  "typed" is out of range for type double precision', 'SQLSTATE[22003]: Numeric value out of range: 7 ERROR:  "[left out]"'];
        yield 'search words' => ["SQLSTATE[42601]: Syntax error: 7 ERROR:  syntax error in tsquery: \"$typed\"", 'SQLSTATE[42601]: Syntax error: 7 ERROR:  syntax error in tsquery: "[left out]"'];
        yield 'bytes that are no text' => [
            "SQLSTATE[22021]: Character not in repertoire: 7 ERROR:  invalid byte sequence for encoding \"UTF8\": 0xe2 0x28\nCONTEXT:  unnamed portal parameter \$1",
            "SQLSTATE[22021]: Character not in repertoire: 7 ERROR:  invalid byte sequence for encoding \"UTF8\": [left out]\nCONTEXT:  unnamed portal parameter \$1",
        ];
        yield 'Doctrine, from the database' => ["Could not convert database value \"$typed\" to Doctrine Type uuid. Expected format \"x\".", 'Could not convert database value [left out] to Doctrine Type uuid. Expected format "x".'];
        yield 'Doctrine, to the database' => ["Could not convert PHP value '$typed' to type uuid. Expected one of the following types: null.", 'Could not convert PHP value [left out] to type uuid. Expected one of the following types: null.'];
    }

    #[DataProvider('provideErrors')]
    public function testTheValuesGoAndTheNamesStay(string $error, string $reported): void
    {
        self::assertSame($reported, RefusedRowText::withoutValues($error));
        self::assertSame($reported, RefusedRowText::withoutValues($reported), 'The log and Sentry both do it');
        self::assertStringNotContainsString('typed', $reported);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTextsWithoutValues(): iterable
    {
        yield 'too long' => ['Uncaught PHP Exception X: "SQLSTATE[22001]: String data, right truncated: 7 ERROR:  value too long for type character varying(10)" at X.php line 5'];
        yield 'too long, quoted by Messenger' => ['Error: "SQLSTATE[22001]: String data, right truncated: 7 ERROR:  value too long for type character varying(10)"'];
        yield 'a column that is not there' => ["SQLSTATE[42703]: Undefined column: 7 ERROR:  column \"nope\" does not exist\nLINE 1: SELECT nope FROM refusal WHERE name = \$1\n               ^\nHINT:  Perhaps you meant to reference the column \"refusal.name\"."];
        yield 'a wrong statement' => ["SQLSTATE[42601]: Syntax error: 7 ERROR:  syntax error at or near \"WHERE\"\nLINE 1: SELECT FROM WHERE name = \$1"];
        yield 'no connection' => ['SQLSTATE[08006] [7] connection to server at "postgres" (10.0.0.1), port 5432 failed: FATAL:  password authentication failed for user "app"'];
        yield 'a deadlock' => ["SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected\nDETAIL:  Process 12 waits for ShareLock on transaction 34; blocked by process 56.\nHINT:  See server log for query details.\nCONTEXT:  while updating tuple (0,1) in relation \"refusal\""];
        yield 'no error of the database' => ["A \"quoted\" sentence\nDETAIL:  stays"];
    }

    #[DataProvider('provideTextsWithoutValues')]
    public function testATextWithoutValuesStaysWhole(string $text): void
    {
        self::assertSame($text, RefusedRowText::withoutValues($text));
    }
}
