<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Support;

use Awcodes\Curator\Support\MediaScope;
use Capell\MediaLibrary\Models\CuratorMedia;
use Illuminate\Database\Eloquent\Collection;

/**
 * Whether a person may choose a file: when the library list shows it to them. A file the record already holds is left
 * alone, so a saved picture keeps loading.
 */
final class NewMediaWithinReach
{
    /**
     * @param  array<array-key, mixed>  $held  the numbers already saved on the record
     * @return list<string> the numbers that are new and that the library does not list for this person
     */
    public static function refused(mixed $sent, array $held = []): array
    {
        $new = array_values(array_diff(MediaScope::extractIds($sent), MediaScope::extractIds($held)));

        if ($new === []) {
            return [];
        }

        $listed = resolve(CuratorMediaListContext::class)->during(
            static fn (): Collection => CuratorMedia::query()->whereKey($new)->get(),
        );

        return array_values(array_diff($new, MediaScope::extractIds($listed)));
    }

    /**
     * @param  array<array-key, mixed>  $item  one chosen file
     * @return list<string>
     */
    public static function numbersOf(array $item): array
    {
        return array_values(MediaScope::extractIds([$item]));
    }
}
