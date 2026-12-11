<?php

declare(strict_types=1);

namespace Igniter\Api\ApiResources\Requests;

use Igniter\Local\Http\Requests\ReviewRequest as BaseReviewRequest;
use Igniter\User\Models\Customer;
use Override;

class ReviewRequest extends BaseReviewRequest
{
    #[Override]
    public function rules(): array
    {
        $rules = parent::rules();

        if ($this->user() instanceof Customer) {
            unset($rules['location_id'], $rules['author'], $rules['review_status']);
        }

        return $rules;
    }
}
