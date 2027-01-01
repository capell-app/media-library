<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Models;

use Awcodes\Curator\Facades\Curator;
use Awcodes\Curator\Glide\GlideBuilder;
use Awcodes\Curator\Models\Media as BaseCuratorMedia;
use Awcodes\Curator\Providers\GlideUrlProvider;
use Capell\Core\Contracts\Media\MediaContract;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\MediaLibrary\Actions\RestrictMediaWriteAction;
use Capell\MediaLibrary\Actions\SanitizeSvgUploadAction;
use Capell\MediaLibrary\Jobs\CalculateMediaChecksumJob;
use Capell\MediaLibrary\Listeners\FollowRemovalAndReturn;
use Capell\MediaLibrary\Support\CuratorMediaReview;
use Capell\MediaLibrary\Support\CuratorMediaSiteListScope;
use Capell\MediaLibrary\Support\MediaUsageReferenceChecker;
use Capell\MediaLibrary\Support\SvgContentDetector;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Override;
use RuntimeException;
use Throwable;

/**
 * Curator's Media model, extended to satisfy Capell's backend-agnostic
 * MediaContract. Subclasses Awcodes\Curator\Models\Media so Curator-native
 * features (picker, library, glide) continue to work untouched.
 *
 * Curator exposes Glide-backed thumbnail, medium, and large URLs rather than
 * Spatie conversion files. The contract methods map those existing URLs into
 * conversion/srcset semantics without changing Curator storage.
 */
final class CuratorMedia extends BaseCuratorMedia implements MediaContract
{
    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    use SoftDeletes;

    /** The number of the picture in Media that this is a copy of. */
    public const string ORIGIN = 'capell_media_id';

    /** The site of that picture, for the day it is gone from Media. */
    public const string ORIGIN_SITE = 'capell_media_site_id';

    /** What the file in Media held when it was copied. */
    public const string ORIGIN_CHECKSUM = 'capell_media_checksum';

    private const string REMOVED_IN_USE = 'capell_removed_in_use_at';

    /** @var list<string> */
    protected $hidden = [self::ORIGIN, self::ORIGIN_SITE, self::ORIGIN_CHECKSUM];

    private ?string $heldCurations = null;

    #[Override]
    public function delete(): ?bool
    {
        try {
            return parent::delete();
        } finally {
            $this->putBackCapellCurations();
        }
    }

    /** Somebody removed it while it was in use, so it goes for good although content still names it. */
    public function wasRemovedInUse(): bool
    {
        return ($this->getAttributes()[self::REMOVED_IN_USE] ?? null) !== null;
    }

    public function rememberRemovalInUse(): void
    {
        /** @var Collection<int, self> $removed */
        $removed = collect([$this]);

        if (! resolve(RuntimeSchemaState::class)->hasColumn($this->getTable(), self::REMOVED_IN_USE)
            || resolve(MediaUsageReferenceChecker::class)->referencedMediaIds($removed) === []) {
            return;
        }

        self::onlyTrashed()->whereKey($this->getKey())->toBase()->update([self::REMOVED_IN_USE => now()]);
        $this->setAttribute(self::REMOVED_IN_USE, now());
        $this->syncOriginalAttribute(self::REMOVED_IN_USE);
    }

    public function getUrl(string $conversion = ''): string
    {
        if ($this->isPrivateMedia()) {
            return $this->temporaryPrivateUrl();
        }

        $conversionUrl = match ($conversion) {
            'thumb', 'thumbnail' => $this->croppedUrl(200) ?? $this->thumbnail_url,
            'medium' => $this->croppedUrl(640) ?? $this->medium_url,
            'large' => $this->large_url,
            default => null,
        };

        if (is_string($conversionUrl) && $conversionUrl !== '') {
            return $conversionUrl;
        }

        // `url` is an Eloquent accessor on BaseCuratorMedia; reading
        // $this->url triggers it and returns a storage-resolved URL.
        return (string) $this->url;
    }

