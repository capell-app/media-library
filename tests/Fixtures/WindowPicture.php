<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Tests\Fixtures;

use Capell\Core\Models\Media;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** A picture that Media holds for a record, with a real file on its disk. */
final class WindowPicture
{
    /** @param  array<string, mixed>  $values */
    public static function of(Model $owner, string $name, array $values = [], int $width = 40): Media
    {
        $picture = Media::factory()->model($owner)->createOne([
            'name' => $name, 'file_name' => $name . '.jpg', 'collection_name' => 'uploads', ...$values,
        ]);

        self::write($picture, $width);

        return $picture;
    }

    public static function write(Media $picture, int $width = 40): void
    {
        Storage::disk($picture->disk)->put(
            $picture->getPathRelativeToRoot(),
            (string) UploadedFile::fake()->image('picture.jpg', $width, 30)->getContent(),
        );
    }
}
