<?php

declare(strict_types=1);

namespace Igniter\Api\Tests\ApiResources;

use Igniter\Admin\Models\Status;
use Igniter\Api\Classes\OrderTotalsCalculator;
use Igniter\Cart\Events\OrderBeforePaymentProcessedEvent;
use Igniter\Cart\Events\OrderPaymentProcessedEvent;
use Igniter\Cart\Models\Menu;
use Igniter\Cart\Models\MenuOption;
use Igniter\Cart\Models\MenuOptionValue;
use Igniter\Cart\Models\Order;
use Igniter\Coupons\Models\Coupon;
use Igniter\Coupons\Models\CouponHistory;
use Igniter\Local\Models\Location;
use Igniter\PayRegister\Models\Payment;
use Igniter\User\Models\Address;
use Igniter\User\Models\Customer;
use Igniter\User\Models\User;
use Igniter\User\Models\UserGroup;
use Igniter\User\Models\UserRole;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

it('returns all orders', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    Order::factory()->count(3)->create();
    $order = Order::first();

    $this
        ->get(route('igniter.api.orders.index'))
        ->assertOk()
        ->assertJsonPath('data.0.id', (string)$order->getKey())
        ->assertJsonPath('data.0.attributes.email', $order->email);
});

it('shows an order', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create();

    $this
        ->get(route('igniter.api.orders.show', [$order->getKey()]))
        ->assertOk()
        ->assertJsonPath('data.id', (string)$order->getKey())
        ->assertJsonPath('data.attributes.email', $order->email);
});

it('shows an order with customer relationship', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create();
    $order->customer()->associate($orderCustomer = Customer::factory()->create(['first_name' => 'Test', 'last_name' => 'User']))->save();

    $this
        ->get(route('igniter.api.orders.show', [$order->getKey()]).'?'.
            http_build_query(['include' => 'customer']))
        ->assertOk()
        ->assertJsonPath('data.relationships.customer.data.type', 'customers')
        ->assertJsonPath('included.0.id', (string)$orderCustomer->getKey())
        ->assertJsonPath('included.0.attributes.full_name', 'Test User');
});

it('shows an order with location relationship', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create();
    $order->location()->associate($orderLocation = Location::factory()->create())->save();

    $this
        ->get(route('igniter.api.orders.show', [$order->getKey()]).'?'.
            http_build_query(['include' => 'location']))
        ->assertOk()
        ->assertJsonPath('data.relationships.location.data.type', 'locations')
        ->assertJsonPath('included.0.id', (string)$orderLocation->getKey())
        ->assertJsonPath('included.0.attributes.location_name', $order->location->location_name);
});

it('shows an order with address relationship', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create();
    $order->address()->associate(
        $orderAddress = Address::factory()->create(['address_1' => '123 Test St', 'country_id' => 123]),
    )->save();

    $this
        ->get(route('igniter.api.orders.show', [$order->getKey()]).'?'.
            http_build_query(['include' => 'address']))
        ->assertOk()
        ->assertJsonPath('data.relationships.address.data.type', 'addresses')
        ->assertJsonPath('included.0.id', (string)$orderAddress->getKey())
        ->assertJsonPath('included.0.attributes.address_1', '123 Test St');
});

it('shows an order with payment_method relationship', function(): void {
    Payment::syncAll();

    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create([
        'payment' => 'cod',
    ]);

    $this
        ->get(route('igniter.api.orders.show', [$order->getKey()]).'?'.
            http_build_query(['include' => 'payment_method']))
        ->assertOk()
        ->assertJsonPath('data.relationships.payment_method.data.type', 'payment_methods')
        ->assertJsonPath('included.0.attributes.code', 'cod');
});

it('shows an order with status relationship', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create();
    $order->status()->associate($orderStatus = Status::isForOrder()->first())->save();

    $this
        ->get(route('igniter.api.orders.show', [$order->getKey()]).'?'.
            http_build_query(['include' => 'status']))
        ->assertOk()
        ->assertJsonPath('data.relationships.status.data.type', 'statuses')
        ->assertJsonPath('included.0.id', (string)$orderStatus->getKey())
        ->assertJsonPath('included.0.attributes.name', $order->status->name);
});

it('shows an order with status_history relationship', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create();
    $orderStatusHistory = $order->status_history()->create(['status_id' => Status::isForOrder()->first()->getKey()]);

    $this
        ->get(route('igniter.api.orders.show', [$order->getKey()]).'?'.
            http_build_query(['include' => 'status_history']))
        ->assertOk()
        ->assertJsonPath('data.relationships.status_history.data.0.type', 'status_history')
        ->assertJsonPath('included.0.id', (string)$orderStatusHistory->getKey())
        ->assertJsonPath('included.0.attributes.status_id', $orderStatusHistory->status_id);
});

it('shows an order with assignee relationship', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create();
    $assignee = User::factory()->create();
    $order->assignee()->associate($assignee)->save();

    $this
        ->get(route('igniter.api.orders.show', [$order->getKey()]).'?'.
            http_build_query(['include' => 'assignee']))
        ->assertOk()
        ->assertJsonPath('data.relationships.assignee.data.type', 'assignee')
        ->assertJsonPath('included.0.id', (string)$assignee->getKey())
        ->assertJsonPath('included.0.attributes.name', $assignee->name);
});

