<?php

declare(strict_types=1);

namespace Igniter\Api\Tests\Classes;

use Igniter\Api\Classes\OrderTotalsCalculator;
use Igniter\Cart\Cart;
use Igniter\Cart\CartCondition;
use Igniter\Cart\CartContent;
use Igniter\Cart\CartItem;
use Igniter\Cart\CartItemOptions;
use Igniter\Cart\Classes\CartConditionManager;
use Igniter\Cart\Models\CartSettings;
use Igniter\Cart\Models\Menu;
use Igniter\Cart\Models\MenuOption;
use Igniter\Cart\Models\MenuOptionValue;
use Igniter\Coupons\Models\Coupon;
use Igniter\Coupons\Models\CouponHistory;
use Igniter\Flame\Exception\ApplicationException;
use Igniter\Local\Facades\Location as LocationFacade;
use Igniter\Local\Models\Location;
use Igniter\Local\Models\LocationSettings;
use Igniter\User\Models\Customer;
use ReflectionMethod;

it('skips disabled and empty cart conditions', function(): void {
    $location = Location::factory()->create();
    $menu = Menu::factory()->create(['menu_price' => 5]);

    $realManager = resolve(CartConditionManager::class);
    $definitions = [
        ['name' => 'broken', 'status' => true, 'className' => ''],
    ];
    foreach ($realManager->listRegisteredConditions() as $condition) {
        $definitions[] = array_merge($condition, ['status' => false]);
    }

    $manager = mock(CartConditionManager::class);
    $manager->shouldReceive('listRegisteredConditions')->andReturn($definitions);
    $manager->shouldReceive('makeCondition')->andReturnUsing(
        fn(...$args) => $realManager->makeCondition(...$args),
    );
    app()->instance(CartConditionManager::class, $manager);

    CartSettings::clearInternalCache();
    CartSettings::set('conditions', collect($definitions)->mapWithKeys(
        fn(array $condition): array => [$condition['name'] => ['status' => $condition['status']]],
    )->all());

    $result = resolve(OrderTotalsCalculator::class)->calculate(
        (int)$location->getKey(),
        Location::COLLECTION,
        [['id' => $menu->getKey(), 'qty' => 1]],
    );

    expect($result['order_menus'])->toHaveCount(1)
        ->and(collect($result['order_totals'])->pluck('code')->all())->toContain('subtotal', 'total');
});

function createMenuWithOption(string $displayType, array $menuOptionAttributes = [], array $valueAttributes = []): array
{
    $menu = Menu::factory()->create(['menu_price' => 10]);
    $option = MenuOption::factory()->create(['display_type' => $displayType]);
    $optionValue = MenuOptionValue::factory()->create(['option_id' => $option->getKey(), 'price' => 2]);
    $menuOption = $menu->menu_options()->create(array_merge(['option_id' => $option->getKey()], $menuOptionAttributes));
    $menuOptionValue = $menuOption->menu_option_values()->create(array_merge([
        'option_value_id' => $optionValue->getKey(),
    ], $valueAttributes));

    return [$menu->fresh(), $menuOption, $menuOptionValue];
}

it('includes selected menu options in calculated totals', function(): void {
    $location = Location::factory()->create();
    [$menu, $menuOption, $menuOptionValue] = createMenuWithOption('quantity');

    $result = resolve(OrderTotalsCalculator::class)->calculate(
        (int)$location->getKey(),
        Location::COLLECTION,
        [[
            'id' => $menu->getKey(),
            'qty' => 1,
            'line_id' => 'line-opt',
            'options' => [[
                'id' => $menuOption->getKey(),
                'values' => [['id' => $menuOptionValue->getKey(), 'qty' => 2, 'price' => 0]],
            ]],
        ]],
    );

    expect($result['order_menus'][0]['options'])->toHaveCount(1)
        ->and($result['order_menus'][0]['options'][0]['values'][0]['id'])->toBe($menuOptionValue->getKey())
        ->and($result['order_menus'][0]['options'][0]['values'][0]['qty'])->toBe(2)
        ->and($result['order_menus'][0]['options'][0]['values'][0]['price'])->toBe(2.0)
        ->and($result['order_total'])->toEqual(14);
});

