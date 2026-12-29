<?php

declare(strict_types=1);

namespace Igniter\Api\Tests\ApiResources;

use Igniter\Admin\Models\Status;
use Igniter\Admin\Models\StatusHistory;
use Igniter\Api\ApiResources\Transformers\CustomerTransformer;
use Igniter\Api\ApiResources\Transformers\LocationTransformer;
use Igniter\Api\ApiResources\Transformers\MenuTransformer;
use Igniter\Api\ApiResources\Transformers\OrderTransformer;
use Igniter\Api\ApiResources\Transformers\ReservationTransformer;
use Igniter\Api\Models\Token;
use Igniter\Cart\Models\Menu;
use Igniter\Cart\Models\Order;
use Igniter\Cart\Models\Stock;
use Igniter\Local\Models\Location;
use Igniter\Local\Models\Review;
use Igniter\Reservation\Models\Reservation;
use Igniter\User\Models\Address;
use Igniter\User\Models\Customer;
use Igniter\User\Models\User;
use Igniter\User\Models\UserGroup;
use Illuminate\Support\Collection;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use League\Fractal\Resource\NullResource;

/**
 * A customer with a review on the default location, an address, an order and a reservation.
 */
function customerWithHistory(bool $approved = true): Customer
{
    $customer = Customer::factory()->create([
        'email' => 'reviewer-'.uniqid().'@example.com',
        'telephone' => '5550001234',
    ]);
    $location = Location::first();

    Address::factory()->create(['customer_id' => $customer->getKey(), 'address_1' => '1 Private Lane']);
    $order = Order::factory()->create(['customer_id' => $customer->getKey(), 'location_id' => $location->getKey()]);
    Reservation::factory()->create(['customer_id' => $customer->getKey(), 'location_id' => $location->getKey()]);
    Review::factory()->create([
        'customer_id' => $customer->getKey(),
        'location_id' => $location->getKey(),
        'reviewable_id' => $order->getKey(),
        'review_status' => $approved ? 1 : 0,
        'review_text' => $approved ? 'Approved review' : 'Pending review',
    ]);

    return $customer;
}

function includedOfType(TestResponse $response, string $type): Collection
{
    return collect($response->json('included') ?? [])->where('type', $type)->values();
}

function getLocationsWithIncludes(string $include): TestResponse
{
    return test()->getJson(route('igniter.api.locations.index').'?'.http_build_query(['include' => $include]))
        ->assertOk();
}

it('hides review customers and their history from guests on the public locations index', function(): void {
    $customer = customerWithHistory();

    $response = getLocationsWithIncludes('reviews.customer.orders,reviews.customer.addresses,reviews.customer.reservations');

    expect(includedOfType($response, 'reviews'))->not->toBeEmpty()
        ->and(includedOfType($response, 'customers'))->toBeEmpty()
        ->and(includedOfType($response, 'orders'))->toBeEmpty()
        ->and(includedOfType($response, 'addresses'))->toBeEmpty()
        ->and(includedOfType($response, 'reservations'))->toBeEmpty()
        ->and($response->getContent())->not->toContain($customer->email)
        ->and($response->getContent())->not->toContain('1 Private Lane');
});

it('hides review customers and their history from another customer', function(): void {
    $customer = customerWithHistory();
    $other = Customer::factory()->create();
    $token = Token::createToken($other, 'mobile', ['customers:*'])->plainTextToken;

    $response = $this->withToken($token)
        ->getJson(route('igniter.api.locations.index').'?'.http_build_query(['include' => 'reviews.customer.orders,reviews.customer.addresses,reviews.customer.reservations']))
        ->assertOk();

    expect(includedOfType($response, 'customers'))->toBeEmpty()
        ->and(includedOfType($response, 'orders'))->toBeEmpty()
        ->and(includedOfType($response, 'addresses'))->toBeEmpty()
        ->and(includedOfType($response, 'reservations'))->toBeEmpty()
        ->and($response->getContent())->not->toContain($customer->email);
});

