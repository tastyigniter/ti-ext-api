<?php

declare(strict_types=1);

namespace Igniter\Api\ApiResources\Requests;

use Closure;
use Igniter\Cart\Classes\CartManager;
use Igniter\Cart\Models\Concerns\LocationAction;
use Igniter\Local\Models\Location;
use Igniter\System\Classes\FormRequest;
use Igniter\User\Models\Address;
use Igniter\User\Models\Customer;
use Igniter\User\Models\User;
use Illuminate\Validation\Rule;
use Override;

class OrderRequest extends FormRequest
{
    #[Override]
    public function attributes(): array
    {
        return [
            'first_name' => lang('igniter.cart::default.checkout.label_first_name'),
            'last_name' => lang('igniter.cart::default.checkout.label_last_name'),
            'email' => lang('igniter.cart::default.checkout.label_email'),
            'telephone' => lang('igniter.cart::default.checkout.label_telephone'),
            'comment' => lang('igniter.cart::default.checkout.label_comment'),
            'payment' => lang('igniter.cart::default.checkout.label_payment_method'),
            'order_type' => lang('igniter.cart::default.checkout.label_order_type'),
            'address_id' => lang('igniter.cart::default.checkout.label_address'),
            'address.address_1' => lang('igniter.cart::default.checkout.label_address_1'),
            'address.address_2' => lang('igniter.cart::default.checkout.label_address_2'),
            'address.city' => lang('igniter.cart::default.checkout.label_city'),
            'address.state' => lang('igniter.cart::default.checkout.label_state'),
            'address.postcode' => lang('igniter.cart::default.checkout.label_postcode'),
            'address.country_id' => lang('igniter.cart::default.checkout.label_country'),
            'customer_id' => lang('igniter.api::default.orders.label_customer_id'),
        ];
    }

    public function rules(): array
    {
        $rules = [
            'first_name' => ['between:1,48'],
            'last_name' => ['between:1,48'],
            'email' => ['sometimes', 'required', 'email:filter', 'max:96'],
            'telephone' => ['string'],
            'comment' => ['max:500'],
            'order_type' => ['alpha_dash'],
            'payment' => ['sometimes', 'required', 'alpha_dash'],
            'customer_id' => ['integer'],
            'order_menus' => ['array'],
            'order_totals' => ['array'],
            'status_id' => ['integer'],
            'processed' => ['boolean'],
            'is_processed' => ['boolean'],
        ];

        if (strtolower($this->method()) === 'post') {
            $rules['first_name'][] = 'required';
            $rules['last_name'][] = 'required';
            $rules['order_type'][] = 'required';
        }

        // Customer orders are priced on the server from these lines, see Orders::restBeforeCreate().
        if (strtolower($this->method()) === 'post' && !$this->user() instanceof User) {
            $rules = array_merge($rules, $this->customerOrderRules());
        }

        if ($this->isDeliveryOrder()) {
            $rules['address_id'] = ['integer'];
            $rules['address.address_1'] = ['required', 'min:3', 'max:128'];
            $rules['address.address_2'] = ['sometimes', 'min:3', 'max:128'];
            $rules['address.city'] = ['sometimes', 'min:2', 'max:128'];
            $rules['address.state'] = ['sometimes', 'max:128'];
            $rules['address.postcode'] = ['string'];
            $rules['address.country_id'] = ['sometimes', 'required', 'integer'];
        }

        // Customers may only use their own saved addresses, or send a new one, see Orders::restBeforeCreate().
        if ($this->isDeliveryOrder() && $this->user() instanceof Customer) {
            $rules['address_id'] = [
                'nullable', 'integer',
                Rule::exists(Address::class, 'address_id')->where('customer_id', $this->user()->getKey()),
            ];
            $rules['address'] = ['required_without:address_id', 'array'];
            $rules['address.address_1'] = ['required_without:address_id', 'min:3', 'max:128'];
        }

        return $rules;
    }

    protected function isDeliveryOrder(): bool
    {
        return $this->input('order_type', 'collection') == 'delivery';
    }

    protected function customerOrderRules(): array
    {
        return [
            'payment' => ['required', 'alpha_dash', $this->paymentAvailableAtLocation(...)],
            'location_id' => ['required', 'integer'],
            'order_menus' => ['required', 'array', 'min:1'],
            'order_menus.*.id' => ['required', 'integer'],
            'order_menus.*.qty' => ['required', 'integer', 'min:1'],
            'order_menus.*.comment' => ['sometimes', 'nullable', 'string', 'max:'.CartManager::MAX_ITEM_COMMENT_LENGTH],
            'order_menus.*.options' => ['sometimes', 'array'],
            'order_menus.*.options.*.id' => ['required', 'integer'],
            'order_menus.*.options.*.values' => ['required', 'array'],
            'order_menus.*.options.*.values.*.id' => ['required', 'integer'],
            'order_menus.*.options.*.values.*.qty' => ['sometimes', 'integer', 'min:1'],
            'coupon' => ['sometimes', 'nullable', 'string', 'max:48'],
            'tip' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'tip_custom' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * The payment must be one the order's location accepts, as at checkout.
     * An unknown location is reported by the location_id rules instead.
     */
    protected function paymentAvailableAtLocation(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_numeric($locationId = $this->input('location_id'))) {
            return;
        }

        $location = Location::find((int)$locationId);
        if (!$location instanceof Location) {
            return;
        }

        if (!(new LocationAction($location))->listAvailablePayments()->has($value)) {
            $fail(lang('igniter.cart::default.checkout.error_inactive_payment'));
        }
    }

    /**
     * Order lines are validated, but kept out of the repository payload.
     * A customer's order address is set on the server, see Orders::restBeforeCreate().
     * The payment state and invoice only change through the order model, see
     * Orders::restAfterSave(), so marking an order processed runs its side effects.
     */
    #[Override]
    public function validationData()
    {
        return parent::all();
    }

    #[Override]
    public function all($keys = null)
    {
        $except = [
            'order_menus', 'order_totals', 'coupon', 'tip', 'tip_custom',
            'processed', 'is_processed', 'hash', 'invoice_prefix', 'invoice_date',
        ];
        if ($this->user() instanceof Customer) {
            $except = array_merge($except, ['address_id', 'address']);
        }

        return array_except(parent::all($keys), $except);
    }
}