it('uses one of each selected value for single choice options', function(): void {
    $location = Location::factory()->create();
    [$menu, $menuOption, $menuOptionValue] = createMenuWithOption('radio');

    $result = resolve(OrderTotalsCalculator::class)->calculate(
        (int)$location->getKey(),
        Location::COLLECTION,
        [[
            'id' => $menu->getKey(),
            'qty' => 1,
            'options' => [['id' => $menuOption->getKey(), 'values' => [['id' => $menuOptionValue->getKey(), 'qty' => 5]]]],
        ]],
    );

    expect($result['order_menus'][0]['options'][0]['values'][0]['qty'])->toBe(1)
        ->and($result['order_total'])->toEqual(12);
});

it('applies free option quantities', function(): void {
    $location = Location::factory()->create();
    [$menu, $menuOption, $menuOptionValue] = createMenuWithOption('quantity', [], ['free_quantity' => 1]);

    $result = resolve(OrderTotalsCalculator::class)->calculate(
        (int)$location->getKey(),
        Location::COLLECTION,
        [[
            'id' => $menu->getKey(),
            'qty' => 1,
            'options' => [['id' => $menuOption->getKey(), 'values' => [['id' => $menuOptionValue->getKey(), 'qty' => 3]]]],
        ]],
    );

    expect($result['order_menus'][0]['options'][0]['values'][0]['free_qty'])->toBe(1)
        ->and($result['order_total'])->toEqual(14);
});

it('rejects menu options that do not belong to the menu', function(array $options): void {
    $location = Location::factory()->create();
    [$menu, $menuOption, $menuOptionValue] = createMenuWithOption('radio');

    $options = array_map(fn(mixed $option): mixed => is_array($option) ? array_merge(
        ['id' => $menuOption->getKey()],
        $option,
        ['values' => array_map(fn(array $value): array => array_merge(['id' => $menuOptionValue->getKey()], $value), $option['values'] ?? [])],
    ) : $option, $options);

    expect(fn() => resolve(OrderTotalsCalculator::class)->calculate(
        (int)$location->getKey(),
        Location::COLLECTION,
        [['id' => $menu->getKey(), 'qty' => 1, 'options' => $options]],
    ))->toThrow(ApplicationException::class);
})->with([
    'unknown option' => [[['id' => 999999, 'values' => [[]]]]],
    'unknown option value' => [[['values' => [['id' => 999999]]]]],
    'malformed option' => [['skip-me']],
]);

it('rejects a missing required option', function(): void {
    $location = Location::factory()->create();
    [$menu] = createMenuWithOption('radio', ['is_required' => true]);

    expect(fn() => resolve(OrderTotalsCalculator::class)->calculate(
        (int)$location->getKey(),
        Location::COLLECTION,
        [['id' => $menu->getKey(), 'qty' => 1]],
    ))->toThrow(ApplicationException::class);
});

it('rejects a menu item that is not offered at the location', function(): void {
    $location = Location::factory()->create();
    $otherLocation = Location::factory()->create();
    $menu = Menu::factory()->create(['menu_price' => 10]);
    $menu->locations()->attach($otherLocation);

    expect(fn() => resolve(OrderTotalsCalculator::class)->calculate(
        (int)$location->getKey(),
        Location::COLLECTION,
        [['id' => $menu->getKey(), 'qty' => 1]],
    ))->toThrow(ApplicationException::class);
});

it('rejects a quantity below the menu minimum', function(): void {
    $location = Location::factory()->create();
    $menu = Menu::factory()->create(['menu_price' => 10, 'minimum_qty' => 2]);

    expect(fn() => resolve(OrderTotalsCalculator::class)->calculate(
        (int)$location->getKey(),
        Location::COLLECTION,
        [['id' => $menu->getKey(), 'qty' => 1]],
    ))->toThrow(ApplicationException::class);
});

