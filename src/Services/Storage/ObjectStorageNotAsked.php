<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Storage;

use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * This web request has waited long enough for a failing storage: no request was made (ObjectStoragePatience)
 */
final class ObjectStorageNotAsked extends \RuntimeException implements TransportExceptionInterface
{
    public function __construct()
    {
        parent::__construct('Object storage was not asked: this request has already waited long enough for its failures.');
    }
}
