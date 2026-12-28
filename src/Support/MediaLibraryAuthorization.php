<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Support;

use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Admin\Support\SiteScope;
use Illuminate\Auth\Access\AuthorizationException;

final class MediaLibraryAuthorization
{
    public static function allows(string $permission): bool
    {
        $user = auth()->user();

        if ($user === null) {
            return false;
        }

        return SiteScope::isGlobalActor($user) || CapellAbility::allowsFor($user, $permission);
    }

    public static function authorize(string $permission): void
    {
        throw_unless(self::allows($permission), AuthorizationException::class);
    }
}
