<?php

declare(strict_types=1);

namespace Igniter\Api\ApiResources\Transformers;

use Igniter\Api\Traits\AuthorizesIncludes;
use Igniter\Api\Traits\MergesIdAttribute;
use Igniter\Local\Models\Review;
use League\Fractal\Resource\Item;
use League\Fractal\Resource\NullResource;
use League\Fractal\TransformerAbstract;

class ReviewTransformer extends TransformerAbstract
{
    use AuthorizesIncludes;
    use MergesIdAttribute;

    protected array $availableIncludes = [
        'location',
        'customer',
    ];

    public function transform(Review $review): array
    {
        return $this->mergesIdAttribute($review);
    }

    /**
     * The reviewer's customer record is only shown to staff who manage customers
     * and to the reviewer, as reviews are listed on public actions.
     */
    public function includeCustomer(Review $review): Item|NullResource
    {
        if (!$review->customer || !$this->requestedByStaffOrCustomer('Admin.Customers', $review->customer)) {
            return $this->null();
        }

        return $this->item($review->customer, new CustomerTransformer, 'customers');
    }

    public function includeLocation(Review $review): Item
    {
        return $this->item($review->location, new LocationTransformer, 'locations');
    }
}
