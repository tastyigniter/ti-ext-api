<?php

declare(strict_types=1);

namespace Igniter\Api\ApiResources\Transformers;

use Igniter\Api\Traits\AppliesAssigneeScope;
use Igniter\Api\Traits\AppliesLocationScope;
use Igniter\Api\Traits\AuthorizesIncludes;
use Igniter\Api\Traits\MergesIdAttribute;
use Igniter\User\Models\Customer;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use League\Fractal\Resource\Collection;
use League\Fractal\TransformerAbstract;

class CustomerTransformer extends TransformerAbstract
{
    use AppliesAssigneeScope;
    use AppliesLocationScope;
    use AuthorizesIncludes;
    use MergesIdAttribute;

    protected array $availableIncludes = [
        'addresses',
        'orders',
        'reservations',
    ];

    /**
     * Customer attributes returned by the API. Credentials, reset and
     * activation codes and the IP address are never included.
     *
     * @var array<int, string>
     */
    protected array $fields = [
        'first_name',
        'last_name',
        'email',
        'telephone',
        'address_id',
        'newsletter',
        'customer_group_id',
        'status',
        'is_activated',
        'activated_at',
        'last_login',
        'last_seen',
        'invited_at',
        'created_at',
        'updated_at',
        'full_name',
    ];

    public function transform(Customer $customer): array
    {
        return $this->mergesIdAttribute($customer, [], $this->fields);
    }

    /*
     * A customer's addresses, orders and reservations are only shown to the customer
     * and to staff with the matching permission. A customer can be reached through
     * includes on public actions, such as a location's reviews.
     */

    public function includeAddresses(Customer $customer): Collection
    {
        if (!$this->requestedByStaffOrCustomer('Admin.Customers', $customer)) {
            return $this->collection([], new AddressTransformer, 'addresses');
        }

        return $this->collection($customer->addresses, new AddressTransformer, 'addresses');
    }

    public function includeOrders(Customer $customer): Collection
    {
        if (!$this->requestedByStaffOrCustomer('Admin.Orders', $customer)) {
            return $this->collection([], new OrderTransformer, 'orders');
        }

        return $this->collection($this->limitToStaff($customer, 'orders'), new OrderTransformer, 'orders');
    }

    public function includeReservations(Customer $customer): Collection
    {
        if (!$this->requestedByStaffOrCustomer('Admin.Reservations', $customer)) {
            return $this->collection([], new ReservationTransformer, 'reservations');
        }

        return $this->collection($this->limitToStaff($customer, 'reservations'), new ReservationTransformer, 'reservations');
    }

    /**
     * Staff get the same records here as from the orders and reservations resources:
     * those of their own locations, and only the ones assigned to them if so restricted.
     */
    protected function limitToStaff(Customer $customer, string $relationName): EloquentCollection
    {
        /** @var HasMany $relation */
        $relation = $customer->{$relationName}();
        $query = $relation->getQuery();
        $this->applyLocationScope($query);
        $this->applyAssigneeScope($query);

        return $relation->get();
    }
}
