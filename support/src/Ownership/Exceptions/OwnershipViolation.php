<?php

declare(strict_types=1);

namespace Nvl\Support\Ownership\Exceptions;

use Nvl\Support\Exceptions\BusinessException;
use Throwable;

/**
 * Thrown when an actor attempts to fetch or mutate a record outside their soft ownership.
 *
 * @api
 */
final class OwnershipViolation extends BusinessException
{
    /** Create a neutral access denial without leaking foreign record details. */
    public function __construct(
        string $message = 'You do not have access to this record.',
        int $suggestedStatus = 403,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, suggestedStatus: $suggestedStatus, previous: $previous);
    }
}