it('shows an order with assignee_group relationship', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create();
    $order->assignee_group()->associate(
        $orderAssigneeGroup = UserGroup::factory()->create(['user_group_name' => 'Test Group']),
    )->save();

    $this
        ->get(route('igniter.api.orders.show', [$order->getKey()]).'?'.
            http_build_query(['include' => 'assignee_group']))
        ->assertOk()
        ->assertJsonPath('data.relationships.assignee_group.data.type', 'assignee_group')
        ->assertJsonPath('included.0.id', (string)$orderAssigneeGroup->getKey())
        ->assertJsonPath('included.0.attributes.user_group_name', 'Test Group');
});

it('creates an order', function(): void {
    Mail::fake();

    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);

    $this
        ->post(route('igniter.api.orders.store'), [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'test-user@domain.tld',
            'telephone' => '1234567890',
            'comment' => '123 Test St',
            'payment' => 'cod',
            'status_id' => Status::isForOrder()->first()->getKey(),
            'order_type' => Location::DELIVERY,
            'processed' => true,
            'address' => [
                'address_1' => '123 Test St',
                'city' => 'Test City',
                'postcode' => '12345',
                'state' => 'Test State',
                'country_id' => '123',
            ],
            'order_menus' => [
                [
                    'id' => 123,
                    'name' => 'foo',
                    'qty' => 1,
                    'price' => '12.23',
                    'subtotal' => '12.23',
                    'comment' => '',
                    'options' => [],
                ],
            ],
            'order_totals' => [
                ['code' => 'subtotal', 'title' => 'Subtotal', 'value' => '12.23'],
                ['code' => 'total', 'title' => 'Total', 'value' => '12.23'],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.attributes.email', 'test-user@domain.tld');
});

it('updates an order', function(): void {
    Mail::fake();

    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create();

    expect($order->order_type)->toBe(Location::DELIVERY);

    $this
        ->put(route('igniter.api.orders.update', [$order->getKey()]), [
            'order_type' => Location::COLLECTION,
        ])
        ->assertOk()
        ->assertJsonPath('data.attributes.order_type', Location::COLLECTION);
});

it('runs the payment processed side effects when staff mark an order processed', function(): void {
    Mail::fake();
    Event::fake([OrderBeforePaymentProcessedEvent::class, OrderPaymentProcessedEvent::class]);

    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create(['processed' => false]);

    $this
        ->patchJson(route('igniter.api.orders.update', [$order->getKey()]), [
            'processed' => 1,
        ])
        ->assertOk();

    expect((bool)$order->fresh()->processed)->toBeTrue();
    Event::assertDispatched(OrderBeforePaymentProcessedEvent::class, fn($event): bool => $event->order->is($order));
    Event::assertDispatched(OrderPaymentProcessedEvent::class, fn($event): bool => $event->order->is($order));
});

it('keeps payment and invoice columns out of a staff order update', function(): void {
    Mail::fake();

    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create(['processed' => false]);
    $hash = $order->hash;

    $this
        ->patchJson(route('igniter.api.orders.update', [$order->getKey()]), [
            'is_processed' => 0,
            'hash' => 'chosen-hash',
            'invoice_prefix' => 'FAKE-',
        ])
        ->assertOk();

    $order = $order->fresh();
    expect((bool)$order->processed)->toBeFalse()
        ->and($order->hash)->toBe($hash)
        ->and($order->invoice_prefix)->not->toBe('FAKE-');
});

it('updates order status', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create();
    $newStatus = Status::isForOrder()->first();

    $this
        ->patch(route('igniter.api.orders.update_status', [$order->getKey()]), [
            'status_id' => $newStatus->getKey(),
        ])
        ->assertOk()
        ->assertJsonPath('data.id', (string)$order->getKey())
        ->assertJsonPath('data.attributes.status_id', $newStatus->getKey());
});

it('updates order status with comment', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create();
    $newStatus = Status::isForOrder()->first();

    $this
        ->patch(route('igniter.api.orders.update_status', [$order->getKey()]), [
            'status_id' => $newStatus->getKey(),
            'status_comment' => 'Ready for collection',
        ])
        ->assertOk()
        ->assertJsonPath('data.attributes.status_id', $newStatus->getKey());
});

it('fails to update order status when status_id is missing', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create();

    $this
        ->patch(route('igniter.api.orders.update_status', [$order->getKey()]), [
            'status_comment' => 'Comment only',
        ])
        ->assertStatus(422);
});

it('can not update order status as customer', function(): void {
    $customer = Sanctum::actingAs(Customer::factory()->create(), ['orders:*']);
    $customer->currentAccessToken()->shouldReceive('isForCustomer')->andReturnTrue();
    $order = Order::factory()->create();
    $newStatus = Status::isForOrder()->first();

    $this
        ->patch(route('igniter.api.orders.update_status', [$order->getKey()]), [
            'status_id' => $newStatus->getKey(),
        ])
        ->assertStatus(403);
});

