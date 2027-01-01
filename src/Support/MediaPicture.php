<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Support;

use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Media\LocalizedMediaMetadata;
use Capell\Core\Support\Media\VisitorMedia;
use Capell\Core\Support\Permissions\SiteAccess;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Gate;

/**
 * The pictures of the Media screen that the window to choose a file also offers: those the signed-in person sees there,
 * and that a visitor may be shown. They go by `media:12` in the window, because both tables number their rows from 1.
 */
final class MediaPicture
{
    private const string KEY = 'media:';

    public static function keyFor(Media $picture): string
    {
        return self::KEY . $picture->id;
    }

    /** The number in Media that a key from the browser names, or null when it names a file of the library. */
    public static function numberFrom(string $key): ?int
    {
        $number = str_starts_with($key, self::KEY) ? substr($key, strlen(self::KEY)) : '';

        return $number !== '' && strlen($number) < 19 && ctype_digit($number) ? (int) $number : null;
    }

    public static function isKey(mixed $key): bool
    {
        return is_string($key) && str_starts_with($key, self::KEY);
    }

    /**
     * @param  array<array-key, mixed>  $acceptedTypes  as the field takes them; none means every kind of picture
     * @return Builder<Media>
     */
    public static function offered(array $acceptedTypes = []): Builder
    {
        $query = SiteAccess::current()->query(Media::class);

        // Without the columns that say whose a copy is, a copy would be open to every site.
        if (! CuratorMediaSiteListConstraint::knowsOrigins() || ! Gate::allows('viewAny', Media::class)) {
            $query->whereRaw('1 = 0');

            return $query;
        }

        $disks = self::publicDisks();

        $query->whereIn($query->qualifyColumn('disk'), $disks)
            ->where(static fn (Builder $sizes): Builder => $sizes
                ->whereNull($sizes->qualifyColumn('conversions_disk'))
                ->orWhereIn($sizes->qualifyColumn('conversions_disk'), ['', ...$disks]));

        return self::onlyPictures($query, $acceptedTypes);
    }

    /**
     * @param  Builder<Media>  $query
     * @param  array<int, string>  $terms  each has to match, with `~` before a wildcard of LIKE
     */
    public static function search(Builder $query, array $terms): void
    {
        foreach ($terms as $term) {
            $query->where(static function (Builder $match) use ($term): void {
                foreach (['name', 'file_name'] as $column) {
                    self::orLike($match, $match->qualifyColumn($column), $term);
                }

                $match->orWhereHas('translations', static fn (Builder $words): Builder => $words->where(static function (Builder $text) use ($term): void {
                    foreach (['title', 'meta->alt', 'meta->caption'] as $column) {
                        self::orLike($text, $text->qualifyColumn($column), $term);
                    }
                }));
            });
        }
    }

    /**
     * What the window shows for a picture, in the same form as a file of the library.
     *
     * @return array<string, mixed>
     */
    public static function listed(Media $picture): array
    {
        $address = $picture->getUrl();
        $words = self::words($picture);

        return [
            'id' => self::keyFor($picture),
            'url' => $address,
            'thumbnail_url' => $picture->hasGeneratedConversion('thumbnail') ? $picture->getUrl('thumbnail') : $address,
            'name' => $picture->name,
            'pretty_name' => $picture->name,
            'alt' => $words->alt,
            'type' => $picture->getMimeType(),
            'ext' => strtolower(pathinfo($picture->file_name, PATHINFO_EXTENSION)),
            'width' => $picture->getWidth(),
            'height' => $picture->getHeight(),
        ];
    }

    /** The words in the main language of the picture's site, or in the default language when it has none there. */
    public static function words(Media $picture): LocalizedMediaMetadata
    {
        $language = self::owner($picture)?->language_id;
        $words = $language === null ? null : $picture->localizedMetadata($language);

        return $words instanceof LocalizedMediaMetadata && ($words->decorative || $words->alt !== null || $words->caption !== null)
            ? $words
            : $picture->localizedMetadata();
    }

    /** The site a picture belongs to, or null for one that no single site owns. */
    public static function owner(Media $picture): ?Site
    {
        $owner = $picture->model;
        $owner = $owner instanceof Translation ? $owner->translatable : $owner;

        if ($owner instanceof Site) {
            return $owner;
        }

        $site = $owner instanceof Model && $owner->isRelation('site') ? $owner->getRelationValue('site') : null;

        return $site instanceof Site ? $site : null;
    }

    /** @return array<array-key, string|Closure(MorphTo<Model, Model>): MorphTo<Model, Model>> what a list needs, so that it asks once for all its pictures */
    public static function relations(): array
    {
        return [
            'translations.language',
            'model' => static fn (MorphTo $owner): MorphTo => $owner->morphWith([Translation::class => ['translatable']]),
        ];
    }

    /**
     * @param  Builder<covariant Model>  $query
     * @param  string  $term  with `~` before a wildcard of LIKE
     */
    public static function orLike(Builder $query, string $column, string $term): void
    {
        $wrapped = $query->getQuery()->getGrammar()->wrap($column);

        new SqlFragment(sprintf("lower(%s) like ? escape '~'", $wrapped), ['%' . mb_strtolower($term) . '%'])->applyWhere($query->getQuery(), 'or');
    }

    /** @return list<string> */
    private static function publicDisks(): array
    {
        $disks = config('filesystems.disks');
        $names = array_map(strval(...), array_keys(is_array($disks) ? $disks : []));

        // One rule says what a visitor may be shown; it is asked about a file on each disk.
        return array_values(array_filter(
            $names,
            static fn (string $disk): bool => VisitorMedia::mayBeShown((new Media)->forceFill(['disk' => $disk])),
        ));
    }

    /**
     * @param  Builder<Media>  $query
     * @param  array<array-key, mixed>  $acceptedTypes
     * @return Builder<Media>
     */
    private static function onlyPictures(Builder $query, array $acceptedTypes): Builder
    {
        $column = $query->qualifyColumn('mime_type');
        $types = array_map(static fn (string $type): string => strtolower(trim($type)), array_filter($acceptedTypes, is_string(...)));

        if ($types !== [] && array_intersect($types, ['image/*', '*/*', '*']) === []) {
            return $query->whereIn($column, array_values(array_filter($types, static fn (string $type): bool => str_starts_with($type, 'image/'))));
        }

        return $query->where($column, 'like', 'image/%');
    }
}
