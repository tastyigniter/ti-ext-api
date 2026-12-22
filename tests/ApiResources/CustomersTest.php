<?php

declare(strict_types=1);

namespace Igniter\Api\Tests\ApiResources;

use Igniter\Api\Models\Token;
use Igniter\Cart\Models\Order;
use Igniter\Flame\Exception\ApplicationException;
use Igniter\User\Actions\RegisterCustomer;
use Igniter\User\Models\Address;
use Igniter\User\Models\Customer;
use Igniter\User\Models\User;
use Laravel\Sanctum\Sanctum;

it('can not update customer aware column', function(): void {
    Sanctum::actingAs($customer = Customer::factory()->create(), ['customers:*']);

    $this
        ->put(route('igniter.api.customers.update', [$customer->getKey()]), [
            'customer_id' => 9999,
            'first_name' => 'Test',
            'last_name' => 'Customer',
            'email' => 'test@example.tld',
            'customer_group_id' => 1,
            'newsletter' => false,
            'status' => false,
        ])
        ->assertOk()
        ->assertJsonPath('data.attributes.full_name', 'Test Customer')
        ->assertJsonMissing(['customer_id' => 9999]);
});

it('cannot self assign customer group or re-enable status', function(): void {
    $customer = Customer::factory()->create([
        'customer_group_id' => 1,
        'status' => true,
    ]);
    Sanctum::actingAs($customer, ['customers:*']);

    $this
        ->put(route('igniter.api.customers.update', [$customer->getKey()]), [
            'first_name' => $customer->first_name,
            'last_name' => $customer->last_name,
            'email' => $customer->email,
            'customer_group_id' => 99,
            'newsletter' => false,
            'status' => false,
        ])
        ->assertOk();

    expect($customer->fresh())
        ->customer_group_id->toBe(1)
        ->status->toBeTrue();
});

it('rejects requests from disabled customers with an existing token', function(): void {
    $customer = Customer::factory()->create(['status' => true]);
    $plainTextToken = Token::createToken($customer, 'poc', ['customers:*'])->plainTextToken;

    Customer::query()->whereKey($customer->getKey())->update(['status' => false]);

    $this
        ->withToken($plainTextToken)
        ->put(route('igniter.api.customers.update', [$customer->getKey()]), [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => $customer->email,
            'customer_group_id' => 1,
            'newsletter' => false,
            'status' => true,
        ])
        ->assertUnauthorized();
});

it('returns only authenticated customer', function(): void {
    Customer::factory()->count(5)->create();
    Sanctum::actingAs($customer = Customer::factory()->create(), ['customers:*']);

    $this
        ->get(route('igniter.api.customers.index'))
        ->assertOk()
        ->assertJsonPath('data.0.attributes.full_name', $customer->full_name)
        ->assertJsonCount(1, 'data');
});

it('can not show unauthenticated customer', function(): void {
    $anotherCustomer = Customer::factory()->create();
    Sanctum::actingAs(Customer::factory()->create(), ['customers:*']);

    $this
        ->get(route('igniter.api.customers.show', [$anotherCustomer->getKey()]))
        ->assertStatus(404);
});

it('returns all customers', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['customers:*']);
    Customer::factory()->count(5)->create();
    $customer = Customer::first();

    $this
        ->get(route('igniter.api.customers.index'))
        ->assertOk()
        ->assertJsonPath('data.0.id', (string)$customer->getKey())
        ->assertJsonPath('data.0.attributes.name', $customer->name)
        ->assertJsonCount(5, 'data');
});

it('shows a customer', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['customers:*']);
    $customer = Customer::factory()->create();

    $this
        ->get(route('igniter.api.customers.show', [$customer->getKey()]))
        ->assertOk()
        ->assertJsonPath('data.id', (string)$customer->getKey())
        ->assertJsonPath('data.attributes.full_name', $customer->full_name);
});

it('shows a customer with addresses relationship', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['customers:*']);
    $customer = Customer::factory()->create();
    $customerAddress = $customer->addresses()->create(['address_1' => '123 Test Address', 'country_id' => 1]);

    $this
        ->get(route('igniter.api.customers.show', [$customer->getKey()]).'?'.http_build_query([
            'include' => 'addresses',
        ]))
        ->assertOk()
        ->assertJsonPath('data.relationships.addresses.data.0.type', 'addresses')
        ->assertJsonPath('included.0.id', (string)$customerAddress->getKey())
        ->assertJsonPath('included.0.attributes.address_1', '123 Test Address');
});

it('shows a customer with orders relationship', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['customers:*']);
    $customer = Customer::factory()->create();
    $customerOrder = $customer->orders()->create(['order_type' => 'collection']);

    $this
        ->get(route('igniter.api.customers.show', [$customer->getKey()]).'?'.http_build_query([
            'include' => 'orders',
        ]))
        ->assertOk()
        ->assertJsonPath('data.relationships.orders.data.0.type', 'orders')
        ->assertJsonPath('included.0.id', (string)$customerOrder->getKey())
        ->assertJsonPath('included.0.attributes.order_type', 'collection');
});

