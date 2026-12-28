<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Actions;

use Capell\Core\Actions\Install\RunArtisanCommandAction;
use Capell\Core\Contracts\PackageLifecycleAction;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\PackageData;
use Capell\Core\Support\Install\NullProgressReporter;
use Capell\MediaLibrary\Models\CuratorMedia;
use Capell\MediaLibrary\Support\PictureToken;
use Dotenv\Dotenv;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Gives a new site a picture token of its own. Where that cannot be written, the site goes on with the one that
 * PictureToken derives, so the installation never stops for it.
 */
final class InstallMediaLibraryPackageAction implements PackageLifecycleAction
{
    use AsFake;
    use AsObject;

    public function handle(PackageData $package, array $arguments = [], ?ProgressReporter $reporter = null): void
    {
        $environment = app()->environmentFilePath();

        // A cached configuration would not read the new token until the next deployment, and then change every address.
        if (PictureToken::isChosen() || app()->configurationIsCached() || ! is_file($environment) || ! is_writable($environment)) {
            return;
        }

        try {
            // A worker that started before the file got its token does not know it, and the command would replace it.
            // A site that holds pictures has signed their addresses, and a first token would change every one of them.
            if (blank($this->tokenIn($environment)) && ! $this->holdsPictures()) {
                RunArtisanCommandAction::run('curator:token', [], $reporter ?? new NullProgressReporter);
            }

            config()->set('curator.glide_token', $this->tokenIn($environment));
        } catch (Throwable $exception) {
            // A file that says it can be written and then refuses, or one that cannot be read: the site goes on.
            report($exception);
        }

        PictureToken::ensure();
    }

    /** Counted over every site, and with the pictures in the bin, which can come back. */
    private function holdsPictures(): bool
    {
        return CuratorMedia::query()->withoutGlobalScopes()->exists();
    }

    private function tokenIn(string $environment): ?string
    {
        // capell-security-scan: local-stream the environment file of this application
        $contents = (string) file_get_contents($environment);

        return Dotenv::parse($contents)['CURATOR_GLIDE_TOKEN'] ?? null;
    }
}