    public function getFullUrl(string $conversion = ''): string
    {
        $url = $this->getUrl($conversion);

        // Sized pictures have an address within the site, and a share card or structured data needs a whole one.
        return $url === '' ? '' : url($url);
    }

    /**
     * @param  array<int, string>  $conversions
     */
    public function getAvailableFullUrl(array $conversions): string
    {
        foreach ($conversions as $conversion) {
            if ($this->hasConversion($conversion)) {
                return $this->getFullUrl($conversion);
            }
        }

        return $this->getFullUrl();
    }

    public function getSrcset(): string
    {
        if ($this->isPrivateMedia()) {
            return '';
        }

        $responsiveImages = $this->metadataArray('responsive_images');

        foreach ($responsiveImages as $responsiveImage) {
            if (! is_array($responsiveImage)) {
                continue;
            }

            if (! is_string($responsiveImage['srcset'] ?? null)) {
                continue;
            }

            $srcset = trim($responsiveImage['srcset']);

            if ($srcset !== '' && $this->isPublicSafeSrcset($srcset)) {
                return $srcset;
            }
        }

        if (! str_starts_with($this->type, 'image/')) {
            return '';
        }

        $candidates = [
            ['conversion' => 'thumbnail', 'width' => 200],
            ['conversion' => 'medium', 'width' => 640],
            ['conversion' => 'large', 'width' => 1024],
        ];

        $srcset = collect($candidates)
            ->filter(fn (array $candidate): bool => $this->hasConversion($candidate['conversion']))
            ->map(fn (array $candidate): string => sprintf(
                '%s %dw',
                $this->getUrl($candidate['conversion']),
                $candidate['width'],
            ))
            ->values()
            ->all();

        return implode(', ', $srcset);
    }

    public function hasResponsiveImages(): bool
    {
        return $this->getSrcset() !== '';
    }

    public function hasConversion(string $conversion): bool
    {
        if (! str_starts_with($this->type, 'image/')) {
            return false;
        }

        if (in_array($conversion, ['thumb', 'thumbnail', 'medium', 'large'], true)) {
            return true;
        }

        $generatedConversions = $this->metadataArray('generated_conversions');

        return (bool) ($generatedConversions[$conversion] ?? false);
    }

