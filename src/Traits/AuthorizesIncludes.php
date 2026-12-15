<?php

declare(strict_types=1);

namespace Igniter\Api\Traits;

use Igniter\User\Models\Customer;
use Igniter\User\Models\User;

/**
 * Checks who is asking for a transformer include. Public actions answer without a
 * token, and includes can be nested, so includes that reach customer data, order
 * or reservation history, or back-office data check the caller themselves.
 */
trait AuthorizesIncludes
{
    /**
     * Whether the request is made by a staff member, holding any of the given
     * permissions when some are given. Super users hold every permission.
     */
    protected function requestedByStaff(null|string|array $permissions = null): bool
    {
        $user = request()->user();
        if (!$user instanceof User) {
            return false;
        }

        return $permissions === null || $user->hasAnyPermission($permissions);
    }

    /**
     * Whether the request is made by the given customer, or the customer with the given key.
     */
    protected function requestedByCustomer(null|int|string|Customer $customer): bool
    {
        $customerKey = $customer instanceof Customer ? $customer->getKey() : $customer;
        if ($customerKey === null || $customerKey === '' || (int)$customerKey === 0) {
            return false;
        }

        $user = request()->user();

        return $user instanceof Customer && (string)$user->getKey() === (string)$customerKey;
    }

    /**
     * Whether the request is made by a staff member holding any of the given
     * permissions, or by the given customer.
     */
    protected function requestedByStaffOrCustomer(string|array $permissions, null|int|string|Customer $customer): bool
    {
        return $this->requestedByStaff($permissions) || $this->requestedByCustomer($customer);
    }
}
