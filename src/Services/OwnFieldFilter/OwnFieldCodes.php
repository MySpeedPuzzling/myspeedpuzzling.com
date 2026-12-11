<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OwnFieldFilter;

/**
 * The code that stands for a value of a player's own field in an address (docs/features/own-field-filters.md "The
 * address carries no value text"): `c` + the first 10 characters of base64url(HMAC-SHA256(app secret, field id + NUL
 * + value)). Nobody reading a log can turn it back into the text - the key is the app secret, so not even a short
 * choice can be guessed by hashing candidates. A field id is one player's, so a code means nothing for another field.
 */
readonly final class OwnFieldCodes
{
    public function __construct(
        private string $kernelSecret,
    ) {
    }

    /**
     * @param string $value a choice as stored, a tag folded to lower case
     */
    public function code(string $fieldId, string $value): string
    {
        $mac = hash_hmac('sha256', 'own-field-filter' . "\0" . $fieldId . "\0" . $value, $this->kernelSecret, true);

        return 'c' . substr(rtrim(strtr(base64_encode($mac), '+/', '-_'), '='), 0, 10);
    }
}