it('hides review customers from staff without the customers permission', function(): void {
    $customer = customerWithHistory();
    Sanctum::actingAs(staffUserWithPermissions(['Admin.Locations', 'Admin.Reviews']), ['locations:*']);

    $response = getLocationsWithIncludes('reviews.customer.orders');

    expect(includedOfType($response, 'customers'))->toBeEmpty()
        ->and(includedOfType($response, 'orders'))->toBeEmpty()
        ->and($response->getContent())->not->toContain($customer->email);
});

it('shows the review customer and their history to the customer themself', function(): void {
    $customer = customerWithHistory();
    $token = Token::createToken($customer, 'mobile', ['customers:*'])->plainTextToken;

    $response = $this->withToken($token)
        ->getJson(route('igniter.api.locations.index').'?'.http_build_query(['include' => 'reviews.customer.orders,reviews.customer.addresses,reviews.customer.reservations']))
        ->assertOk();

    expect(includedOfType($response, 'customers')->pluck('id')->all())->toBe([(string)$customer->getKey()])
        ->and(includedOfType($response, 'orders'))->toHaveCount(1)
        ->and(includedOfType($response, 'addresses'))->toHaveCount(1)
        ->and(includedOfType($response, 'reservations'))->toHaveCount(1);
});

it('shows review customers and their history to permitted staff', function(): void {
    $customer = customerWithHistory();
    Sanctum::actingAs(staffUserWithPermissions([
        'Admin.Locations', 'Admin.Customers', 'Admin.Orders', 'Admin.Reservations',
    ]), ['locations:*']);

    $response = getLocationsWithIncludes('reviews.customer.orders,reviews.customer.addresses,reviews.customer.reservations');

    expect(includedOfType($response, 'customers')->pluck('attributes.email')->all())->toContain($customer->email)
        ->and(includedOfType($response, 'orders')->pluck('attributes.customer_id')->all())->toContain($customer->getKey())
        ->and(includedOfType($response, 'addresses')->pluck('attributes.address_1')->all())->toContain('1 Private Lane')
        ->and(includedOfType($response, 'reservations')->pluck('attributes.customer_id')->all())->toContain($customer->getKey());
});

it('limits customer history includes to the staff permission for each', function(): void {
    $customer = customerWithHistory();
    Sanctum::actingAs(staffUserWithPermissions(['Admin.Locations', 'Admin.Customers']), ['locations:*']);

    $response = getLocationsWithIncludes('reviews.customer.orders,reviews.customer.addresses,reviews.customer.reservations');

    expect(includedOfType($response, 'customers')->pluck('attributes.email')->all())->toContain($customer->email)
        ->and(includedOfType($response, 'addresses'))->not->toBeEmpty()
        ->and(includedOfType($response, 'orders'))->toBeEmpty()
        ->and(includedOfType($response, 'reservations'))->toBeEmpty();
});

it('shows only approved reviews to guests and staff without the reviews permission', function(): void {
    customerWithHistory(approved: false);

    expect(includedOfType(getLocationsWithIncludes('reviews'), 'reviews')->pluck('attributes.review_text')->all())
        ->not->toContain('Pending review');

    Sanctum::actingAs(staffUserWithPermissions(['Admin.Locations']), ['locations:*']);

    expect(includedOfType(getLocationsWithIncludes('reviews'), 'reviews')->pluck('attributes.review_text')->all())
        ->not->toContain('Pending review');
});

it('shows unapproved reviews to staff with the reviews permission', function(): void {
    customerWithHistory(approved: false);
    Sanctum::actingAs(staffUserWithPermissions(['Admin.Locations', 'Admin.Reviews']), ['locations:*']);

    expect(includedOfType(getLocationsWithIncludes('reviews'), 'reviews')->pluck('attributes.review_text')->all())
        ->toContain('Pending review');
});

it('hides menu stock levels from guests and staff without the inventory permission', function(): void {
    $menu = Menu::factory()->create();
    Stock::factory()->create(['stockable_id' => $menu->getKey(), 'stockable_type' => 'menus', 'quantity' => 42]);
    $url = route('igniter.api.menus.show', [$menu->getKey()]).'?'.http_build_query(['include' => 'stocks']);

    expect(includedOfType($this->getJson($url)->assertOk(), 'stocks'))->toBeEmpty();

    Sanctum::actingAs(staffUserWithPermissions(['Admin.Menus']), ['menus:*']);

    expect(includedOfType($this->getJson($url)->assertOk(), 'stocks'))->toBeEmpty();
});

