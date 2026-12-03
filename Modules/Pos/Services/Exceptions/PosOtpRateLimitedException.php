<?php

namespace Modules\Pos\Services\Exceptions;

use DomainException;

class PosOtpRateLimitedException extends DomainException
{
    public function __construct(
        public readonly int $retryAfterSeconds,
        public readonly string $scope = 'pair',
        string $message = 'OTP_RATE_LIMITED'
    ) {
        parent::__construct($message);
    }
}
