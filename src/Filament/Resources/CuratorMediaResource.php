<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Filament\Resources;

use Awcodes\Curator\Resources\Media\MediaResource;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\CuratorMediaReview;
use Capell\MediaLibrary\Support\CuratorMediaSiteListConstraint;
use Filament\Actions\Action;
use Filament\Panel;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Override;

/**
 * Curator's library resource, listing only the media the signed-in editor may use on their sites.
 */
class CuratorMediaResource extends MediaResource
{
    #[Override]
    public static function getModelLabel(): string
    {
        return (string) __('capell-media-library::package.curator_resource.model_label');
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return (string) __('capell-media-library::package.curator_resource.plural_model_label');
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-media-library::package.curator_resource.navigation_label');
    }

    #[Override]
    public static function getSlug(?Panel $panel = null): string
    {
        return 'media-library/curator-media';
    }

    /** A file on a live page has no Edit or Delete for somebody who may not publish there, so the list says who can change it. */
    #[Override]
    public static function table(Table $table): Table
    {
        return parent::table($table)->pushRecordActions([
            Action::make('whoCanChangeIt')
                ->label(__('capell-media-library::package.curator_resource.who_can_change_it'))
                ->icon(Heroicon::OutlinedEye)
                ->color('gray')
                ->visible(static fn (CuratorMedia $record): bool => CuratorMediaReview::required(auth()->user(), $record))
                ->modalHeading(__('capell-admin::media.review_title'))
                ->modalDescription(static fn (CuratorMedia $record): ?string => CuratorMediaReview::notice(auth()->user(), $record))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('capell-media-library::package.curator_resource.close')),
        ]);
    }

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        resolve(CuratorMediaSiteListConstraint::class)->apply($query, auth()->user());

        return $query;
    }
}
