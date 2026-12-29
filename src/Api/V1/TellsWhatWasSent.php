<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ReflectionProperty;

/**
 * For the input of a PUT: a field left out keeps what is stored, a null that was sent is a change. Such a field has no
 * default value - the serializer sets the fields that were sent, a field left out stays uninitialized. The processor
 * asks wasSent() before it reads one.
 */
trait TellsWhatWasSent
{
    /**
     * Whether the request carried the field, null included.
     *
     * @param string $field the property's name; one that does not exist throws
     */
    public function wasSent(string $field): bool
    {
        return (new ReflectionProperty($this, $field))->isInitialized($this);
    }
}
