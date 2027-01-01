<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Listeners;

use Capell\Core\Models\Media;
use Capell\MediaLibrary\Actions\RenewPictureCopiesAction;
use Capell\MediaLibrary\Support\CuratorMediaSiteListConstraint;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Throwable;

/** A picture that is replaced in Media is replaced on the pages that show a copy of it as well. */
final class RenewCopiesOfAReplacedPicture
{
    public static function updated(Media $picture): void
    {
        $before = $picture->getOriginal('custom_properties');
        $replacedAt = $picture->getCustomProperty('replaced_at');

        if ($replacedAt === null
            || (! $picture->wasChanged('size') && (is_array($before) ? ($before['replaced_at'] ?? null) : null) === $replacedAt)
            || ! CuratorMediaSiteListConstraint::knowsOrigins()) {
            return;
        }

        // Until then Media can still take the replacement back.
        DB::afterCommit(static function () use ($picture): void {
            try {
                $renewed = RenewPictureCopiesAction::run($picture->fresh() ?? $picture);
            } catch (Throwable $throwable) {
                report($throwable);
                $renewed = false;
            }

            if (! $renewed && auth()->check()) {
                Notification::make()
                    ->title(__('capell-media-library::package.copies.not_renewed'))
                    ->body(__('capell-media-library::package.copies.not_renewed_help'))
                    ->warning()
                    ->persistent()
                    ->send();
            }
        });
    }
}
