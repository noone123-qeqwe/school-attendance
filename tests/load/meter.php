<?php
// Loaded before every request in the lab only (see lab.sh meter): writes how much processor time it used.
(static function (): void {
    $ms = static function (): float {
        $u = getrusage();

        return ($u['ru_utime.tv_sec'] + $u['ru_stime.tv_sec']) * 1000 + ($u['ru_utime.tv_usec'] + $u['ru_stime.tv_usec']) / 1000;
    };
    $cpu = $ms();
    $start = microtime(true);
    register_shutdown_function(static function () use ($ms, $cpu, $start): void {
        // Once more from inside, so work that is done after the answer was sent counts too.
        register_shutdown_function(static function () use ($ms, $cpu, $start): void {
            $path = preg_replace(['#\?.*#', '#/(aqr\.|[A-Za-z0-9_-]{30,})[^/]*#', '#/\d+#', '#/LT[^/]*#'], ['', '/{token}', '/{id}', '/{class}'], $_SERVER['REQUEST_URI'] ?? '');
            @file_put_contents('/tmp/meter.log', implode("\t", [$_SERVER['REQUEST_METHOD'] ?? '', $path, http_response_code(), round($ms() - $cpu, 1), round((microtime(true) - $start) * 1000)]) . "\n", FILE_APPEND | LOCK_EX);
        });
    });
})();
