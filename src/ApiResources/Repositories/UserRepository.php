<?php

declare(strict_types=1);

namespace Igniter\Api\ApiResources\Repositories;

use Igniter\Api\Classes\AbstractRepository;
use Igniter\User\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Override;

class UserRepository extends AbstractRepository
{
    protected ?string $modelClass = User::class;

    protected static $locationAwareConfig = [];

    protected array $superUserOnlyAttributes = ['user_role_id', 'status', 'super_user'];

    #[Override]
    protected function extendQuery(Builder $query): void
    {
        if (!$this->callerIsSuperUser()) {
            $query->whereNotSuperUser();
        }
    }

    #[Override]
    protected function setModelAttributes($model, $saveData)
    {
        if ($model instanceof User && !$this->callerIsSuperUser()) {
            $saveData = array_except($saveData, $this->superUserOnlyAttributes);
        }

        parent::setModelAttributes($model, $saveData);
    }

    protected function callerIsSuperUser(): bool
    {
        $user = request()->user();

        return $user instanceof User && $user->isSuperUser();
    }
}