it('accepts an order', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create();
    $status = Status::factory()->create();
    setting()->set([
        'enable_status_workflow' => true,
        'accepted_order_status' => $status->getKey(),
        'limit_users' => [],
    ]);

    $this
        ->post(route('igniter.api.orders.accept', [$order->getKey()]))
        ->assertOk()
        ->assertJsonPath('data.id', (string)$order->getKey())
        ->assertJsonPath('data.attributes.status_id', $status->getKey());
});

it('accepts an order with delay', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create([
        'order_time' => '12:00:00',
    ]);
    $status = Status::factory()->create();
    setting()->set([
        'enable_status_workflow' => true,
        'accepted_order_status' => $status->getKey(),
        'delay_times' => [
            ['time' => 15, 'comment' => 'Delayed by 15 minutes'],
        ],
        'limit_users' => [],
    ]);

    $this
        ->post(route('igniter.api.orders.accept', [$order->getKey()]), [
            'minutes' => 15,
        ])
        ->assertOk()
        ->assertJsonPath('data.attributes.status_id', $status->getKey());

    expect($order->fresh())
        ->order_time->toBe('12:15:00')
        ->status_history->last()->comment->toBe('Delayed by 15 minutes');
});

it('rejects an order', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create();
    $status = Status::factory()->create();
    setting()->set([
        'enable_status_workflow' => true,
        'rejected_reasons' => [
            ['code' => 'out_of_stock', 'comment' => 'Out of stock', 'status_id' => $status->getKey()],
        ],
        'limit_users' => [],
    ]);

    $this
        ->post(route('igniter.api.orders.reject', [$order->getKey()]), [
            'reason_code' => 'out_of_stock',
        ])
        ->assertOk()
        ->assertJsonPath('data.attributes.status_id', $status->getKey());

    expect($order->fresh()->status_history->last()->comment)->toBe('Out of stock');
});

it('denies accept when status workflow is disabled', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create();
    setting()->set([
        'enable_status_workflow' => false,
    ]);

    $this
        ->post(route('igniter.api.orders.accept', [$order->getKey()]))
        ->assertStatus(403);
});

it('returns 404 when accepting a missing order', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    setting()->set([
        'enable_status_workflow' => true,
        'limit_users' => [],
    ]);

    $this
        ->post(route('igniter.api.orders.accept', [999999]))
        ->assertStatus(404);
});

it('returns 422 when accept fails validation', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create();
    setting()->set([
        'enable_status_workflow' => true,
        'accepted_order_status' => null,
        'limit_users' => [],
    ]);

    $this
        ->post(route('igniter.api.orders.accept', [$order->getKey()]))
        ->assertStatus(422);
});

it('denies reject when status workflow is disabled', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create();
    setting()->set([
        'enable_status_workflow' => false,
    ]);

    $this
        ->post(route('igniter.api.orders.reject', [$order->getKey()]), [
            'reason_code' => 'out_of_stock',
        ])
        ->assertStatus(403);
});

it('returns 404 when rejecting a missing order', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    setting()->set([
        'enable_status_workflow' => true,
        'limit_users' => [],
    ]);

    $this
        ->post(route('igniter.api.orders.reject', [999999]), [
            'reason_code' => 'out_of_stock',
        ])
        ->assertStatus(404);
});

it('returns 422 when reject fails validation', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create();
    setting()->set([
        'enable_status_workflow' => true,
        'rejected_reasons' => [],
        'limit_users' => [],
    ]);

    $this
        ->post(route('igniter.api.orders.reject', [$order->getKey()]), [
            'reason_code' => 'unknown',
        ])
        ->assertStatus(422);
});

it('returns 422 when order totals calculation fails', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);

    $this
        ->post(route('igniter.api.orders.totals'), [
            'location_id' => 999999,
            'order_type' => Location::COLLECTION,
            'order_menus' => [
                ['id' => 1, 'qty' => 1],
            ],
        ])
        ->assertStatus(422);
});

