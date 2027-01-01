<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Filament\Support;

use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\MediaUsageReferenceChecker;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Illuminate\Support\Collection;

/**
 * The question before a library file is removed says when the file is in use, and that its address works until the file
 * is gone for good. It is asked once the window is open.
 */
final class WarnBeforeRemovingUsedMedia
{
    public static function apply(Action $action): void
    {
        $action->modalDescription(static function (Action $action): ?string {
            $record = $action instanceof BulkAction ? null : $action->getRecord();

            return self::warning($action instanceof BulkAction ? collect($action->getSelectedRecords()->all()) : collect([$record]));
        });
    }

    /** @param  Collection<array-key, mixed>  $media */
    private static function warning(Collection $media): ?string
    {
        $files = $media->filter(static fn (mixed $item): bool => $item instanceof CuratorMedia)->values();
        $used = count(resolve(MediaUsageReferenceChecker::class)->referencedMediaIds($files));

        // Without words of its own the window asks its usual question.
        if ($files->isEmpty()) {
            return null;
        }

        $days = config('capell.media_library.quarantine_retention_days', 30);
        $days = is_numeric($days) ? max(0, (int) $days) : 30;

        return implode(' ', array_filter([
            $used === 0 ? null : trans_choice('capell-media-library::package.remove_used', $used, ['count' => $used]),
            trans_choice('capell-media-library::package.remove_address', $days, ['count' => $days]),
        ]));
    }
}
