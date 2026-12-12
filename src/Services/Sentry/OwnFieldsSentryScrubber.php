<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Sentry;

use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Stacktrace;
use SpeedPuzzling\Web\Results\CustomFieldsForm;

/**
 * Nothing a player typed into their own fields goes to Sentry (docs/features/custom-fields.md "Nothing of a value
 * leaves the app"). The SDK attaches the request's body to every event (`send_default_pii`, RequestIntegration) - so a
 * warning or an exception during any POST that carries `my_fields[…]` (the add-result form, the values form of a
 * result, the collection item's edit form) would send what was typed as `request.data`.
 *
 * - **The body:** the `my_fields` entry is replaced by "[withheld]" whatever the SDK made of the body - the parsed
 *   form or JSON (an array, at any depth) or the raw text (then the whole body is withheld: there is no telling where
 *   a value ends in every encoding).
 * - **Stack frames:** the arguments of a frame inside the custom fields' own code (`CustomValues::normalise()`,
 *   `SubmittedValuesChange::apply()`, the filters by own fields `OwnField…`, …) are the values themselves - withheld,
 *   the frame stays. A filter by own fields binds a chosen choice or tag as a statement parameter (`ownf…`,
 *   OwnFieldFilterSql), and the writers bind whole values: when any frame of the event holds a statement reading or
 *   writing the values (its text names `custom_values`) or such a parameter, the arguments of every DBAL frame of the
 *   event are withheld - after array expansion DBAL passes the values on positionally, under `?`, where no parameter
 *   name gives them away (OwnFieldsSentryScrubberTest runs a real failing statement).
 *
 * The messages that carry values are kept out by GenericObjectSerializer. Runs in `before_send` and
 * `before_send_transaction` after OnlineTokenSentryScrubber (SentryBeforeSend).
 */
final readonly class OwnFieldsSentryScrubber
{
    public const string WITHHELD = '[withheld]';

    /** Functions whose arguments are a player's values, by a part of their class name */
    private const string OWN_FIELDS_CODE = '/Custom(?:Value|Field|Columns)|SubmittedValuesChange|OwnField|OwnFilter/';

    private const string PARAMETER_PREFIX = 'ownf';

    /** A statement's text that reads or writes the values (the column of both tables) or binds a filter's parameter */
    private const string VALUES_STATEMENT = '/custom_values|:' . self::PARAMETER_PREFIX . '/';

    /** A statement parameter of a filter by own fields (OwnFieldFilterSql) */
    private const string FILTER_PARAMETER = '/^' . self::PARAMETER_PREFIX . '/';

    public function scrub(Event $event): Event
    {
        $request = $event->getRequest();

        if (array_key_exists('data', $request)) {
            $request['data'] = self::withoutOwnFields($request['data']);
            $event->setRequest($request);
        }

        $stacktraces = array_map(static fn (ExceptionDataBag $exception): null|Stacktrace => $exception->getStacktrace(), $event->getExceptions());
        $stacktraces[] = $event->getStacktrace();
        $filterStatement = false;

        foreach ($stacktraces as $stacktrace) {
            foreach ($stacktrace?->getFrames() ?? [] as $frame) {
                $filterStatement = $filterStatement || self::holdsFilterParameters($frame->getVars());
            }
        }

        foreach ($stacktraces as $stacktrace) {
            self::scrubFrames($stacktrace, $filterStatement);
        }

        return $event;
    }

    private static function withoutOwnFields(mixed $body): mixed
    {
        if (is_array($body)) {
            foreach ($body as $key => $value) {
                $body[$key] = $key === CustomFieldsForm::INPUT ? self::WITHHELD : self::withoutOwnFields($value);
            }

            return $body;
        }

        // A raw body (a content type PHP does not parse, a broken one): withheld as a whole
        if (is_string($body) && stripos(rawurldecode($body), CustomFieldsForm::INPUT) !== false) {
            return self::WITHHELD;
        }

        return $body;
    }

    private static function scrubFrames(null|Stacktrace $stacktrace, bool $filterStatement): void
    {
        foreach ($stacktrace?->getFrames() ?? [] as $frame) {
            $function = $frame->getRawFunctionName() ?? $frame->getFunctionName();

            if ($frame->getVars() === []) {
                continue;
            }

            $ownCode = $function !== null && preg_match(self::OWN_FIELDS_CODE, $function) === 1;
            $statementCode = $filterStatement && $function !== null && str_starts_with(ltrim($function, '\\'), 'Doctrine\\DBAL\\');

            if ($ownCode === false && $statementCode === false && self::holdsFilterParameters($frame->getVars()) === false) {
                continue;
            }

            $frame->setVars(array_fill_keys(array_keys($frame->getVars()), self::WITHHELD));
        }
    }

    /**
     * @param array<mixed> $vars
     */
    private static function holdsFilterParameters(array $vars, int $depth = 0): bool
    {
        foreach ($vars as $key => $value) {
            if (is_string($key) && preg_match(self::FILTER_PARAMETER, $key) === 1) {
                return true;
            }

            if (is_string($value) && preg_match(self::VALUES_STATEMENT, $value) === 1) {
                return true;
            }

            if (is_array($value) && $depth < 3 && self::holdsFilterParameters($value, $depth + 1)) {
                return true;
            }
        }

        return false;
    }
}