it('calculates order totals with tax', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $location = Location::factory()->create();
    $menu = Menu::factory()->create(['menu_price' => 10]);

    setting()->set([
        'tax_mode' => 1,
        'tax_menu_price' => 1,
        'tax_percentage' => 10,
    ]);

    $response = $this
        ->post(route('igniter.api.orders.totals'), [
            'location_id' => $location->getKey(),
            'order_type' => Location::COLLECTION,
            'order_menus' => [
                [
                    'line_id' => 'line-1',
                    'id' => $menu->getKey(),
                    'qty' => 2,
                    'comment' => '',
                    'options' => [],
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.type', 'order_totals')
        ->json('data.attributes');

    $byCode = collect($response['order_totals'])->keyBy('code');
    expect($response['order_total'])->toEqual(22)
        ->and($response['order_menus'])->toHaveCount(1)
        ->and($response['order_menus'][0]['line_id'])->toBe('line-1')
        ->and((float)$response['order_menus'][0]['price'])->toBe(10.0)
        ->and((float)$response['order_menus'][0]['subtotalWithoutConditions'])->toBe(20.0)
        ->and((float)$response['order_menus'][0]['subtotal'])->toBe(20.0)
        ->and($response['order_menus'][0]['hasConditions'])->toBeFalse()
        ->and($byCode)->toHaveKeys(['subtotal', 'tax', 'total'])
        ->and((float)$byCode['subtotal']['value'])->toBe(20.0)
        ->and((float)$byCode['tax']['value'])->toBe(2.0)
        ->and((float)$byCode['total']['value'])->toBe(22.0)
        ->and($byCode['tax']['is_summable'])->toBeTrue();
});

it('deletes an order', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $order = Order::factory()->create();

    $this
        ->delete(route('igniter.api.orders.destroy', [$order->getKey()]))
        ->assertStatus(204);

    expect(Order::find($order->getKey()))->toBeNull();
});

function enableOrderWorkflow(): Status
{
    $status = Status::factory()->create();
    setting()->set([
        'enable_status_workflow' => true,
        'accepted_order_status' => $status->getKey(),
        'rejected_reasons' => [
            ['code' => 'out_of_stock', 'comment' => 'Out of stock', 'status_id' => $status->getKey()],
        ],
        'limit_users' => [],
    ]);

    return $status;
}

it('does not let a customer accept or reject another customer order', function(string $route, array $data): void {
    enableOrderWorkflow();
    $victim = Customer::factory()->create();
    $order = Order::factory()->create(['customer_id' => $victim->getKey(), 'email' => 'victim@example.com']);
    $statusId = $order->status_id;
    Sanctum::actingAs(Customer::factory()->create(), ['orders:*']);

    $this->postJson(route($route, [$order->getKey()]), $data)
        ->assertForbidden()
        ->assertDontSee('victim@example.com');

    expect($order->fresh()->status_id)->toBe($statusId)
        ->and($order->fresh()->status_history)->toBeEmpty();
})->with([
    'accept' => ['igniter.api.orders.accept', []],
    'reject' => ['igniter.api.orders.reject', ['reason_code' => 'out_of_stock']],
]);

it('does not let a customer accept or reject their own order', function(string $route, array $data): void {
    enableOrderWorkflow();
    $customer = Customer::factory()->create();
    $order = Order::factory()->create(['customer_id' => $customer->getKey()]);
    Sanctum::actingAs($customer, ['orders:*']);

    $this->postJson(route($route, [$order->getKey()]), $data)->assertForbidden();
})->with([
    'accept' => ['igniter.api.orders.accept', []],
    'reject' => ['igniter.api.orders.reject', ['reason_code' => 'out_of_stock']],
]);

it('does not let staff without the orders permission accept or reject orders', function(string $route, array $data): void {
    enableOrderWorkflow();
    $order = Order::factory()->create();
    $role = UserRole::factory()->create(['permissions' => ['Admin.Menus' => 1]]);
    Sanctum::actingAs(User::factory()->for($role, 'role')->create(['super_user' => false]), ['orders:*']);

    $this->postJson(route($route, [$order->getKey()]), $data)->assertForbidden();
})->with([
    'accept' => ['igniter.api.orders.accept', []],
    'reject' => ['igniter.api.orders.reject', ['reason_code' => 'out_of_stock']],
]);

it('does not let staff accept or reject an order outside their assignee scope', function(string $route, array $data): void {
    enableOrderWorkflow();
    $order = Order::factory()->create();
    $order->assignee()->associate(User::factory()->create())->save();
    $role = UserRole::factory()->create(['permissions' => ['Admin.Orders' => 1]]);
    $staff = User::factory()->for($role, 'role')->create(['super_user' => false, 'status' => true, 'sale_permission' => 3]);
    Sanctum::actingAs($staff, ['orders:*']);

    $this->postJson(route($route, [$order->getKey()]), $data)->assertNotFound();
})->with([
    'accept' => ['igniter.api.orders.accept', []],
    'reject' => ['igniter.api.orders.reject', ['reason_code' => 'out_of_stock']],
]);

it('returns 404 when accepting an order with a non-numeric id', function(): void {
    enableOrderWorkflow();
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);

    $this->postJson(route('igniter.api.orders.accept', ['abc']))->assertNotFound();
});

it('ignores staff-only order fields when a customer creates an order', function(): void {
    Mail::fake();

    $customer = Sanctum::actingAs(Customer::factory()->create(), ['orders:*']);
    $staff = User::factory()->superUser()->create();
    $group = UserGroup::factory()->create();
    $status = Status::isForOrder()->get()->last();
    $location = Location::factory()->create();
    $menu = Menu::factory()->create(['menu_price' => 10]);

    $response = $this
        ->post(route('igniter.api.orders.store'), [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'test-user@domain.tld',
            'telephone' => '1234567890',
            'payment' => 'cod',
            'location_id' => $location->getKey(),
            'order_type' => Location::COLLECTION,
            'order_menus' => [['id' => $menu->getKey(), 'qty' => 1]],
            'assignee_id' => $staff->getKey(),
            'assignee_group_id' => $group->getKey(),
            'status_id' => $status->getKey(),
            'processed' => true,
            'hash' => 'chosen-hash',
        ])
        ->assertCreated();

    $order = Order::find($response->json('data.id'));

    expect($order->customer_id)->toBe($customer->getKey())
        ->and($order->assignee_id)->toBeNull()
        ->and($order->assignee_group_id)->toBeNull()
        ->and($order->status_id)->not->toBe($status->getKey())
        ->and((bool)$order->processed)->toBeFalse()
        ->and($order->hash)->not->toBe('chosen-hash');
});

it('ignores staff-only order fields and nested staff records when a customer updates an order', function(): void {
    $customer = Sanctum::actingAs(Customer::factory()->create(), ['orders:*']);
    $staff = User::factory()->create(['email' => 'staff@domain.tld']);
    $order = Order::factory()->create(['customer_id' => $customer->getKey()]);
    $order->assignee()->associate($staff)->save();
    $otherStaff = User::factory()->superUser()->create();
    $passwordHash = $staff->fresh()->password;

    $this
        ->put(route('igniter.api.orders.update', [$order->getKey()]), [
            'assignee_id' => $otherStaff->getKey(),
            'assignee' => ['email' => 'attacker@domain.tld', 'password' => 'Pa$$w0rd!!!'],
            'location' => ['location_name' => 'Changed'],
        ])
        ->assertOk();

    $staff = $staff->fresh();

    expect($order->fresh()->assignee_id)->toBe($staff->getKey())
        ->and($staff->email)->toBe('staff@domain.tld')
        ->and($staff->password)->toBe($passwordHash)
        ->and($order->location->fresh()->location_name)->not->toBe('Changed');
});

it('does not include the assignee or assignee group for customers', function(): void {
    $customer = Sanctum::actingAs(Customer::factory()->create(), ['orders:*']);
    $staff = User::factory()->superUser()->create();
    $staff->resetPassword();
    $order = Order::factory()->create(['customer_id' => $customer->getKey()]);
    $order->assignee()->associate($staff);
    $order->assignee_group()->associate(UserGroup::factory()->create());
    $order->save();

    $response = $this
        ->get(route('igniter.api.orders.show', [$order->getKey()]).'?'.
            http_build_query(['include' => 'assignee,assignee_group']))
        ->assertOk()
        ->assertJsonMissingPath('included')
        ->assertJsonPath('data.relationships.assignee.data', null)
        ->assertJsonPath('data.relationships.assignee_group.data', null);

    expect($response->getContent())
        ->not->toContain('reset_code')
        ->not->toContain($staff->email);
});

it('does not expose staff credentials or reset codes in the assignee include', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $assignee = User::factory()->create();
    $assignee->resetPassword();
    $assignee->getActivationCode();
    $order = Order::factory()->create();
    $order->assignee()->associate($assignee)->save();

    $response = $this
        ->get(route('igniter.api.orders.show', [$order->getKey()]).'?'.
            http_build_query(['include' => 'assignee']))
        ->assertOk()
        ->assertJsonPath('included.0.id', (string)$assignee->getKey())
        ->assertJsonPath('included.0.attributes.email', $assignee->email);

    expect($response->json('included.0.attributes'))->not->toHaveKeys([
        'password', 'remember_token', 'reset_code', 'reset_time', 'activation_code',
    ]);
});

