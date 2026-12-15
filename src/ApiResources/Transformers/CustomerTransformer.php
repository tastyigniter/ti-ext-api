<?php

declare(strict_types=1);

namespace Igniter\Api\ApiResources\Transformers;

use Igniter\Api\Traits\AuthorizesIncludes;
use Igniter\Api\Traits\MergesIdAttribute;
use Igniter\User\Models\Customer;
use League\Fractal\Resource\Collection;
use League\Fractal\TransformerAbstract;

class CustomerTransformer extends TransformerAbstract
{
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

        return $this->collection($customer->orders, new OrderTransformer, 'orders');
    }

    public function includeReservations(Customer $customer): Collection
    {
        if (!$this->requestedByStaffOrCustomer('Admin.Reservations', $customer)) {
            return $this->collection([], new ReservationTransformer, 'reservations');
        }

        return $this->collection($customer->reservations, new ReservationTransformer, 'reservations');
    }
}
