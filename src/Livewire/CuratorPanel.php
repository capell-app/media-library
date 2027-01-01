<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Livewire;

use Awcodes\Curator\Components\Modals\CuratorPanel as BaseCuratorPanel;
use Awcodes\Curator\Facades\Curator;
use Awcodes\Curator\Models\Media as BaseCuratorMedia;
use Awcodes\Curator\Support\MediaScope;
use Capell\Core\Models\Media;
use Capell\MediaLibrary\Actions\CopyMediaPictureAction;
use Capell\MediaLibrary\Filament\Components\CuratorUploader;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\CuratorMediaListContext;
use Capell\MediaLibrary\Support\CuratorMediaSiteListConstraint;
use Capell\MediaLibrary\Support\MediaPicture;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Override;
use Throwable;

final class CuratorPanel extends BaseCuratorPanel
{
    /**
     * The upload and the alt text sit in the one picker window: alt text is asked for beside the
     * new files and is optional, so an editor is never sent to a second screen to describe an image.
     */
    #[Override]
    public function form(Schema $schema): Schema
    {
        $schema = CuratorUploader::during(fn (): Schema => parent::form($schema));

        return $schema->components([
            ...$schema->getComponents(withHidden: true),
            TextInput::make('alt')
                ->label(__('curator::forms.fields.alt'))
                ->helperText(__('capell-media-library::package.fields.upload_alt_help'))
                ->maxLength(255)
                ->visible(fn (Get $get): bool => count(Arr::wrap($get('files_to_add'))) > 0),
        ]);
    }

    #[Override]
    public function mount(): void
    {
        $this->settings = [
            'diskName' => Curator::getDiskName(),
            'visibility' => Curator::getVisibility(),
            ...($this->settings ?? []),
        ];

        parent::mount();

        // Picker selection rules include closures. Only the panel's file rules belong in its Livewire snapshot.
        $this->rules = $this->validationRules;
        $this->settings['rules'] = $this->validationRules;
    }

    /**
     * The files of the library and the pictures in Media, as one list with the newest first. A copy of a picture in
     * Media is left out while the picture itself is there, unless the field holds the copy.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Override]
    public function getFiles(int $page = 0, bool $excludeSelected = false): array
    {
        $files = resolve(CuratorMediaListContext::class)->during(fn (): array => $this->pageOfFiles(max(1, $page)));

        $this->getSubDirectories();
        $this->getBreadcrumbs();

        return $files;
    }

    #[Override]
    public function loadMoreFiles(): void
    {
        parent::loadMoreFiles();

        // A file that was added since the last page moves the rest down by one.
        $this->files = array_values(collect($this->files ?? [])->unique('id')->all());
    }

    #[Override]
    public function updatedSearch(): void
    {
        $this->files = $this->getFiles();
    }

    #[Override]
    public function editItemAction(): Action
    {
        return parent::editItemAction()->hidden($this->isInMedia(...));
    }

    #[Override]
    public function destroyItemAction(): Action
    {
        return parent::destroyItemAction()->hidden($this->isInMedia(...));
    }

    #[Override]
    public function downloadItemAction(): Action
    {
        return parent::downloadItemAction()->hidden($this->isInMedia(...));
    }

    #[Override]
    public function insertMediaAction(): Action
    {
        return parent::insertMediaAction()->color('primary')->label(__('capell-media-library::package.window.use'));
    }

    #[Override]
    public function render(): View
    {
        return view('capell-media-library::livewire.picture-window', ['canUpload' => $this->canUpload()]);
    }

    /**
     * The base action creates the files through a self:: call, so the alt text is applied around it:
     * read before the upload clears the form, then written to the images it added.
     */
    #[Override]
    public function addFilesAction(bool $insertAfter = false): Action
    {
        $alt = '';
        $existingIds = [];

        return parent::addFilesAction($insertAfter)
            ->before(function () use (&$alt, &$existingIds): void {
                $alt = mb_substr(trim((string) ($this->panelData['alt'] ?? '')), 0, 255);
                $existingIds = array_map(intval(...), array_column($this->files ?? [], 'id'));
            })
            ->after(function () use (&$alt, &$existingIds): void {
                if ($alt !== '') {
                    $this->applyAltToNewImages($alt, $existingIds);
                }
            });
    }