it('does not expose customer credentials or reset codes in the customer include', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $orderCustomer = Customer::factory()->create();
    $orderCustomer->resetPassword();
    $orderCustomer->getActivationCode();
    $order = Order::factory()->create();
    $order->customer()->associate($orderCustomer)->save();

    $response = $this
        ->get(route('igniter.api.orders.show', [$order->getKey()]).'?'.
            http_build_query(['include' => 'customer']))
        ->assertOk()
        ->assertJsonPath('included.0.attributes.email', $orderCustomer->email);

    expect($response->json('included.0.attributes'))->not->toHaveKeys([
        'password', 'remember_token', 'reset_code', 'reset_time', 'activation_code', 'ip_address',
    ]);
});

it('does not let a customer set order prices when creating an order', function(): void {
    Mail::fake();

    Sanctum::actingAs(Customer::factory()->create(), ['orders:*']);
    $location = Location::factory()->create();
    $menu = Menu::factory()->create(['menu_price' => 12]);

    $response = $this
        ->post(route('igniter.api.orders.store'), [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'test-user@domain.tld',
            'telephone' => '1234567890',
            'payment' => 'cod',
            'location_id' => $location->getKey(),
            'order_type' => Location::COLLECTION,
            'order_menus' => [
                [
                    'id' => $menu->getKey(),
                    'name' => 'foo',
                    'qty' => 1,
                    'price' => '0.01',
                    'subtotal' => '0.01',
                    'comment' => '',
                    'options' => [],
                ],
            ],
            'order_totals' => [
                ['code' => 'subtotal', 'title' => 'Subtotal', 'value' => '0.01', 'priority' => 0, 'is_summable' => false],
                ['code' => 'total', 'title' => 'Total', 'value' => '0.01', 'priority' => 999, 'is_summable' => false],
            ],
        ])
        ->assertCreated();

    $order = Order::find($response->json('data.id'));

    $orderMenu = $order->menus()->first();
    $totals = $order->totals()->pluck('value', 'code');

    expect((float)$order->order_total)->toBe(12.0)
        ->and((float)$orderMenu->price)->toBe(12.0)
        ->and((float)$orderMenu->subtotal)->toBe(12.0)
        ->and((float)$totals['subtotal'])->toBe(12.0)
        ->and((float)$totals['total'])->toBe(12.0);
});

