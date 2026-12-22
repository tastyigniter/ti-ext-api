<?php

declare(strict_types=1);

namespace Igniter\Api\ApiResources\Requests;

use Igniter\User\Http\Requests\CustomerRequest as BaseCustomerRequest;
use Igniter\User\Models\Address;
use Igniter\User\Models\Customer;
use Illuminate\Validation\Rule;
use Override;

class CustomerRequest extends BaseCustomerRequest
{
    #[Override]
    public function rules(): array
    {
        $rules = parent::rules();

        // The storefront shows the default address in full, so customers may only pick their own.
        if ($this->user() instanceof Customer) {
            $rules['address_id'] = [
                'nullable', 'integer',
                Rule::exists(Address::class, 'address_id')->where('customer_id', $this->user()->getKey()),
            ];
        }

        return $rules;
    }
}