    /**
     * The chosen files are looked up under the same site rule as the list. A file the field already held is still
     * passed back by number alone, and the picker decides whether to keep it.
     */
    #[Override]
    protected function dispatchInsertMedia(): void
    {
        if (! $this->copyChosenPictures()) {
            return;
        }

        resolve(CuratorMediaListContext::class)->during(fn () => parent::dispatchInsertMedia());
    }

    /** The actions on one file are for files of the library. A picture in Media is changed there. */
    #[Override]
    protected function resolveAuthorizedMedia(array $arguments, string $ability): ?BaseCuratorMedia
    {
        return $this->isInMedia($arguments) ? null : parent::resolveAuthorizedMedia($arguments, $ability);
    }

    /** @param  array<string, mixed>  $arguments */
    private function isInMedia(array $arguments): bool
    {
        return MediaPicture::isKey(data_get($arguments, 'item.id'));
    }

    /**
     * Puts the library's copy in the place of each chosen picture of Media. The browser sends only which one it is, and
     * it is looked up again among those the person is offered. False, and a word about it, when one cannot be used.
     */
    private function copyChosenPictures(): bool
    {
        $chosen = array_values(array_filter($this->selected, is_array(...)));

        if (! $this->isMultiple) {
            $chosen = array_slice($chosen, 0, 1);
        }

        foreach ($chosen as $position => $item) {
            $key = $item['id'] ?? null;

            if (! is_string($key) || ! MediaPicture::isKey($key)) {
                continue;
            }

            $picture = MediaPicture::offered($this->acceptedPictures())->whereKey(MediaPicture::numberFrom($key) ?? 0)->first();

            if (! $picture instanceof Media) {
                $this->sayNotAdded(__('capell-media-library::package.window.no_longer_there'));

                return false;
            }

            try {
                $copy = CopyMediaPictureAction::run($picture, $this->diskName, $this->topDirectory(), $this->visibility);
            } catch (Throwable $throwable) {
                report($throwable);
                $this->sayNotAdded(__('capell-media-library::package.window.not_added_help'));

                return false;
            }

            $chosen[$position] = ['id' => $copy->id];
        }

        $this->selected = $chosen;

        return true;
    }

    private function sayNotAdded(string $help): void
    {
        Notification::make()->danger()->title(__('capell-media-library::package.window.not_added'))->body($help)->send();
    }

    /** @return array<array-key, mixed> */
    private function acceptedPictures(): array
    {
        return $this->showAll ? [] : $this->acceptedFileTypes;
    }

    private function topDirectory(): ?string
    {
        $directory = $this->settings['directory'] ?? null;

        return MediaScope::normalizeDirectory(is_string($directory) ? $directory : null);
    }

    /** @return array<int, array<string, mixed>> */
    private function pageOfFiles(int $page): array
    {
        $terms = $this->getSearchTerms();
        $library = $this->libraryFiles($terms);
        $media = $this->picturesInMedia($terms);

        $this->mediaCount = $library->count() + ($media?->count() ?? 0);
        $this->lastPage = max(1, (int) ceil($this->mediaCount / $this->defaultLimit));
        $this->currentPage = min($page, $this->lastPage);

        // Each list gives as many as this page needs from the top; the page is cut from the two together.
        $direction = $this->defaultSort === 'asc' ? 'asc' : 'desc';
        $needed = $this->currentPage * $this->defaultLimit;
        $files = [];
        $pictures = [];

        foreach ($library->orderBy('created_at', $direction)->orderBy('id', $direction)->limit($needed)->get(['id', 'created_at']) as $file) {
            $files[] = ['key' => (string) $file->id, 'at' => (int) $file->created_at->getTimestamp()];
        }

        if ($media instanceof Builder) {
            foreach ($media->orderBy('id', $direction)->limit($needed)->get(['id', 'created_at']) as $picture) {
                $pictures[] = ['key' => MediaPicture::keyFor($picture), 'at' => (int) $picture->created_at?->getTimestamp()];
            }
        }

        $keys = array_slice($this->inOrder($files, $pictures, $direction), $needed - $this->defaultLimit, $this->defaultLimit);

        $files = CuratorMedia::query()->whereKey(array_filter($keys, static fn (string $key): bool => ! MediaPicture::isKey($key)))->get()
            ->mapWithKeys(static fn (CuratorMedia $file): array => [(string) $file->id => $file->toArray()]);
        $pictures = Media::query()->with(MediaPicture::relations())->whereKey(array_filter(array_map(MediaPicture::numberFrom(...), $keys)))->get()
            ->mapWithKeys(static fn (Media $picture): array => [MediaPicture::keyFor($picture) => MediaPicture::listed($picture)]);

        return array_values(array_filter(array_map(static fn (string $key): ?array => $files->get($key) ?? $pictures->get($key), $keys)));
    }