it('prices customer order options from the menu', function(): void {
    Mail::fake();

    Sanctum::actingAs(Customer::factory()->create(), ['orders:*']);
    $location = Location::factory()->create();
    $menu = Menu::factory()->create(['menu_price' => 10]);
    $option = MenuOption::factory()->create(['display_type' => 'quantity']);
    $menuOption = $menu->menu_options()->create(['option_id' => $option->getKey()]);
    $optionValue = MenuOptionValue::factory()->create(['option_id' => $option->getKey(), 'price' => 2]);
    $menuOptionValue = $menuOption->menu_option_values()->create(['option_value_id' => $optionValue->getKey()]);

    $response = $this
        ->post(route('igniter.api.orders.store'), [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'test-user@domain.tld',
            'payment' => 'cod',
            'location_id' => $location->getKey(),
            'order_type' => Location::COLLECTION,
            'order_menus' => [[
                'id' => $menu->getKey(),
                'qty' => 2,
                'price' => '0.01',
                'options' => [[
                    'id' => $menuOption->getKey(),
                    'values' => [['id' => $menuOptionValue->getKey(), 'qty' => 3, 'price' => '0']],
                ]],
            ]],
        ])
        ->assertCreated();

    $order = Order::find($response->json('data.id'));
    $orderOption = $order->menu_options()->first();

    expect((float)$order->order_total)->toBe(32.0)
        ->and($order->total_items)->toBe(2)
        ->and((float)$orderOption->order_option_price)->toBe(2.0)
        ->and($orderOption->quantity)->toBe(3);
});

it('rejects a customer order with an unavailable menu item without saving it', function(): void {
    Sanctum::actingAs(Customer::factory()->create(), ['orders:*']);
    $location = Location::factory()->create();
    $menu = Menu::factory()->create(['menu_price' => 12, 'menu_status' => false]);
    $orderCount = Order::count();

    $this
        ->postJson(route('igniter.api.orders.store'), [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'test-user@domain.tld',
            'payment' => 'cod',
            'location_id' => $location->getKey(),
            'order_type' => Location::COLLECTION,
            'order_menus' => [['id' => $menu->getKey(), 'qty' => 1]],
        ])
        ->assertUnprocessable();

    expect(Order::count())->toBe($orderCount);
});

it('requires location and order lines for customer orders', function(): void {
    Sanctum::actingAs(Customer::factory()->create(), ['orders:*']);

    $this
        ->postJson(route('igniter.api.orders.store'), [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'test-user@domain.tld',
            'payment' => 'cod',
            'order_type' => Location::COLLECTION,
            'order_menus' => [['qty' => 0]],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['location_id', 'order_menus.0.id', 'order_menus.0.qty']);
});

it('keeps staff supplied order prices', function(): void {
    Mail::fake();

    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $menu = Menu::factory()->create(['menu_price' => 12]);

    $response = $this
        ->post(route('igniter.api.orders.store'), [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'test-user@domain.tld',
            'payment' => 'cod',
            'order_type' => Location::COLLECTION,
            'order_menus' => [[
                'id' => $menu->getKey(),
                'name' => 'foo',
                'qty' => 1,
                'price' => '5.00',
                'subtotal' => '5.00',
                'comment' => '',
                'options' => [],
            ]],
            'order_totals' => [
                ['code' => 'subtotal', 'title' => 'Subtotal', 'value' => '5.00', 'priority' => 0, 'is_summable' => false],
                ['code' => 'total', 'title' => 'Total', 'value' => '5.00', 'priority' => 999, 'is_summable' => false],
            ],
        ])
        ->assertCreated();

    expect((float)Order::find($response->json('data.id'))->order_total)->toBe(5.0);
});

function customerAddressOrderPayload(Location $location, array $data = []): array
{
    $menu = Menu::factory()->create(['menu_price' => 10]);

    return array_merge([
        'first_name' => 'Test',
        'last_name' => 'User',
        'email' => 'test-user@domain.tld',
        'telephone' => '1234567890',
        'payment' => 'cod',
        'location_id' => $location->getKey(),
        'order_type' => Location::DELIVERY,
        'order_menus' => [['id' => $menu->getKey(), 'qty' => 1]],
    ], $data);
}

it('does not let a customer use another customer address on an order', function(string $orderType): void {
    Mail::fake();
    Payment::syncAll();

    $otherAddress = Address::factory()->create(['customer_id' => Customer::factory()->create()->getKey()]);
    Sanctum::actingAs(Customer::factory()->create(), ['orders:*']);
    $location = Location::factory()->create();

    $response = $this->postJson(route('igniter.api.orders.store'), customerAddressOrderPayload($location, [
        'order_type' => $orderType,
        'address_id' => $otherAddress->getKey(),
    ]));

    if ($orderType === Location::DELIVERY) {
        $response->assertUnprocessable()->assertJsonValidationErrors(['address_id']);
        expect(Order::where('address_id', $otherAddress->getKey())->exists())->toBeFalse();

        return;
    }

    $response->assertCreated()
        ->assertJsonPath('data.attributes.address_id', null)
        ->assertJsonPath('data.attributes.formatted_address', null);
})->with([
    'delivery' => [Location::DELIVERY],
    'collection' => [Location::COLLECTION],
]);

it('lets a customer use their own saved address on a delivery order', function(): void {
    Mail::fake();
    Payment::syncAll();

    $customer = Sanctum::actingAs(Customer::factory()->create(), ['orders:*']);
    $address = Address::factory()->create(['customer_id' => $customer->getKey()]);
    $addressCount = Address::count();

    $response = $this->postJson(route('igniter.api.orders.store'), customerAddressOrderPayload(Location::factory()->create(), [
        'address_id' => $address->getKey(),
        'address' => ['address_1' => '1 Ignored St'],
    ]))->assertCreated();

    expect(Order::find($response->json('data.id'))->address_id)->toBe($address->getKey())
        ->and(Address::count())->toBe($addressCount);
});

it('creates the delivery address for the customer from the submitted fields', function(): void {
    Mail::fake();
    Payment::syncAll();

    $customer = Sanctum::actingAs(Customer::factory()->create(), ['orders:*']);

    $response = $this->postJson(route('igniter.api.orders.store'), customerAddressOrderPayload(Location::factory()->create(), [
        'address' => [
            'address_1' => '1 New St',
            'city' => 'Test City',
            'postcode' => '12345',
            'customer_id' => Customer::factory()->create()->getKey(),
        ],
    ]))->assertCreated();

    $address = Order::find($response->json('data.id'))->address;

    expect($address)->toBeInstanceOf(Address::class)
        ->and($address->customer_id)->toBe($customer->getKey())
        ->and($address->address_1)->toBe('1 New St')
        ->and($customer->fresh()->address_id)->toBe($address->getKey());
});

it('requires an address on a customer delivery order', function(): void {
    Payment::syncAll();

    Sanctum::actingAs(Customer::factory()->create(), ['orders:*']);
    $orderCount = Order::count();

    $this->postJson(route('igniter.api.orders.store'), customerAddressOrderPayload(Location::factory()->create()))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['address', 'address.address_1']);

    expect(Order::count())->toBe($orderCount);
});

