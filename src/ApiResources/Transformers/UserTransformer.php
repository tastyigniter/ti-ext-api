<?php

declare(strict_types=1);

namespace Igniter\Api\ApiResources\Transformers;

use Igniter\Api\Traits\MergesIdAttribute;
use Igniter\User\Models\User;
use League\Fractal\Resource\Collection;
use League\Fractal\Resource\Item;
use League\Fractal\TransformerAbstract;

class UserTransformer extends TransformerAbstract
{
    use MergesIdAttribute;

    protected array $availableIncludes = [
        'groups',
        'locations',
        'role',
        'language',
    ];

    /**
     * Staff attributes returned by the API. Credentials, reset and
     * activation codes are never included.
     *
     * @var array<int, string>
     */
    protected array $fields = [
        'name',
        'email',
        'telephone',
        'username',
        'user_role_id',
        'language_id',
        'status',
        'sale_permission',
        'super_user',
        'is_activated',
        'activated_at',
        'last_login',
        'last_seen',
        'invited_at',
        'created_at',
        'updated_at',
        'full_name',
    ];

    public function transform(User $user): array
    {
        return $this->mergesIdAttribute($user, [], $this->fields);
    }

    public function includeGroups(User $user): ?Collection
    {
        return $this->collection(
            $user->groups,
            new UserGroupTransformer,
            'groups'
        );
    }

    public function includeLocations(User $user): ?Collection
    {
        return $this->collection(
            $user->locations,
            new LocationTransformer,
            'locations'
        );
    }

    public function includeRole(User $user): ?Item
    {
        return $this->item(
            $user->role,
            new UserRoleTransformer,
            'role'
        );
    }
}