it('uses zero unit prices when cart item quantity is zero', function(): void {
    $location = Location::factory()->create();
    $menu = Menu::factory()->create(['menu_price' => 10]);

    $cartItem = mock(CartItem::class)->makePartial();
    $cartItem->qty = 0;
    $cartItem->name = 'Zero';
    $cartItem->options = new CartItemOptions([]);
    $cartItem->shouldReceive('hasConditions')->andReturn(0);

    $cart = mock(Cart::class);
    $cart->shouldReceive('add')->once()->andReturn($cartItem);
    $cart->shouldReceive('content')->andReturn(new CartContent);

    LocationFacade::setCurrent($location);
    LocationFacade::updateOrderType(Location::COLLECTION);

    $result = (new ReflectionMethod(OrderTotalsCalculator::class, 'addMenuToCart'))
        ->invoke(new OrderTotalsCalculator, $cart, ['id' => $menu->getKey(), 'qty' => 1], $location);

    expect($result['price'])->toBe(0.0)
        ->and($result['subtotal'])->toBe(0.0)
        ->and($result['subtotalWithoutConditions'])->toBe(0.0);
});

it('applies a coupon and a custom tip to calculated totals', function(): void {
    CartSettings::set(['enable_tipping' => true, 'tip_value_type' => 'F']);
    $location = Location::factory()->create();
    $menu = Menu::factory()->create(['menu_price' => 20]);
    Coupon::factory()->create([
        'code' => 'SAVE2',
        'type' => 'F',
        'discount' => 2,
        'min_total' => 0,
        'status' => 1,
        'validity' => 'forever',
    ]);

    $result = resolve(OrderTotalsCalculator::class)->calculate(
        (int)$location->getKey(),
        Location::COLLECTION,
        [['id' => $menu->getKey(), 'qty' => 1]],
        'SAVE2',
        1.5,
        true,
    );

    $totals = collect($result['order_totals'])->keyBy('code');
    expect($totals->has('coupon'))->toBeTrue()
        ->and($totals->has('tip'))->toBeTrue()
        ->and((float)$totals->get('tip')['value'])->toBe(1.5)
        ->and($result['order_total'])->toBeLessThan(20.0);
});

it('rejects an unknown coupon', function(): void {
    $location = Location::factory()->create();
    $menu = Menu::factory()->create(['menu_price' => 10]);

    expect(fn() => resolve(OrderTotalsCalculator::class)->calculate(
        (int)$location->getKey(),
        Location::COLLECTION,
        [['id' => $menu->getKey(), 'qty' => 1]],
        'NOT-A-COUPON',
    ))->toThrow(ApplicationException::class);
});

it('creates a missing cart condition from the registry', function(): void {
    $condition = mock(CartCondition::class);
    $cart = mock(Cart::class);
    $cart->shouldReceive('getCondition')->once()->with('coupon')->andReturn(null);
    $cart->shouldReceive('loadCondition')->once()->with($condition);

    $manager = mock(CartConditionManager::class);
    $manager->shouldReceive('listRegisteredConditions')->once()->andReturn([
        'Ignored\\Class' => ['label' => 'missing name'],
        'Other\\Class' => ['name' => 'tax'],
        \Igniter\Coupons\CartConditions\Coupon::class => ['name' => 'coupon', 'label' => 'Coupon'],
    ]);
    $manager->shouldReceive('makeCondition')
        ->once()
        ->with(\Igniter\Coupons\CartConditions\Coupon::class, ['name' => 'coupon', 'label' => 'Coupon'])
        ->andReturn($condition);
    app()->instance(CartConditionManager::class, $manager);

    expect(callProtectedMethod(new OrderTotalsCalculator, 'cartCondition', [$cart, 'coupon']))
        ->toBe($condition);
});

it('rejects a coupon when the coupons extension is unavailable', function(): void {
    $calculator = new class extends OrderTotalsCalculator
    {
        protected function couponClassExists(): bool
        {
            return false;
        }
    };

    expect(fn(): mixed => callProtectedMethod($calculator, 'applyCoupon', [
        mock(Cart::class),
        'SAVE2',
        Location::COLLECTION,
        Location::factory()->create(),
    ]))->toThrow(ApplicationException::class);

    expect(callProtectedMethod(new OrderTotalsCalculator, 'couponClassExists'))->toBeTrue();
});

