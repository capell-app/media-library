<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Tests\Fixtures;

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Collection;

final class SiteScopedMediaUser extends User
{
    /**
     * @param  list<int>  $siteIds
     */
    public function __construct(private readonly array $siteIds = [], private readonly bool $global = false, private readonly ?string $withoutPermission = null)
    {
        parent::__construct();
    }

    public function isGlobalAdmin(): bool
    {
        return $this->global;
    }

    /**
     * @return Collection<int, int>
     */
    public function getAssignedSiteIds(): Collection
    {
        return collect($this->siteIds);
    }

    public function hasRole(mixed $roles, ?string $guard = null): bool
    {
        unset($roles, $guard);

        return false;
    }

    public function checkPermissionTo(mixed $permission, mixed $guardName = null): bool
    {
        unset($guardName);

        // A policy question such as `publish` is not a permission's name, so the policy answers it.
        return $this->withoutPermission === null
            || (is_string($permission) && str_contains($permission, ':') && $permission !== $this->withoutPermission);
    }
}