    /**
     * @param  list<array{key: string, at: int}>  $files
     * @param  list<array{key: string, at: int}>  $pictures
     * @return list<string>
     */
    private function inOrder(array $files, array $pictures, string $direction): array
    {
        $keys = [];

        while ($files !== [] && $pictures !== []) {
            $fileFirst = $direction === 'asc' ? $files[0]['at'] <= $pictures[0]['at'] : $files[0]['at'] >= $pictures[0]['at'];
            $keys[] = $fileFirst ? array_shift($files)['key'] : array_shift($pictures)['key'];
        }

        return [...$keys, ...array_column($files, 'key'), ...array_column($pictures, 'key')];
    }

    /**
     * @param  array<int, string>  $terms
     * @return Builder<BaseCuratorMedia>
     */
    private function libraryFiles(array $terms): Builder
    {
        $query = $this->getMediaScope()->query();

        foreach ($terms as $term) {
            $query->where(static function (Builder $match) use ($term): void {
                foreach (self::SEARCH_COLUMNS as $column) {
                    MediaPicture::orLike($match, $column, $term);
                }
            });
        }

        if ($terms === []) {
            $query->where(fn (Builder $folder): Builder => filled($this->directory)
                ? MediaScope::whereWithinDirectory($folder, $this->directory)
                : $folder->whereNull('directory'));
        }

        if (CuratorMediaSiteListConstraint::knowsOrigins()) {
            $query->where(fn (Builder $copies): Builder => $copies
                ->whereNull(CuratorMedia::ORIGIN)
                ->orWhereIn('id', $this->heldNumbers())
                ->orWhereNotIn(CuratorMedia::ORIGIN, MediaPicture::offered($this->acceptedPictures())->select('id')));
        }

        return $query;
    }

    /**
     * Null inside a folder of the library: Media has no folders, so its pictures stand at the top.
     *
     * @param  array<int, string>  $terms
     * @return Builder<Media>|null
     */
    private function picturesInMedia(array $terms): ?Builder
    {
        if ($terms === [] && $this->directory !== $this->topDirectory()) {
            return null;
        }

        $pictures = MediaPicture::offered($this->acceptedPictures());
        MediaPicture::search($pictures, $terms);
        $held = $this->heldNumbers();

        return $held === [] || ! CuratorMediaSiteListConstraint::knowsOrigins() ? $pictures : $pictures->whereNotIn(
            'id',
            CuratorMedia::query()->whereKey($held)->whereNotNull(CuratorMedia::ORIGIN)->pluck(CuratorMedia::ORIGIN)->all(),
        );
    }

    /** @return list<string> the library files the field holds, as the server passed them */
    private function heldNumbers(): array
    {
        return array_values(array_filter(MediaScope::extractIds($this->settings['selected'] ?? []), ctype_digit(...)));
    }

    /** @param list<int> $existingIds */
    private function applyAltToNewImages(string $alt, array $existingIds): void
    {
        $newImageIds = CuratorMedia::query()
            ->whereKey(array_values(array_diff(array_map(intval(...), array_column($this->files ?? [], 'id')), $existingIds)))
            ->where('type', 'like', 'image/%')
            ->pluck('id')
            ->map(fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)
            ->all();

        if ($newImageIds === []) {
            return;
        }

        CuratorMedia::query()->whereKey($newImageIds)->get()->each(fn (CuratorMedia $item): bool => $item->update(['alt' => $alt]));

        $withAlt = fn (array $item): array => is_numeric($item['id'] ?? null) && in_array((int) $item['id'], $newImageIds, true) ? [...$item, 'alt' => $alt] : $item;
        $this->files = array_map($withAlt, $this->files ?? []);
        $this->selected = array_map($withAlt, $this->selected);
    }
}
