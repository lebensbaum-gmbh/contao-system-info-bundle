<?php

declare(strict_types=1);

namespace Lebensbaum\ContaoSystemInfoBundle\Maintenance;

use RuntimeException;

/** Only the originating request can release this job after kernel termination. */
final class RequestHandoff
{
    public static function defer(string $directory, string $id): void
    {
        $path = self::path($directory, $id);
        // Publish a positive signal only after the originating kernel is done.
        register_shutdown_function(static function () use ($path): void {
            $handle = @fopen($path, 'xb');
            if (false !== $handle) {
                fclose($handle);
            }
        });
    }

    public static function awaitRelease(string $directory, string $id, int $timeout = 30): void
    {
        $path = self::path($directory, $id);
        $deadline = hrtime(true) + $timeout * 1000000000;
        while (true) {
            clearstatcache(true, $path);
            if (is_file($path) && !is_link($path) && @unlink($path)) {
                return;
            }
            if (hrtime(true) >= $deadline) {
                throw new RuntimeException('Der aufrufende Webprozess hat den Auftrag nicht rechtzeitig freigegeben. Keine Änderungen durchgeführt.');
            }
            usleep(50000);
        }
    }

    private static function path(string $directory, string $id): string
    {
        if (1 !== preg_match('/\A[a-f0-9]{32}\z/', $id)) {
            throw new RuntimeException('Ungültige Wartungs-ID.');
        }

        return $directory.'/'.$id.'.request';
    }
}