    public function getName(): string
    {
        $name = $this->name ?? null;

        if ($name !== null && $name !== '') {
            return $name;
        }

        $prettyName = $this->pretty_name ?? null;

        return $prettyName ?? '';
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getMimeType(): string
    {
        return $this->type;
    }

    public function getWidth(): int
    {
        return (int) ($this->width ?? 0);
    }

    public function getHeight(): int
    {
        return (int) ($this->height ?? 0);
    }

    public function getCustomProperty(string $key, mixed $default = null): mixed
    {
        return match ($key) {
            'alt' => $this->alt ?? $default,
            'title' => $this->title ?? $default,
            'description' => $this->description ?? $default,
            'caption' => $this->caption ?? $default,
            'width' => $this->width ?? $default,
            'height' => $this->height ?? $default,
            'focal' => $this->getFocalPoint(),
            default => $default,
        };
    }

    /**
     * @return array{x: int, y: int}
     */
    public function getFocalPoint(): array
    {
        $focalPoint = $this->capellCuration('capell_focal');

        return [
            'x' => $this->normalizePercentage(data_get($focalPoint, 'x', 50)),
            'y' => $this->normalizePercentage(data_get($focalPoint, 'y', 50)),
        ];
    }

    public function setFocalPoint(int $x, int $y): self
    {
        $this->upsertCapellCuration('capell_focal', [
            'x' => $this->normalizePercentage($x),
            'y' => $this->normalizePercentage($y),
        ]);

        return $this;
    }

    /**
     * @return array<string, array{focal: array{x: int, y: int}, updated_at: string|null}>
     */
    public function getCropPresets(): array
    {
        return collect($this->curationsArray())
            ->mapWithKeys(function (mixed $entry): array {
                $curation = $this->curationPayload($entry);
                $key = $curation['key'] ?? null;

                if (! is_string($key) || $key === '' || $key === 'capell_focal') {
                    return [];
                }

                $focal = is_array($curation['focal'] ?? null) ? $curation['focal'] : $curation;

                return [
                    $key => [
                        'focal' => [
                            'x' => $this->normalizePercentage(data_get($focal, 'x', data_get($this->getFocalPoint(), 'x'))),
                            'y' => $this->normalizePercentage(data_get($focal, 'y', data_get($this->getFocalPoint(), 'y'))),
                        ],
                        'updated_at' => is_string($curation['updated_at'] ?? null) ? $curation['updated_at'] : null,
                    ],
                ];
            })
            ->all();
    }

    /**
     * @param  list<string>  $presetNames
     */
    public function setCropPresets(array $presetNames): self
    {
        $focalPoint = $this->getFocalPoint();
        $timestamp = now()->toISOString();

        $curations = collect($this->curationsArray())
            ->reject(function (mixed $entry): bool {
                $key = $this->curationPayload($entry)['key'] ?? null;

                return is_string($key) && $key !== 'capell_focal';
            })
            ->values()
            ->all();

        foreach (array_values(array_unique($presetNames)) as $presetName) {
            if (! is_string($presetName)) {
                continue;
            }

            if (trim($presetName) === '') {
                continue;
            }

            $curations[] = [
                'curation' => [
                    'key' => trim($presetName),
                    'focal' => $focalPoint,
                    'updated_at' => $timestamp,
                ],
            ];
        }

        $this->curations = $curations === [] ? null : json_encode($curations, JSON_THROW_ON_ERROR);

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getCropPresetNames(): array
    {
        return array_keys($this->getCropPresets());
    }

    /**
     * @return array{x: int, y: int}
     */
    public function getFocalPointForConversion(string $conversion): array
    {
        $crop = $this->getCropPresets()[$conversion]['focal'] ?? null;

        if (is_array($crop)) {
            return [
                'x' => $this->normalizePercentage($crop['x']),
                'y' => $this->normalizePercentage($crop['y']),
            ];
        }

        return $this->getFocalPoint();
    }

    /**
     * Sanitize SVG blobs on the interactive upload path.
     *
     * Curator's modal Uploader stores the raw uploaded file to disk and then
     * creates this media row directly (bypassing the InteractsWithCuratorMedia
     * trait). To harden interactive admin uploads we re-read the stored bytes
     * after the row is created, and if they are an SVG (sniffed from content,
     * never from the client-supplied type/extension) we rewrite the stored
     * file with the sanitized markup. A failed sanitize removes the unsafe
     * blob so a dangerous SVG is never left served.
     */
    #[Override]
    protected static function booted(): void
    {
        self::addGlobalScope(new CuratorMediaSiteListScope);

        // Pictures on live pages follow the same review as the page, whichever screen or code writes them.
        self::updating(CuratorMediaReview::refuseUnreviewedChange(...));
        self::deleting(CuratorMediaReview::refuseUnreviewedChange(...));
        self::restoring(CuratorMediaReview::refuseUnreviewedChange(...));

        self::deleted([FollowRemovalAndReturn::class, 'deleted']);
        self::restoring(static function (self $media): void {
            if ($media->wasRemovedInUse()) {
                $media->setAttribute(self::REMOVED_IN_USE, null);
            }
        });
        self::restored([FollowRemovalAndReturn::class, 'restored']);
        self::updated([FollowRemovalAndReturn::class, 'updated']);

        // A copy that gets a file of its own follows the picture in Media no longer. This has to come before Curator swaps the file.
        self::updating(static function (self $media): void {
            $values = $media->getAttributes();
            $file = $values['file'] ?? null;

            if ((is_object($file) || (is_array($file) && $file !== [])) && ($values[self::ORIGIN] ?? null) !== null) {
                $media->setAttribute(self::ORIGIN_CHECKSUM, null);
            }
        });

        // Curator's own observer moves or deletes the file first, so an error in it leaves live pages without theirs.
        self::updating(static function (self $media): void {
            if ($media->isDirty('name')) {
                $media->holdCapellCurations(null);
            }
        });
        self::deleting(static fn (self $media) => $media->holdCapellCurations($media->curationsArray()));
        // Laravel adds Curator's observer once the model has booted; this comes after it. See delete() for the other.
        self::whenBooted(static function (): void {
            self::updating(static fn (self $media) => $media->putBackCapellCurations());
        });

        self::created(static function (self $media): void {
            $media->sanitizeStoredSvgInPlace();
            $mediaKey = $media->getKey();

            if (is_int($mediaKey) || is_string($mediaKey)) {
                dispatch(new CalculateMediaChecksumJob($mediaKey))->afterCommit();
            }
        });
    }

    /**
     * The focal point and crop choices are stored as text, because Curator drops entries without a file when it saves
     * a list. It also walks the list when it renames or removes a picture, and stops with an error at a text. For that
     * moment it gets something it can read.
     *
     * @param  array<int, mixed>|null  $forCurator
     */
    private function holdCapellCurations(?array $forCurator): void
    {
        $stored = $this->attributes['curations'] ?? null;

        if (is_string($stored) && is_string($this->getAttribute('curations'))) {
            $this->heldCurations = $stored;
            $this->setAttribute('curations', $forCurator);
        }
    }

    private function putBackCapellCurations(): void
    {
        if ($this->heldCurations !== null) {
            $this->attributes['curations'] = $this->heldCurations;
            $this->heldCurations = null;
        }
    }

    /**
     * Re-read this row's stored blob and, when any signal marks it as an SVG
     * (declared type or extension, sniffed type, or an svg element anywhere
     * in the bytes), overwrite it with sanitised markup. If sanitization fails the blob is
     * deleted so an unsafe SVG can never be served.
     */
    private function sanitizeStoredSvgInPlace(): void
    {
        $disk = $this->getAttribute('disk');
        $path = $this->getAttribute('path');

        if (! is_string($disk) || $disk === '' || ! is_string($path) || $path === '') {
            return;
        }

        try {
            $storageDisk = Storage::disk($disk);

            if (! $storageDisk->exists($path)) {
                return;
            }

            $contents = $storageDisk->get($path);

            throw_unless(is_string($contents), RuntimeException::class);

            $declaredType = $this->getAttribute('type');
            $declaredExtension = $this->getAttribute('ext');

            if (! SvgContentDetector::isSvg(
                $contents,
                is_string($declaredType) ? $declaredType : null,
                is_string($declaredExtension) ? $declaredExtension : null,
            )) {
                return;
            }

            $sanitized = SanitizeSvgUploadAction::run($contents);

            $visibility = $this->getAttribute('visibility') === 'private' ? 'private' : 'public';
            if ($visibility === 'private') {
                throw_unless($storageDisk->setVisibility($path, 'private'), RuntimeException::class);
            }

            (new RestrictMediaWriteAction)->handle(
                fn (): bool|string => $storageDisk->put($path, $sanitized, $visibility),
            );
        } catch (Throwable $throwable) {
            // The blob could not be read or safely sanitised; remove it rather
            // than leave a potentially dangerous SVG in place. When even that
            // fails, fail the create so the unsafe row is never committed.
            try {
                $deleted = Storage::disk($disk)->delete($path);
            } catch (Throwable) {
                $deleted = false;
            }

            if (! $deleted) {
                throw new RuntimeException('An SVG upload could not be sanitised or removed.', (int) $throwable->getCode(), previous: $throwable);
            }
        }
    }

    /**
     * A square cut around the point the editor chose. Null when none was chosen or the site cuts its pictures with
     * something other than Curator's own route, so the usual address is right.
     */
    private function croppedUrl(int $size): ?string
    {
        $focalPoint = $this->getFocalPoint();

        if ($focalPoint === ['x' => 50, 'y' => 50] || ! Curator::getUrlProvider() instanceof GlideUrlProvider) {
            return null;
        }

        return GlideBuilder::make()
            ->width($size)
            ->height($size)
            ->format('webp')
            ->fit(sprintf('crop-%d-%d', $focalPoint['x'], $focalPoint['y']))
            ->toUrl($this->path);
    }

    private function isPrivateMedia(): bool
    {
        if ($this->getAttribute('visibility') === 'private') {
            return true;
        }

        $disk = $this->getAttribute('disk');
        $path = $this->getAttribute('path');

        if (! is_string($disk) || $disk === '' || ! is_string($path) || $path === '') {
            return false;
        }

        try {
            return Storage::disk($disk)->getVisibility($path) === 'private';
        } catch (Throwable) {
            return false;
        }
    }

    private function temporaryPrivateUrl(): string
    {
        $disk = $this->getAttribute('disk');
        $path = $this->getAttribute('path');

        if (! is_string($disk) || $disk === '' || ! is_string($path) || $path === '') {
            return '';
        }

        try {
            $storageDisk = Storage::disk($disk);

            if (! $storageDisk->providesTemporaryUrls()) {
                return '';
            }

            return $storageDisk->temporaryUrl($path, now()->addMinutes(5));
        } catch (Throwable) {
            return '';
        }
    }

    private function isPublicSafeSrcset(string $srcset): bool
    {
        return ! $this->containsUnsafePublicMarker($srcset);
    }

    private function containsUnsafePublicMarker(string $value): bool
    {
        $normalizedValue = strtolower($value);

        return array_any($this->unsafePublicOutputMarkers(), fn (string $marker): bool => str_contains($normalizedValue, $marker));
    }

    /**
     * @return list<string>
     */
    private function unsafePublicOutputMarkers(): array
    {
        return [
            '/admin',
            'admin.',
            'capell-app/',
            'capell-frontend-authoring',
            'capell-media-library',
            'data-capell',
            'field_path',
            'filament',
            'frontend-authoring',
            'javascript:',
            'livewire',
            'model_id',
            'permission',
            'signed-editor',
            'wire:',
        ];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function metadataArray(string $attribute): array
    {
        // Not every install has each of these columns, and a strict application throws on reading one that is missing.
        if (! $this->hasAttribute($attribute)) {
            return [];
        }

        $value = $this->getAttribute($attribute);

        if (is_array($value)) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    /**
     * @return array<int, mixed>
     */
    private function curationsArray(): array
    {
        $curations = $this->metadataArray('curations');

        return array_is_list($curations) ? $curations : [];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function curationPayload(mixed $entry): array
    {
        if (! is_array($entry)) {
            return [];
        }

        if (isset($entry['curation']) && is_array($entry['curation'])) {
            return $entry['curation'];
        }

        return $entry;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function capellCuration(string $key): ?array
    {
        foreach ($this->curationsArray() as $entry) {
            $curation = $this->curationPayload($entry);

            if (($curation['key'] ?? null) === $key) {
                return $curation;
            }
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function upsertCapellCuration(string $key, array $payload): void
    {
        $curations = $this->curationsArray();
        $updated = false;

        foreach ($curations as $index => $entry) {
            $curation = $this->curationPayload($entry);

            if (($curation['key'] ?? null) !== $key) {
                continue;
            }

            $curations[$index] = ['curation' => ['key' => $key, ...$payload]];
            $updated = true;
        }

        if (! $updated) {
            $curations[] = ['curation' => ['key' => $key, ...$payload]];
        }

        $this->curations = json_encode($curations, JSON_THROW_ON_ERROR);
    }

    private function normalizePercentage(mixed $value): int
    {
        if (! is_numeric($value)) {
            return 50;
        }

        return max(0, min(100, (int) round((float) $value)));
    }
}