it('lets staff set any address on an order', function(): void {
    Mail::fake();

    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $address = Address::factory()->create(['customer_id' => Customer::factory()->create()->getKey()]);

    $response = $this->postJson(route('igniter.api.orders.store'), [
        'first_name' => 'Test',
        'last_name' => 'User',
        'email' => 'test-user@domain.tld',
        'payment' => 'cod',
        'order_type' => Location::DELIVERY,
        'address_id' => $address->getKey(),
        'address' => ['address_1' => '1 Staff St'],
    ])->assertCreated();

    expect(Order::find($response->json('data.id'))->address_id)->toBe($address->getKey());
});

it('requires a payment method the location accepts on a customer order', function(?string $payment, bool $restrictToOther): void {
    Payment::syncAll();

    Sanctum::actingAs(Customer::factory()->create(), ['orders:*']);
    $location = Location::factory()->create();
    if ($restrictToOther) {
        $location->settings()->create(['item' => 'checkout', 'data' => ['payments' => ['stripe']]]);
    }

    $orderCount = Order::count();

    $this->postJson(route('igniter.api.orders.store'), array_filter(customerAddressOrderPayload($location, [
        'order_type' => Location::COLLECTION,
        'payment' => $payment,
    ])))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['payment']);

    expect(Order::count())->toBe($orderCount);
})->with([
    'missing' => [null, false],
    'unknown' => ['doesnotexist', false],
    'not accepted at the location' => ['cod', true],
]);

it('rejects a customer order for an unknown location without a payment error', function(): void {
    Sanctum::actingAs(Customer::factory()->create(), ['orders:*']);
    $menu = Menu::factory()->create(['menu_price' => 10]);

    $response = $this->postJson(route('igniter.api.orders.store'), [
        'first_name' => 'Test',
        'last_name' => 'User',
        'email' => 'test-user@domain.tld',
        'telephone' => '1234567890',
        'payment' => 'cod',
        'location_id' => 999999,
        'order_type' => Location::COLLECTION,
        'order_menus' => [['id' => $menu->getKey(), 'qty' => 1]],
    ])->assertUnprocessable();

    expect($response->json('errors'))->not->toHaveKey('payment');
    expect(Order::query()->count())->toBe(0);
});

it('returns 422, not a server error, for a customer order with a wrong-case order type', function(): void {
    Sanctum::actingAs(Customer::factory()->create(), ['orders:*']);
    $location = Location::factory()->create();
    $menu = Menu::factory()->create(['menu_price' => 10]);

    $this->postJson(route('igniter.api.orders.store'), [
        'first_name' => 'Test',
        'last_name' => 'User',
        'email' => 'test-user@domain.tld',
        'telephone' => '1234567890',
        'payment' => 'cod',
        'location_id' => $location->getKey(),
        'order_type' => 'Delivery',
        'order_menus' => [['id' => $menu->getKey(), 'qty' => 1]],
    ])->assertUnprocessable();

    expect(Order::query()->count())->toBe(0);
});

function customerCouponOrderPayload(Location $location, Menu $menu, string $coupon): array
{
    return [
        'first_name' => 'Test',
        'last_name' => 'User',
        'email' => 'test-user@domain.tld',
        'telephone' => '1234567890',
        'payment' => 'cod',
        'location_id' => $location->getKey(),
        'order_type' => Location::COLLECTION,
        'coupon' => $coupon,
        'order_menus' => [['id' => $menu->getKey(), 'qty' => 1]],
    ];
}

