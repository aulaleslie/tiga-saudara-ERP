<?php

namespace Modules\Product\Exceptions;

use RuntimeException;

class SerialReactivationBlockedException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $blockerType = 'invalid_state',
        public readonly ?string $documentReference = null,
    ) {
        parent::__construct($message);
    }
}
