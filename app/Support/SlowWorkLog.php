<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Writes slow pages and queries to the server log. Never the address, values or person, only which page and which query. */
class SlowWorkLog
{
    public static function watch(Application $app): void
    {
        $requestMs = (int) config('logging.channels.slow.slow_request_ms');
        $queryMs = (int) config('logging.channels.slow.slow_query_ms');

        $kernel = $app->runningInConsole() ? null : $app->make(Kernel::class);
        if ($requestMs > 0 && $kernel instanceof \Illuminate\Foundation\Http\Kernel) {
            $kernel->whenRequestLifecycleIsLongerThan($requestMs, function (CarbonInterface $startedAt, Request $request, $response) {
                self::write('Slow page', [
                    'page' => $request->method() . ' ' . ($request->route()?->uri() ?? 'unknown'),
                    'status' => $response->getStatusCode(),
                    'ms' => (int) abs($startedAt->diffInMilliseconds()),
                ]);
            });
        }

        if ($queryMs > 0) {
            DB::listen(function (QueryExecuted $query) use ($queryMs) {
                if ($query->time >= $queryMs) {
                    self::write('Slow query', ['ms' => (int) $query->time, 'sql' => mb_substr(self::withoutValues($query->sql), 0, 500)]);
                }
            });
        }
    }

    /** Query values are bound apart from the text already. This also blanks any that were written into it. */
    public static function withoutValues(string $sql): string
    {
        return (string) preg_replace(['/\'(?:[^\'\\\\]|\\\\.|\'\')*\'/', '/\b\d{3,}\b/'], '?', $sql);
    }

    private static function write(string $message, array $context): void
    {
        try {
            Log::channel('slow')->warning($message, $context);
        } catch (\Throwable) {
            // Watching must never break the page it watches.
        }
    }
}