it('rejects a coupon when no coupon condition is registered', function(): void {
    $location = Location::factory()->create();
    $menu = Menu::factory()->create(['menu_price' => 10]);
    Coupon::factory()->create([
        'code' => 'ORPHAN',
        'type' => 'F',
        'discount' => 1,
        'min_total' => 0,
        'status' => 1,
        'validity' => 'forever',
    ]);

    $realManager = resolve(CartConditionManager::class);
    $registered = collect($realManager->listRegisteredConditions() ?? [])
        ->reject(fn(array $definition): bool => ($definition['name'] ?? '') === 'coupon')
        ->all();

    $manager = mock(CartConditionManager::class);
    $manager->shouldReceive('listRegisteredConditions')->andReturn($registered);
    $manager->shouldReceive('makeCondition')->andReturnUsing(
        fn(...$args) => $realManager->makeCondition(...$args),
    );
    app()->instance(CartConditionManager::class, $manager);
    CartSettings::clearInternalCache();

    expect(fn() => resolve(OrderTotalsCalculator::class)->calculate(
        (int)$location->getKey(),
        Location::COLLECTION,
        [['id' => $menu->getKey(), 'qty' => 1]],
        'ORPHAN',
    ))->toThrow(ApplicationException::class);
});

it('ignores a tip when the tip condition cannot be resolved', function(): void {
    CartSettings::set('enable_tipping', true);

    $cart = mock(Cart::class);
    $cart->shouldReceive('getCondition')->with('tip')->andReturn(null);
    $cart->shouldNotReceive('loadCondition');

    $manager = mock(CartConditionManager::class);
    $manager->shouldReceive('listRegisteredConditions')->andReturn(null, [
        'Ignored\\Class' => ['label' => 'missing name'],
        'Other\\Class' => ['name' => 'tax'],
    ]);
    app()->instance(CartConditionManager::class, $manager);

    $calculator = new OrderTotalsCalculator;
    callProtectedMethod($calculator, 'applyTip', [$cart, 3.0, true]);
    callProtectedMethod($calculator, 'applyTip', [$cart, 3.0, false]);
});

it('rejects an order type the location does not offer', function(string $orderType): void {
    $location = Location::factory()->create();
    $menu = Menu::factory()->create(['menu_price' => 10]);

    expect(fn() => resolve(OrderTotalsCalculator::class)->calculate(
        (int)$location->getKey(),
        $orderType,
        [['id' => $menu->getKey(), 'qty' => 1]],
    ))->toThrow(ApplicationException::class, sprintf(lang('igniter.local::default.alert_order_is_unavailable'), $orderType));
})->with([
    'wrong case' => ['Delivery'],
    'unknown code' => ['drive-thru'],
]);

it('rejects an order type the location has disabled', function(): void {
    $location = Location::factory()->create();
    LocationSettings::create([
        'location_id' => $location->getKey(),
        'item' => Location::COLLECTION,
        'data' => ['is_enabled' => false],
    ]);
    $menu = Menu::factory()->create(['menu_price' => 10]);

    expect(fn() => resolve(OrderTotalsCalculator::class)->calculate(
        (int)$location->getKey(),
        Location::COLLECTION,
        [['id' => $menu->getKey(), 'qty' => 1]],
    ))->toThrow(ApplicationException::class);
});

it('validates a coupon against the ordering customer redemptions', function(): void {
    $location = Location::factory()->create();
    $menu = Menu::factory()->create(['menu_price' => 20]);
    $customer = Customer::factory()->create();
    $coupon = Coupon::factory()->create([
        'code' => 'ONCE-EACH',
        'type' => 'F',
        'discount' => 2,
        'min_total' => 0,
        'status' => 1,
        'validity' => 'forever',
        'customer_redemptions' => 1,
    ]);
    CouponHistory::create([
        'coupon_id' => $coupon->getKey(),
        'order_id' => 0,
        'customer_id' => $customer->getKey(),
        'code' => $coupon->code,
        'status' => 1,
    ]);

    $calculate = fn(?Customer $customer): array => resolve(OrderTotalsCalculator::class)->calculate(
        (int)$location->getKey(),
        Location::COLLECTION,
        [['id' => $menu->getKey(), 'qty' => 1]],
        'ONCE-EACH',
        customer: $customer,
    );

    expect(fn(): array => $calculate($customer))
        ->toThrow(ApplicationException::class, lang('igniter.cart::default.alert_coupon_maximum_reached'))
        ->and(collect($calculate(Customer::factory()->create())['order_totals'])->pluck('code'))->toContain('coupon');
});
