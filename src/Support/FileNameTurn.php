<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Support;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Curator looks whether a file name is free and writes the file later. Whoever writes a new file under the same name,
 * from an upload or from Media, takes turns, so that nobody overwrites the file of somebody else.
 */
final class FileNameTurn
{
    public static function lockName(string $name): string
    {
        return 'capell-media-library.file-name.' . $name;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public static function during(string $name, Closure $write): mixed
    {
        $lock = Cache::lock(self::lockName($name), 120);
        $lock->block(60);

        try {
            return $write();
        } finally {
            $lock->release();
        }
    }
}
