<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Filament\Components;

use Awcodes\Curator\Components\Forms\Uploader;
use Capell\MediaLibrary\Actions\RestrictMediaWriteAction;
use Capell\MediaLibrary\Support\FileNameTurn;
use Capell\MediaLibrary\Support\VisibilityAwareTemporaryUpload;
use Closure;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use ReflectionProperty;

/** Scopes visibility handling to uploaders constructed by the package. */
final class CuratorUploader
{
    /**
     * @template T
     *
     * @param  Closure(): T  $during
     * @return T
     */
    public static function during(Closure $during): mixed
    {
        return Uploader::configureUsing(
            static function (Uploader $uploader): void {
                // Curator exposes the setter but no getter for its save callback.
                // Run after Filament configuration so host callbacks remain intact.
                $save = new ReflectionProperty($uploader, 'saveUploadedFileUsing')->getValue($uploader);
                if (! $save instanceof Closure) {
                    return;
                }

                $uploader->saveUploadedFileUsing(static function (TemporaryUploadedFile $file) use ($uploader, $save): mixed {
                    $upload = new VisibilityAwareTemporaryUpload($file, $uploader->getVisibility());

                    // Curator would give the file a random name. It keeps two files of one name apart.
                    $uploader->preserveFilenames($upload->cleanName() !== '');

                    $write = static fn (): mixed => (new RestrictMediaWriteAction)->handle(static fn (): mixed => $uploader->evaluate($save, ['file' => $upload]));

                    // A random name meets no other.
                    return $upload->cleanName() === '' ? $write() : FileNameTurn::during($upload->cleanName(), $write);
                });
            },
            during: $during,
            isImportant: true,
        );
    }
}
