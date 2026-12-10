<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One partner on the "You're in" view: a typed name with its claim link to share (`claim`), a pick whose request waits
 * or was turned down (`request` - the joiner cannot tell a block either: a pick nobody was asked about reads the
 * same), or somebody linked to a profile (`linked`: an accepted pick, a used claim link).
 */
readonly final class OnlineJoinedPartner
{
    public const string CLAIM = 'claim';
    public const string REQUEST = 'request';
    public const string LINKED = 'linked';

    public function __construct(
        public string $name,
        public string $kind,
        public null|string $claimUrl = null,
    ) {
    }
}
