<?php

declare(strict_types=1);

namespace Igniter\Api\Classes;

use Igniter\Cart\Cart;
use Igniter\Cart\CartCondition;
use Igniter\Cart\CartItem;
use Igniter\Cart\Classes\CartConditionManager;
use Igniter\Cart\Models\CartSettings;
use Igniter\Cart\Models\Concerns\LocationAction;
use Igniter\Cart\Models\Menu;
use Igniter\Cart\Models\MenuItemOption;
use Igniter\Cart\Models\MenuItemOptionValue;
use Igniter\Coupons\Models\Coupon;
use Igniter\Flame\Exception\ApplicationException;
use Igniter\Local\Facades\Location;
use Igniter\Local\Models\Location as LocationModel;
use Igniter\User\Facades\Auth;
use Igniter\User\Models\Customer;
use Illuminate\Support\Collection;

class OrderTotalsCalculator
{
    /**
     * @param  list<array<string, mixed>>  $orderMenus
     * @return array{
     *     order_total: float,
     *     order_menus: list<array<string, mixed>>,
     *     order_totals: list<array{code: string, title: string, value: float, priority: int, is_summable: bool}>
     * }
     */
    public function calculate(
        int $locationId,
        string $orderType,
        array $orderMenus,
        ?string $coupon = null,
        ?float $tip = null,
        bool $tipCustom = false,
        ?Customer $customer = null,
    ): array {
        $location = LocationModel::query()->find($locationId);
        throw_unless($location instanceof LocationModel, new ApplicationException('Location not found.'));

        // Order type codes are case-sensitive (`delivery`, not `Delivery`). An unknown or
        // disabled type is refused here, as at checkout, before anything reads it.
        $availableOrderType = (new LocationAction($location))->availableOrderTypes()->get($orderType);
        throw_if(!$availableOrderType || $availableOrderType->isDisabled(), new ApplicationException(
            sprintf(lang('igniter.local::default.alert_order_is_unavailable'), $orderType),
        ));

        Location::setCurrent($location);
        Location::updateOrderType($orderType);

        /** @var Cart $cart */
        $cart = resolve('cart');
        $previousInstance = $cart->currentInstance();
        $instance = 'api-totals-'.uniqid('', true);
        $cart->instance($instance);

        // Cart conditions check the customer on the session guard, which API tokens do not sign in
        $previousCustomer = Auth::user();
        $customer instanceof Customer ? Auth::setUser($customer) : Auth::forgetUser();

        try {
            $this->loadCartConditions($cart);

            $menuTotals = [];
            foreach ($orderMenus as $orderMenu) {
                $menuTotals[] = $this->addMenuToCart($cart, $orderMenu, $location);
            }

            $this->applyCoupon($cart, $coupon, $orderType, $location, $customer);
            $this->applyTip($cart, $tip, $tipCustom);
            $cart->total();

            $totals = $this->buildOrderTotals($cart);

            return [
                'order_total' => (float)($totals['total']['value'] ?? 0),
                'order_menus' => $menuTotals,
                'order_totals' => array_values($totals),
            ];
        } finally {
            $cart->destroy();
            $cart->instance($previousInstance);
            $previousCustomer instanceof Customer ? Auth::setUser($previousCustomer) : Auth::forgetUser();
        }
    }

    protected function loadCartConditions(Cart $cart): void
    {
        $conditionManager = resolve(CartConditionManager::class);
        $conditions = CartSettings::instance()->get('conditions') ?: [];

        foreach ($conditions as $definition) {
            if (!(bool)array_get($definition, 'status', true)) {
                continue;
            }

            $definition['cartInstance'] = $cart->currentInstance();
            $className = (string)array_get($definition, 'className', '');
            if ($className === '') {
                continue;
            }

            $cart->loadCondition($conditionManager->makeCondition($className, $definition));
        }
    }