it('shows a customer with reservations relationship', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['customers:*']);
    $customer = Customer::factory()->create();
    $customerReservation = $customer->reservations()->create(['email' => 'user-reservation@example.com']);

    $this
        ->get(route('igniter.api.customers.show', [$customer->getKey()]).'?'.http_build_query([
            'include' => 'reservations',
        ]))
        ->assertOk()
        ->assertJsonPath('data.relationships.reservations.data.0.type', 'reservations')
        ->assertJsonPath('included.0.id', (string)$customerReservation->getKey())
        ->assertJsonPath('included.0.attributes.email', 'user-reservation@example.com');
});

it('creates a customer', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['customers:*']);

    $this
        ->post(route('igniter.api.customers.store'), [
            'first_name' => 'Test',
            'last_name' => 'Customer',
            'email' => 'test@example.tld',
            'customer_group_id' => 1,
            'send_invite' => 1,
            'newsletter' => false,
            'status' => false,
        ])
        ->assertCreated()
        ->assertJsonPath('data.attributes.full_name', 'Test Customer');
});

it('creates a customer as customer', function(): void {
    $customer = Sanctum::actingAs(Customer::factory()->create(), ['customers:*']);

    $customer->currentAccessToken()->shouldReceive('isForCustomer')->andReturnTrue();

    $this
        ->post(route('igniter.api.customers.store'), [
            'first_name' => 'Test',
            'last_name' => 'Customer',
            'email' => 'test@example.tld',
            'customer_group_id' => 1,
            'send_invite' => 1,
            'newsletter' => false,
            'status' => false,
        ])
        ->assertCreated()
        ->assertJsonPath('data.attributes.full_name', 'Test Customer');
});

it('updates a customer', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['customers:*']);
    $customer = Customer::factory()->create();

    $this
        ->put(route('igniter.api.customers.update', [$customer->getKey()]), [
            'first_name' => 'Test',
            'last_name' => 'Customer',
            'email' => 'test@example.tld',
            'customer_group_id' => 1,
            'newsletter' => false,
            'status' => false,
        ])
        ->assertOk()
        ->assertJsonPath('data.attributes.full_name', 'Test Customer');
});

it('deletes a customer', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['customers:*']);
    $customer = Customer::factory()->create();

    $this
        ->delete(route('igniter.api.customers.destroy', [$customer->getKey()]))
        ->assertStatus(204);
});

it('searches customers by name, email, and telephone', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['customers:*']);
    $match = Customer::factory()->create([
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'ada.pos@example.com',
        'telephone' => '07000900000',
    ]);
    Customer::factory()->create([
        'first_name' => 'Grace',
        'last_name' => 'Hopper',
        'email' => 'grace.pos@example.com',
        'telephone' => '07000900001',
    ]);

    $this
        ->get(route('igniter.api.customers.index', ['search' => 'ada.pos@example.com', 'pageLimit' => 20]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', (string)$match->getKey());
});

it('resets email verification and revokes tokens when a customer changes their email address', function(): void {
    $order = Order::factory()->create(['customer_id' => null, 'email' => 'victim@example.com']);
    $customer = Customer::factory()->create(['email' => 'attacker@example.com', 'status' => true, 'is_activated' => true]);
    $plainTextToken = Token::createToken($customer, 'device', ['customers:*'])->plainTextToken;
    $code = $customer->generateEmailVerificationCode();

    $this
        ->withToken($plainTextToken)
        ->patch(route('igniter.api.customers.update', [$customer->getKey()]), [
            'first_name' => $customer->first_name,
            'last_name' => $customer->last_name,
            'email' => 'victim@example.com',
            'newsletter' => false,
        ])
        ->assertOk();

    $customer = $customer->fresh();
    expect($customer->email)->toBe('victim@example.com')
        ->and($customer->hasVerifiedEmail())->toBeFalse()
        ->and($customer->activation_code)->toBeNull()
        ->and($customer->tokens()->count())->toBe(0)
        ->and($order->fresh()->customer_id)->toBeNull()
        ->and(fn() => (new RegisterCustomer)->activate($code))->toThrow(ApplicationException::class)
        ->and($customer->fresh()->hasVerifiedEmail())->toBeFalse()
        ->and($order->fresh()->customer_id)->toBeNull();
});

it('only lets a customer choose their own default address', function(): void {
    Sanctum::actingAs($customer = Customer::factory()->create(), ['customers:*']);
    $own = Address::factory()->create(['customer_id' => $customer->getKey()]);
    $other = Address::factory()->create(['customer_id' => Customer::factory()->create()->getKey()]);
    $payload = ['first_name' => 'Test', 'last_name' => 'Customer', 'email' => $customer->email, 'newsletter' => false];

    $this
        ->patchJson(route('igniter.api.customers.update', [$customer->getKey()]), $payload + ['address_id' => $other->getKey()])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['address_id']);
    expect($customer->fresh()->address_id)->not->toBe($other->getKey());

    $this
        ->patchJson(route('igniter.api.customers.update', [$customer->getKey()]), $payload + ['address_id' => $own->getKey()])
        ->assertOk();
    expect($customer->fresh()->address_id)->toBe($own->getKey());
});
