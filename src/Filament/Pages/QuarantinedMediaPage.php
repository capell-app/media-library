<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Filament\Pages;

use Capell\Admin\Filament\Components\Tables\Columns\DateColumn;
use Capell\MediaLibrary\Actions\RestoreQuarantinedMediaAction;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\MediaHealthAuthorization;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Number;
use Override;

/** What was moved to quarantine, when it is deleted for good, and the way back. Opened from Media health. */
class QuarantinedMediaPage extends Page implements HasActions, HasTable
{
    use InteractsWithActions;
    use InteractsWithTable;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'media-library/quarantine';

    protected string $view = 'capell-admin::components.pages.table';

    public static function retentionDays(): int
    {
        $days = config('capell.media_library.quarantine_retention_days', 30);

        return is_numeric($days) ? max(0, (int) $days) : 30;
    }

    #[Override]
    public static function canAccess(): bool
    {
        return MediaHealthAuthorization::canDeleteOrphanMedia(auth()->user());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->query(static fn (): Builder => CuratorMedia::onlyTrashed())
            ->columns([
                TextColumn::make('name')
                    ->label(__('capell-admin::table.filename'))
                    ->size('sm')
                    ->wrap()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('type')
                    ->label(__('capell-admin::table.media_type'))
                    ->size('sm')
                    ->badge()
                    ->sortable(),
                TextColumn::make('size')
                    ->label(__('capell-admin::table.size'))
                    ->size('sm')
                    ->formatStateUsing(static fn (int $state): string => Number::fileSize($state))
                    ->sortable(),
                DateColumn::make('deleted_at')
                    ->label(__('capell-media-library::package.quarantine.moved_at'))
                    ->size('sm')
                    ->sortable(),
                DateColumn::make('deleted_for_good_at')
                    ->label(__('capell-media-library::package.quarantine.deleted_for_good_at'))
                    ->size('sm')
                    ->state(static function (CuratorMedia $record): ?CarbonInterface {
                        $movedAt = $record->getAttribute('deleted_at');

                        return $movedAt instanceof CarbonInterface ? $movedAt->copy()->addDays(self::retentionDays()) : null;
                    }),
            ])
            ->recordActions([
                Action::make('restore')
                    ->label(__('capell-media-library::package.quarantine.restore'))
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->authorize(static fn (): bool => self::canAccess())
                    ->action(static fn (CuratorMedia $record) => self::restore(new Collection([$record]))),
            ])
            ->toolbarActions([
                BulkAction::make('restore_selected')
                    ->label(__('capell-media-library::package.quarantine.restore_selected'))
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->authorize(static fn (): bool => self::canAccess())
                    ->action(static fn (Collection $records) => self::restore($records))
                    ->deselectRecordsAfterCompletion(),
            ])
            ->emptyStateHeading(__('capell-media-library::package.quarantine.empty'))
            ->defaultSort('deleted_at', 'desc');
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        return __('capell-media-library::package.quarantine.title');
    }

    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        return trans_choice('capell-media-library::package.quarantine.info', self::retentionDays());
    }

    /** @return array<string, string> */
    #[Override]
    public function getBreadcrumbs(): array
    {
        if (! MediaHealthPage::canAccess()) {
            return [];
        }

        return [
            MediaHealthPage::getUrl() => (string) __('capell-admin::heading.media_health'),
            self::getUrl() => (string) __('capell-media-library::package.quarantine.title'),
        ];
    }

    /** @param  Collection<int, CuratorMedia>  $records */
    private static function restore(Collection $records): void
    {
        $result = RestoreQuarantinedMediaAction::run(auth()->user(), $records->modelKeys());

        if ($result->restored > 0) {
            Notification::make('capell-media-library-restored')
                ->title(trans_choice('capell-media-library::package.quarantine.restored', $result->restored))
                ->success()
                ->send();
        }

        if ($result->withoutFile > 0) {
            Notification::make('capell-media-library-not-restored')
                ->title(trans_choice('capell-media-library::package.quarantine.without_file', $result->withoutFile))
                ->warning()
                ->send();
        }
    }
}