    /**
     * @param  array<string, mixed>  $orderMenu
     * @return array<string, mixed>
     */
    protected function addMenuToCart(Cart $cart, array $orderMenu, LocationModel $location): array
    {
        $menuId = (int)($orderMenu['id'] ?? 0);
        $qty = max(1, (int)($orderMenu['qty'] ?? 1));
        $comment = isset($orderMenu['comment']) ? (string)$orderMenu['comment'] : null;
        $lineId = isset($orderMenu['line_id']) ? (string)$orderMenu['line_id'] : null;

        $menu = Menu::findBy($menuId, $location);
        throw_unless($menu instanceof Menu, new ApplicationException(sprintf('Menu item %s was not found.', $menuId)));

        $cartManager = $this->makeCartManager($cart);
        $cartManager->validateCartMenuItem($menu, $qty);

        $options = $cartManager->prepareMenuOptions(
            $menu, $this->selectedMenuOptions($menu, (array)($orderMenu['options'] ?? [])),
        );

        $cartManager->validateIngredientStock($menu, $qty, $options);

        /** @var CartItem $cartItem */
        $cartItem = $cart->add($menu, $qty, $options, $comment);

        $unitWithoutConditions = $cartItem->qty > 0
            ? (float)$cartItem->subtotalWithoutConditions() / (float)$cartItem->qty
            : 0.0;
        $unitWithConditions = $cartItem->qty > 0
            ? (float)$cartItem->subtotal() / (float)$cartItem->qty
            : 0.0;
        $hasConditions = $cartItem->hasConditions() > 0;

        return array_filter([
            'line_id' => $lineId,
            'id' => $menuId,
            'name' => (string)$cartItem->name,
            'qty' => $qty,
            'price' => round($unitWithoutConditions, 4),
            'subtotalWithoutConditions' => round($unitWithoutConditions * $qty, 4),
            'subtotal' => round($unitWithConditions * $qty, 4),
            'hasConditions' => $hasConditions,
            'comment' => $comment ?? '',
            'options' => $this->serializeCartItemOptions($cartItem),
        ], fn(mixed $value): bool => $value !== null);
    }

    protected function makeCartManager(Cart $cart): OrderCartManager
    {
        return new OrderCartManager($cart);
    }

    /**
     * @return list<array{id: int, name: string, values: list<array{id: int, name: string, price: float, qty: int, free_qty: int}>}>
     */
    protected function serializeCartItemOptions(CartItem $cartItem): array
    {
        return $cartItem->options->map(fn($option): array => [
            'id' => (int)$option->id,
            'name' => (string)$option->name,
            'values' => $option->values->map(fn($value): array => [
                'id' => (int)$value->id,
                'name' => (string)$value->name,
                'price' => (float)$value->price,
                'qty' => max(1, (int)$value->qty),
                'free_qty' => max(0, (int)$value->free_qty),
            ])->values()->all(),
        ])->values()->all();
    }

    /**
     * Converts API option selections into the storefront's menu_options shape.
     * Options or values that do not belong to the menu are rejected; required,
     * min/max and stock rules are checked by the cart manager.
     *
     * @param  array<int|string, mixed>  $selectedOptions
     * @return array<int, array{option_values: array<int|string, mixed>}>
     */
    protected function selectedMenuOptions(Menu $menu, array $selectedOptions): array
    {
        /** @var Collection<int, MenuItemOption> $menuOptions */
        $menuOptions = $menu->menu_options->keyBy('menu_option_id');
        $result = [];

        foreach ($selectedOptions as $selected) {
            $optionId = is_array($selected) ? (int)($selected['id'] ?? 0) : 0;
            $menuOption = $menuOptions->get($optionId);
            throw_unless($menuOption instanceof MenuItemOption, new ApplicationException(
                lang('igniter.cart::default.alert_option_not_found'),
            ));

            $keyedByValue = in_array($menuOption->display_type, ['quantity', 'checkbox'], true);
            $values = $result[$optionId]['option_values'] ?? [];

            foreach ((array)($selected['values'] ?? []) as $selectedValue) {
                $valueId = is_array($selectedValue) ? (int)($selectedValue['id'] ?? 0) : 0;
                /** @var MenuItemOptionValue|null $optionValue */
                $optionValue = $menuOption->menu_option_values->firstWhere('menu_option_value_id', $valueId);
                throw_unless($optionValue instanceof MenuItemOptionValue, new ApplicationException(
                    sprintf(lang('igniter.cart::default.alert_option_value_not_found'), $valueId),
                ));

                if ($keyedByValue) {
                    $values[$valueId] = [
                        'id' => $valueId,
                        'qty' => max(1, (int)($selectedValue['qty'] ?? 1)),
                    ];
                } else {
                    $values[] = $valueId;
                }
            }

            $result[$optionId] = ['option_values' => $values];
        }

        return $result;
    }