it('shows menu stock levels to staff with the inventory permission', function(): void {
    $menu = Menu::factory()->create();
    Stock::factory()->create(['stockable_id' => $menu->getKey(), 'stockable_type' => 'menus', 'quantity' => 42]);
    Sanctum::actingAs(staffUserWithPermissions(['Admin.Menus', 'Admin.Inventory']), ['menus:*']);

    $response = $this->getJson(route('igniter.api.menus.show', [$menu->getKey()]).'?'.http_build_query(['include' => 'stocks']))
        ->assertOk();

    expect(includedOfType($response, 'stocks')->pluck('attributes.quantity')->all())->toBe([42]);
});

it('hides the order customer from staff without the customers permission', function(): void {
    $customer = Customer::factory()->create();
    $order = Order::factory()->create(['customer_id' => $customer->getKey()]);
    Sanctum::actingAs(staffUserWithPermissions(['Admin.Orders']), ['orders:*']);

    $response = $this->getJson(route('igniter.api.orders.show', [$order->getKey()]).'?'.http_build_query(['include' => 'customer']))
        ->assertOk()
        ->assertJsonPath('data.relationships.customer.data', null);

    expect(includedOfType($response, 'customers'))->toBeEmpty();
});

it('shows the order customer, address and status history to the order customer', function(): void {
    $customer = Customer::factory()->create();
    $address = Address::factory()->create(['customer_id' => $customer->getKey()]);
    $order = Order::factory()->create(['customer_id' => $customer->getKey(), 'address_id' => $address->getKey()]);
    StatusHistory::createHistory(Status::isForOrder()->first(), $order);
    Sanctum::actingAs($customer, ['orders:*']);

    $response = $this->getJson(route('igniter.api.orders.show', [$order->getKey()]).'?'.http_build_query(['include' => 'customer,address,status_history']))
        ->assertOk();

    expect(includedOfType($response, 'customers')->pluck('id')->all())->toBe([(string)$customer->getKey()])
        ->and(includedOfType($response, 'addresses'))->toHaveCount(1)
        ->and(includedOfType($response, 'status_history'))->not->toBeEmpty();
});

function requestedBy(mixed $user): void
{
    request()->setUserResolver(fn(): mixed => $user);
}

it('includes no order customer or address when the order has none', function(): void {
    requestedBy(staffUserWithPermissions(['Admin.Orders', 'Admin.Customers']));
    $order = Order::factory()->create(['customer_id' => null, 'address_id' => null]);

    $transformer = new OrderTransformer;

    expect($transformer->includeCustomer($order))->toBeNull()
        ->and($transformer->includeAddress($order))->toBeNull();
});

it('hides the order address from staff without the orders or customers permission', function(): void {
    requestedBy(staffUserWithPermissions(['Admin.Locations']));
    $customer = Customer::factory()->create();
    $address = Address::factory()->create(['customer_id' => $customer->getKey()]);
    $order = Order::factory()->create(['customer_id' => $customer->getKey(), 'address_id' => $address->getKey()]);

    expect((new OrderTransformer)->includeAddress($order))->toBeInstanceOf(NullResource::class);
});

it('hides guest order status history from requests without a staff member', function(): void {
    requestedBy(null);
    $order = Order::factory()->create(['customer_id' => null]);
    StatusHistory::createHistory(Status::isForOrder()->first(), $order);

    expect((new OrderTransformer)->includeStatusHistory($order)->getData())->toBeEmpty();
});

it('hides reservation status history from another customer', function(): void {
    requestedBy(Customer::factory()->create());
    $reservation = Reservation::factory()->create(['customer_id' => Customer::factory()->create()->getKey()]);
    StatusHistory::createHistory(Status::isForReservation()->first(), $reservation);

    expect((new ReservationTransformer)->includeStatusHistory($reservation)->getData())->toBeEmpty();
});

