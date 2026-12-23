<?php

namespace App\Services\Assistant;

use RuntimeException;

/**
 * The language model did not answer. The message is for the log, not the
 * reader; the code is the HTTP status, 0 when nothing was reached at all.
 */
class ModelUnavailable extends RuntimeException
{
    /**
     * Would the next question fail the same way? A refused request is about
     * that one conversation, and no reason to stop asking for everybody.
     */
    public function lasting(): bool
    {
        return in_array($this->code, [0, 401, 403, 404, 429], true) || $this->code >= 500;
    }
}