    protected function applyCoupon(
        Cart $cart,
        ?string $coupon,
        string $orderType,
        LocationModel $location,
        ?Customer $customer = null,
    ): void {
        $code = trim((string)$coupon);
        if ($code === '') {
            return;
        }

        if (!$this->couponClassExists()) {
            throw new ApplicationException(lang('igniter.cart::default.alert_coupon_invalid'));
        }

        $couponModel = Coupon::getByCodeAndLocation($code, $location->getKey());
        if (!$couponModel instanceof Coupon) {
            throw new ApplicationException(lang('igniter.cart::default.alert_coupon_invalid'));
        }

        $couponModel->validateCoupon(
            $orderType,
            Location::orderDateTime(),
            $cart->content(),
            $customer,
            (int)$location->getKey(),
        );

        $condition = $this->cartCondition($cart, 'coupon');
        if (!$condition instanceof CartCondition) {
            throw new ApplicationException(lang('igniter.cart::default.alert_coupon_invalid'));
        }

        $condition->setMetaData(['code' => $code]);
        $cart->loadCondition($condition);
    }

    protected function couponClassExists(): bool
    {
        return class_exists(Coupon::class);
    }

    protected function applyTip(Cart $cart, ?float $tip, bool $tipCustom): void
    {
        if ($tip === null || $tip <= 0 || !CartSettings::get('enable_tipping')) {
            return;
        }

        $condition = $this->cartCondition($cart, 'tip');
        if (!$condition instanceof CartCondition) {
            return;
        }

        $condition->setMetaData([
            'amount' => number_format($tip, 2, '.', ''),
            'isCustom' => $tipCustom,
        ]);
        $cart->loadCondition($condition);
    }

    protected function cartCondition(Cart $cart, string $name): ?CartCondition
    {
        $existing = $cart->getCondition($name);
        if ($existing instanceof CartCondition) {
            return $existing;
        }

        $manager = resolve(CartConditionManager::class);
        foreach ($manager->listRegisteredConditions() ?? [] as $className => $definition) {
            if (($definition['name'] ?? '') !== $name) {
                continue;
            }

            $condition = $manager->makeCondition((string)$className, $definition);
            $cart->loadCondition($condition);

            return $condition;
        }

        return null;
    }

    /**
     * Order-level totals only (cart conditions, subtotal, total).
     * Item line amounts are returned separately as order_menus.
     *
     * @return array<string, array{code: string, title: string, value: float, priority: int, is_summable: bool}>
     */
    protected function buildOrderTotals(Cart $cart): array
    {
        $totals = $cart->conditions()->map(fn(CartCondition $condition): array => [
            'code' => $condition->name,
            'title' => $condition->getLabel(),
            'value' => is_numeric($value = $condition->getValue()) ? (float)$value : 0.0,
            'priority' => $condition->getPriority() ?: 1,
            'is_summable' => !$condition->isInclusive(),
        ])->all();

        $totals['subtotal'] = [
            'code' => 'subtotal',
            'title' => lang('igniter.cart::default.text_sub_total'),
            'value' => (float)$cart->subtotal(),
            'priority' => 0,
            'is_summable' => false,
        ];

        $totals['total'] = [
            'code' => 'total',
            'title' => lang('igniter.cart::default.text_order_total'),
            'value' => (float)max(0, $cart->total()),
            'priority' => 999,
            'is_summable' => false,
        ];

        return $totals;
    }
}
