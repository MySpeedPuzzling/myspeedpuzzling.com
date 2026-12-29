<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Logging;

/**
 * The text of a database error without the values of the row it is about. PostgreSQL quotes them: the whole row after a
 * refused check or a missing value ("Failing row contains (…)"), the key after a unique or foreign key
 * ("Key (email)=(…) already exists"), the text it could not read ("invalid input syntax for type uuid: "…"") - what a
 * player typed, their address or phone. Kept: SQLSTATE, the sentence, the names of tables, columns, constraints and
 * types, the statement's line with its placeholders, the number of the parameter.
 *
 * A value may hold anything - quotes, brackets, line breaks, a line that looks like PostgreSQL's own - so it is never
 * matched: the text is read from its start and ends where the first value may begin; of the rest only what has one of
 * the known safe shapes is added again. An unknown message loses too much rather than too little.
 *
 * Used for everything that is reported, through OnlineTokenRedactor::redactReport(). Applying it twice changes nothing.
 */
final readonly class RefusedRowText
{
    public const string LEFT_OUT = '[left out]';

    /**
     * The error of a statement. Whole stay a failed connection (`SQLSTATE[08006] [7] …`) and a deadlock (40P01, its
     * DETAIL names processes and locks): they know no row
     */
    private const string STATEMENT_ERROR = '~SQLSTATE\[(?!40P01)\w+\](?! \[\d+\])~';

    /** What Symfony writes behind an uncaught exception's message */
    private const string PLACE = '~" at \S+ line \d+$~D';

    /**
     * The first place where a value may begin: a quote that does not follow the word for a thing with a name, the
     * DETAIL and CONTEXT lines, bytes that are no text
     */
    private const string FIRST_VALUE = '~
        (?:
            \b(?:relation|table|table\ name|column|column\ reference|constraint|index|sequence|view|trigger|type|function
                |schema|database|role|extension|encoding|cursor|savepoint|prepared\ statement|configuration|parameter)
            \ "[\w.$]+"
            | \bat\ or\ near\ "[^"\'\s]+"(?!\ of\ jsonpath)
        )(*SKIP)(*FAIL)
        | (?<quote>"(?!$))
        | (?<line>(?:\R|\\\\n)(?<name>DETAIL|CONTEXT):\s*)
        | \b0x[0-9a-f]{2}
    ~xD';

    private const string KEY = '~\GKey (?<columns>\(.+?\))=\((?:.*\) (?<ending>already exists|is duplicated|is not present in table "\w+"|is still referenced from table "\w+")\.)?~s';

    private const string PARAMETER = '~unnamed portal parameter \$\d+(?= = \'\.\.\.\'$|$)~D';

    /** Doctrine's own refusal to convert a value, before or after the database */
    private const string CONVERSION = '~(Could not convert (?:database|PHP) value )(?!of type |to ").+( to (?:Doctrine Type|type) )~s';

    public static function withoutValues(string $text): string
    {
        if (str_contains($text, 'Could not convert ')) {
            $text = preg_replace(self::CONVERSION, '$1' . self::LEFT_OUT . '$2', $text) ?? self::LEFT_OUT;
        }

        if (!str_contains($text, 'SQLSTATE[')) {
            return $text;
        }

        if (preg_match(self::STATEMENT_ERROR, $text, $error, PREG_OFFSET_CAPTURE) !== 1) {
            return preg_last_error() === PREG_NO_ERROR ? $text : self::LEFT_OUT;
        }

        $place = preg_match(self::PLACE, $text, $placeMatch) === 1 ? $placeMatch[0] : '';
        $body = substr($text, 0, strlen($text) - strlen($place));
        $found = preg_match(self::FIRST_VALUE, $body, $value, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $error[0][1]);

        if ($found === false) {
            return substr($text, 0, $error[0][1]) . $error[0][0] . ' ' . self::LEFT_OUT . $place;
        }

        if ($found === 0) {
            return $text;
        }

        [$start, $at] = $value[0];
        $kept = substr($body, 0, (int) $at);
        $name = $value['name'][0] ?? null;

        if ($name === 'DETAIL') {
            $kept .= "\nDETAIL:  " . self::key($body, (int) $at + strlen((string) $start));
        } elseif ($name === null) {
            $kept .= ($value['quote'][0] ?? null) === null ? self::LEFT_OUT : '"' . self::LEFT_OUT . '"';
        }

        if (preg_match(self::PARAMETER, $body, $parameter, 0, (int) $at) === 1) {
            $kept .= "\nCONTEXT:  " . $parameter[0];
        }

        return $kept . $place;
    }

    /**
     * The columns of a refused key and what is wrong with it
     */
    private static function key(string $body, int $offset): string
    {
        if (preg_match(self::KEY, $body, $key, 0, $offset) !== 1) {
            return self::LEFT_OUT;
        }

        return sprintf('Key %s=(%s)%s', $key['columns'], self::LEFT_OUT, isset($key['ending']) ? ' ' . $key['ending'] . '.' : '');
    }
}
