<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Tests\Fixtures;

use Awcodes\Curator\Components\Forms\RichEditor\CuratorFileAttachmentProvider;
use Capell\Admin\Filament\Components\Forms\Editor\RichEditor;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * A text box whose photos go to the media library, as a site sets it up with Curator's own provider.
 *
 * @property Schema $form
 */
final class PageTextForm extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    /** @var array<string, mixed> */
    public array $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        $library = CuratorFileAttachmentProvider::make();

        return $schema->statePath('data')->components([
            RichEditor::make('content')
                ->saveUploadedFileAttachmentUsing(static fn (TemporaryUploadedFile $file): mixed => $library->saveUploadedFileAttachment($file))
                ->getFileAttachmentUrlUsing(static fn (mixed $file): ?string => $library->getFileAttachmentUrl($file)),
        ]);
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): string
    {
        return '<div>{{ $this->form }}<x-filament-actions::modals /></div>';
    }
}
