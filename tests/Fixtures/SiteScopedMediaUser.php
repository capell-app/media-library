<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Tests\Fixtures;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Collection;
use Override;

final class SiteScopedMediaUser extends User
{
    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    /**
     * @param  list<int>  $siteIds
     */
    public function __construct(private readonly array $siteIds = [], private readonly bool $global = false, private readonly ?string $withoutPermission = null)
    {
        parent::__construct();
    }

    /** Records say who changed them, and every model needs a short name for that. */
    #[Override]
    public function getMorphClass(): string
    {
        return 'user';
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
