<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantImport\Roster\Format;

use SpeedPuzzling\Web\Services\ParticipantImport\Roster\RosterHeaders;
use SpeedPuzzling\Web\Value\Roster\RosterField;

/**
 * A format recognised by a set of headers it must have (and some it must not - so two shapes sharing columns never both
 * claim a file), reading each field from the first column whose header is one of its names or matches its pattern.
 * Headers are compared by RosterHeaders::normalise().
 */
abstract class HeaderSignatureFormat implements RosterExportFormat
{
    /**
     * @return list<string> normalised headers that must all be there
     */
    abstract protected function signature(): array;

    /**
     * @return array<value-of<RosterField>, list<string>> field => normalised header names
     */
    abstract protected function names(): array;

    /**
     * @return array<value-of<RosterField>, string> field => a regular expression over the normalised header
     */
    protected function patterns(): array
    {
        return [];
    }

    /**
     * @return list<value-of<RosterField>> fields without which the file is not this shape (the order number always, for
     *                                     a shape joined on it)
     */
    protected function requiredFields(): array
    {
        return [RosterField::OrderNumber->value];
    }

    /**
     * Joined on the order number - false for a shape that is a whole roster in one file and has none (a participant
     * list: RosterJoin numbers its rows itself)
     */
    protected function hasOrderNumber(): bool
    {
        return true;
    }

    /**
     * @return list<string> normalised headers that rule this format out
     */
    protected function excluded(): array
    {
        return [];
    }

    /**
     * @return list<string> normalised headers (besides the signature) that make a single file this export beyond doubt -
     *                      none = a single file of this shape is never read as a roster
     */
    protected function aloneSignature(): array
    {
        return [];
    }

    public function recognisedAlone(array $headers): bool
    {
        if ($this->aloneSignature() === [] || $this->columns($headers) === null) {
            return false;
        }

        $normalised = array_map(RosterHeaders::normalise(...), $headers);

        return array_diff($this->aloneSignature(), $normalised) === [];
    }

    public function columns(array $headers): null|array
    {
        $normalised = array_map(RosterHeaders::normalise(...), $headers);

        foreach ($this->signature() as $header) {
            if (!in_array($header, $normalised, true)) {
                return null;
            }
        }

        foreach ($this->excluded() as $header) {
            if (in_array($header, $normalised, true)) {
                return null;
            }
        }

        $columns = [];
        $taken = [];
        $names = $this->names();
        $patterns = $this->patterns();

        foreach (RosterField::cases() as $field) {
            foreach ($normalised as $index => $header) {
                if ($header === '' || isset($taken[$index])) {
                    continue;
                }

                $pattern = $patterns[$field->value] ?? null;

                if (in_array($header, $names[$field->value] ?? [], true) || ($pattern !== null && preg_match($pattern, $header) === 1)) {
                    $columns[$field->value] = $index;
                    $taken[$index] = true;

                    break;
                }
            }
        }

        $required = $this->hasOrderNumber() ? [RosterField::OrderNumber->value, ...$this->requiredFields()] : $this->requiredFields();

        foreach (array_unique($required) as $field) {
            if (!isset($columns[$field])) {
                return null;
            }
        }

        return $columns;
    }
}
