<?php

namespace App\Events\Concerns;

/** Without a live connection nobody can receive the event, so it is not put on the queue for nothing. */
trait NeedsLiveConnection
{
    public function broadcastWhen(): bool
    {
        return !in_array(config('broadcasting.default'), [null, '', 'null'], true);
    }
}