function createSingleUseCoupon(array $attributes = []): Coupon
{
    return Coupon::factory()->create(array_merge([
        'code' => 'ONCE',
        'type' => 'F',
        'discount' => 2,
        'min_total' => 0,
        'status' => 1,
        'validity' => 'forever',
    ], $attributes));
}

it('records coupon history for the customer when a customer order uses a coupon', function(): void {
    Mail::fake();

    $customer = Customer::factory()->create();
    Sanctum::actingAs($customer, ['orders:*']);
    $location = Location::factory()->create();
    $menu = Menu::factory()->create(['menu_price' => 12]);
    $coupon = createSingleUseCoupon(['redemptions' => 1]);

    $response = $this->post(route('igniter.api.orders.store'), customerCouponOrderPayload($location, $menu, 'ONCE'))
        ->assertCreated();

    $history = CouponHistory::where('order_id', $response->json('data.id'))->first();

    expect($history)->not->toBeNull()
        ->and($history->coupon_id)->toBe($coupon->getKey())
        ->and($history->customer_id)->toBe($customer->getKey())
        ->and((float)Order::find($response->json('data.id'))->order_total)->toBe(10.0);
});

it('rejects a second customer order with a single-use coupon without saving it', function(): void {
    Mail::fake();

    Sanctum::actingAs(Customer::factory()->create(), ['orders:*']);
    $location = Location::factory()->create();
    $menu = Menu::factory()->create(['menu_price' => 12]);
    $coupon = createSingleUseCoupon(['redemptions' => 1]);

    $this->post(route('igniter.api.orders.store'), customerCouponOrderPayload($location, $menu, 'ONCE'))
        ->assertCreated();

    $orderCount = Order::count();

    $this->postJson(route('igniter.api.orders.store'), customerCouponOrderPayload($location, $menu, 'ONCE'))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('coupon');

    expect(Order::count())->toBe($orderCount)
        ->and(CouponHistory::where('coupon_id', $coupon->getKey())->count())->toBe(1);
});

it('records no coupon history when the order totals have no coupon line', function(): void {
    Mail::fake();

    Sanctum::actingAs(Customer::factory()->create(), ['orders:*']);
    $location = Location::factory()->create();
    $menu = Menu::factory()->create(['menu_price' => 12]);
    createSingleUseCoupon(['redemptions' => 1]);

    $calculator = mock(OrderTotalsCalculator::class);
    $calculator->shouldReceive('calculate')->once()->andReturn([
        'order_total' => 12.0,
        'order_menus' => [],
        'order_totals' => [
            ['code' => 'subtotal', 'title' => 'Sub Total', 'value' => 12.0, 'priority' => 0, 'is_summable' => false],
            ['code' => 'total', 'title' => 'Order Total', 'value' => 12.0, 'priority' => 999, 'is_summable' => false],
        ],
    ]);
    app()->instance(OrderTotalsCalculator::class, $calculator);

    $response = $this->post(route('igniter.api.orders.store'), customerCouponOrderPayload($location, $menu, 'ONCE'))
        ->assertCreated();

    expect(CouponHistory::where('order_id', $response->json('data.id'))->exists())->toBeFalse();
});

it('rejects a customer order once the customer has used up their coupon redemptions', function(): void {
    Mail::fake();

    $customer = Customer::factory()->create();
    Sanctum::actingAs($customer, ['orders:*']);
    $location = Location::factory()->create();
    $menu = Menu::factory()->create(['menu_price' => 12]);
    $coupon = createSingleUseCoupon(['customer_redemptions' => 1]);
    CouponHistory::create([
        'coupon_id' => $coupon->getKey(),
        'order_id' => Order::factory()->create(['customer_id' => $customer->getKey()])->getKey(),
        'customer_id' => $customer->getKey(),
        'code' => $coupon->code,
        'status' => 1,
    ]);

    $orderCount = Order::count();

    $this->postJson(route('igniter.api.orders.store'), customerCouponOrderPayload($location, $menu, 'ONCE'))
        ->assertUnprocessable();

    $this->postJson(route('igniter.api.orders.totals'), [
        'location_id' => $location->getKey(),
        'order_type' => Location::COLLECTION,
        'order_menus' => [['id' => $menu->getKey(), 'qty' => 1]],
        'coupon' => 'ONCE',
    ])->assertUnprocessable();

    expect(Order::count())->toBe($orderCount);
});

it('does not write to the address nested in an order', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['orders:*']);
    $address = Address::factory()->create(['address_1' => '1 Other St']);
    $order = Order::factory()->create(['order_type' => Location::DELIVERY]);

    $this->patchJson(route('igniter.api.orders.update', [$order->getKey()]), [
        'order_type' => Location::DELIVERY,
        'address_id' => $address->getKey(),
        'address' => ['address_1' => '1 Changed St'],
    ])->assertOk();

    expect($address->fresh()->address_1)->toBe('1 Other St')
        ->and($order->fresh()->address_id)->toBe($address->getKey());
});
