<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Support;

use Capell\MediaLibrary\Actions\RestrictMediaWriteAction;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Override;
use RuntimeException;

/** Carries the field's visibility into Curator's non-SVG storage call. */
final class VisibilityAwareTemporaryUpload extends TemporaryUploadedFile
{
    private const int LONGEST_NAME = 100;

    public function __construct(TemporaryUploadedFile $file, private readonly string $visibility)
    {
        $disk = $file->disk;
        throw_unless(is_string($disk), RuntimeException::class);
        parent::__construct($file->getFilename(), $disk);
    }

    /** The person's own name for the file, fit for an address; empty when nothing of it can be kept. */
    public function cleanName(): string
    {
        return trim(Str::limit(Str::slug(pathinfo(parent::getClientOriginalName(), PATHINFO_FILENAME)), self::LONGEST_NAME, ''), '-');
    }

    /** A very long name is cut, so that the address fits in its column. */
    #[Override]
    public function getClientOriginalName(): string
    {
        $name = parent::getClientOriginalName();

        return strlen($name) <= self::LONGEST_NAME ? $name : $this->cleanName() . '.' . pathinfo($name, PATHINFO_EXTENSION);
    }

    /**
     * @param  string  $path
     * @param  string|null  $name
     * @param  array<string, mixed>|string  $options
     */
    #[Override]
    public function storeAs($path, $name = null, $options = []): string|false
    {
        // The field visibility is a fallback: an explicit option from a host
        // save callback wins.
        $options = [
            'visibility' => $this->visibility,
            ...$this->parseOptions($options),
        ];
        $disk = $options['disk'] ?? config('filesystems.default');
        throw_unless(is_string($disk), RuntimeException::class);
        $target = trim($path . '/' . $name, '/');
        if ($options['visibility'] === 'private' && Storage::disk($disk)->exists($target)) {
            throw_unless(Storage::disk($disk)->setVisibility($target, 'private'), RuntimeException::class);
        }

        return (new RestrictMediaWriteAction)->handle(fn (): string|false => parent::storeAs($path, $name, $options));
    }
}