it('hides customer addresses from staff without the customers permission', function(): void {
    requestedBy(staffUserWithPermissions(['Admin.Orders']));
    $customer = Customer::factory()->create();
    Address::factory()->create(['customer_id' => $customer->getKey()]);

    expect((new CustomerTransformer)->includeAddresses($customer)->getData())->toBeEmpty();
});

function staffAtLocation(Location $location, array $permissions, int $salePermission = 1): User
{
    $user = staffUserWithPermissions($permissions);
    $user->forceFill(['sale_permission' => $salePermission])->save();
    $user->locations()->attach($location->getKey());

    return $user->fresh();
}

it('limits customer orders and reservations to the locations of the staff member', function(bool $enabled): void {
    $location = Location::factory()->create(['location_status' => $enabled]);
    $otherLocation = Location::factory()->create();
    $customer = Customer::factory()->create();
    $order = Order::factory()->create(['customer_id' => $customer->getKey(), 'location_id' => $location->getKey()]);
    Order::factory()->create(['customer_id' => $customer->getKey(), 'location_id' => $otherLocation->getKey()]);
    $reservation = Reservation::factory()->create(['customer_id' => $customer->getKey(), 'location_id' => $location->getKey()]);
    Reservation::factory()->create(['customer_id' => $customer->getKey(), 'location_id' => $otherLocation->getKey()]);
    Sanctum::actingAs(staffAtLocation($location, ['Admin.Customers', 'Admin.Orders', 'Admin.Reservations']), ['customers:*']);

    $response = $this->getJson(route('igniter.api.customers.show', [$customer->getKey()]).'?'.http_build_query(['include' => 'orders,reservations']))
        ->assertOk();

    expect(includedOfType($response, 'orders')->pluck('id')->all())->toBe([(string)$order->getKey()])
        ->and(includedOfType($response, 'reservations')->pluck('id')->all())->toBe([(string)$reservation->getKey()]);
})->with(['enabled location' => true, 'disabled location' => false]);

it('limits customer orders to those assigned to restricted staff', function(): void {
    $location = Location::factory()->create();
    $group = UserGroup::factory()->create();
    $staff = staffAtLocation($location, ['Admin.Customers', 'Admin.Orders'], 3);
    $staff->groups()->attach($group->getKey());
    $customer = Customer::factory()->create();
    $attributes = ['customer_id' => $customer->getKey(), 'location_id' => $location->getKey(), 'assignee_group_id' => $group->getKey()];
    $assigned = Order::factory()->create($attributes + ['assignee_id' => $staff->getKey()]);
    Order::factory()->create($attributes + ['assignee_id' => null]);
    requestedBy($staff->fresh());

    expect((new CustomerTransformer)->includeOrders($customer)->getData()->modelKeys())->toBe([$assigned->getKey()]);
});

it('shows pending reviews only for the locations of the staff member', function(): void {
    $location = Location::factory()->create();
    $otherLocation = Location::factory()->create();
    foreach ([$location, $otherLocation] as $reviewed) {
        Review::factory()->create(['location_id' => $reviewed->getKey(), 'review_status' => 0]);
    }
    requestedBy(staffAtLocation($location, ['Admin.Reviews']));

    expect((new LocationTransformer)->includeReviews($location)->getData())->toHaveCount(1)
        ->and((new LocationTransformer)->includeReviews($otherLocation)->getData())->toBeEmpty();
});

it('shows stock only for the locations of the staff member', function(): void {
    $location = Location::factory()->create();
    $menu = Menu::factory()->create();
    foreach ([[$location, 5], [Location::factory()->create(), 7]] as [$stockLocation, $quantity]) {
        Stock::factory()->create([
            'location_id' => $stockLocation->getKey(),
            'stockable_id' => $menu->getKey(),
            'stockable_type' => $menu->getMorphClass(),
            'quantity' => $quantity,
        ]);
    }
    requestedBy(staffAtLocation($location, ['Admin.Inventory']));

    expect((new MenuTransformer)->includeStocks($menu)->getData()->pluck('quantity')->all())->toBe([5]);
});
