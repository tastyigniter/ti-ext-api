<?php

declare(strict_types=1);

namespace Igniter\Api\Traits;

use Igniter\Local\Models\Concerns\Locationable;
use Igniter\User\Models\User;

trait AppliesLocationScope
{
    /**
     * The locations the caller is limited to, enabled or not. Empty when the caller
     * has no limit: super users, and staff without any assigned location.
     *
     * @return array<int, int>
     */
    protected function assignedLocationIds(): array
    {
        /** @var User|null $user Staff users carry locations; others resolve to null */
        $user = request()->user();
        if ($user instanceof User && $user->isSuperUser()) {
            return [];
        }

        return $user?->locations?->pluck('location_id')->all() ?? [];
    }

    protected function applyLocationScope($query, bool $addAbsenceConstraint = true): void
    {
        if (!in_array(Locationable::class, class_uses($query->getModel()))) {
            return;
        }

        $ids = $this->assignedLocationIds();
        if ($ids === []) {
            return;
        }

        $addAbsenceConstraint
            ? $query->whereHasOrDoesntHaveLocation($ids)
            : $query->whereHasLocation($ids);
    }
}
