<?php

declare(strict_types=1);

namespace Igniter\Api\ApiResources\Transformers;

use Igniter\Api\Traits\AuthorizesIncludes;
use Igniter\Api\Traits\MergesIdAttribute;
use Igniter\Cart\Models\Order;
use Igniter\Flame\Currency\Facades\Currency;
use League\Fractal\Resource\Collection;
use League\Fractal\Resource\Item;
use League\Fractal\Resource\NullResource;
use League\Fractal\TransformerAbstract;

class OrderTransformer extends TransformerAbstract
{
    use AuthorizesIncludes;
    use MergesIdAttribute;

    protected array $availableIncludes = [
        'customer',
        'location',
        'address',
        'payment_method',
        'status',
        'status_history',
        'assignee',
        'assignee_group',
    ];

    public function transform(Order $order): array
    {
        return $this->mergesIdAttribute($order, [
            'currency' => Currency::getDefault()->currency_code,
            'order_totals' => $order->getOrderTotals(),
            'order_menus' => $order->getOrderMenusWithOptions(),
        ]);
    }

    /**
     * The customer record is shown to staff who manage customers and to the customer.
     */
    public function includeCustomer(Order $order): null|Item|NullResource
    {
        if (!$order->customer) {
            return null;
        }

        if (!$this->requestedByStaffOrCustomer('Admin.Customers', $order->customer)) {
            return $this->null();
        }

        return $this->item($order->customer, new CustomerTransformer, 'customers');
    }

    public function includeLocation(Order $order): Item
    {
        return $this->item($order->location, new LocationTransformer, 'locations');
    }

    /**
     * The delivery address is shown to staff who manage orders or customers and to the customer.
     */
    public function includeAddress(Order $order): null|Item|NullResource
    {
        if (!$order->address) {
            return null;
        }

        if (!$this->requestedByStaffOrCustomer(['Admin.Orders', 'Admin.Customers'], $order->customer_id)) {
            return $this->null();
        }

        return $this->item($order->address, new AddressTransformer, 'addresses');
    }

    public function includePaymentMethod(Order $order): ?Item
    {
        return $order->payment_method ? $this->item($order->payment_method, new PaymentMethodTransformer, 'payment_methods') : null;
    }

    public function includeStatus(Order $order): ?Item
    {
        return $order->status
            ? $this->item($order->status, new StatusTransformer, 'statuses')
            : null;
    }

    public function includeStatusHistory(Order $order): Collection
    {
        if (!$this->requestedByStaffOrCustomer('Admin.Orders', $order->customer_id)) {
            return $this->collection([], new StatusHistoryTransformer, 'status_history');
        }

        return $this->collection($order->status_history, new StatusHistoryTransformer, 'status_history');
    }

    public function includeAssignee(Order $order): ?Item
    {
        if (!$this->requestedByStaff() || !$order->assignee) {
            return null;
        }

        return $this->item($order->assignee, new UserTransformer, 'assignee');
    }

    public function includeAssigneeGroup(Order $order): ?Item
    {
        if (!$this->requestedByStaff() || !$order->assignee_group) {
            return null;
        }

        return $this->item($order->assignee_group, new UserGroupTransformer, 'assignee_group');
    }
}
