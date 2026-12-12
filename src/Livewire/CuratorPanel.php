<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Livewire;

use Awcodes\Curator\Components\Modals\CuratorPanel as BaseCuratorPanel;
use Awcodes\Curator\Facades\Curator;
use Capell\MediaLibrary\Filament\Components\CuratorUploader;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\CuratorMediaListContext;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Override;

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
     * @return array<int, array<string, mixed>>
     */
    #[Override]
    public function getFiles(int $page = 0, bool $excludeSelected = false): array
    {
        return resolve(CuratorMediaListContext::class)->during(fn (): array => parent::getFiles($page, $excludeSelected));
    }

    #[Override]
    public function updatedSearch(): void
    {
        resolve(CuratorMediaListContext::class)->during(fn () => parent::updatedSearch());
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
