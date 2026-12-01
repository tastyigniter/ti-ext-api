<?php

declare(strict_types=1);

namespace Igniter\Api\ApiResources\Repositories;

use Igniter\Api\Classes\AbstractRepository;
use Igniter\Api\Traits\AppliesAssigneeScope;
use Igniter\Cart\Models\Order;

class OrderRepository extends AbstractRepository
{
    use AppliesAssigneeScope;

    protected ?string $modelClass = Order::class;

    protected static $locationAwareConfig = [];

    protected static $customerAwareConfig = [];

    protected array $customerGuarded = [
        'assignee_id',
        'assignee_group_id',
        'assignee_updated_at',
        'status_id',
        'status_updated_at',
        'processed',
        'invoice_prefix',
        'invoice_date',
        'hash',
        'assignee',
        'assignee_group',
        'status',
        'customer',
        'location',
        'payment_method',
    ];
}
