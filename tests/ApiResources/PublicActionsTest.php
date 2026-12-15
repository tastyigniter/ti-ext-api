<?php

declare(strict_types=1);

namespace Igniter\Api\Tests\ApiResources;

use Igniter\Api\Models\Token;
use Igniter\Cart\Models\Category;
use Igniter\Cart\Models\Menu;
use Igniter\User\Models\Customer;
use Igniter\User\Models\User;

it('answers a guest without a token on actions open to all', function(): void {
    $this->getJson(route('igniter.api.menus.index'))
        ->assertOk()
        ->assertJsonPath('data.0.id', (string)Menu::first()->getKey());

    $this->getJson(route('igniter.api.categories.show', [Category::first()->getKey()]))
        ->assertOk();
});

it('still asks a guest for a token on actions not open to all', function(): void {
    $this->postJson(route('igniter.api.categories.store'), ['name' => 'Guest category'])
        ->assertUnauthorized();

    $this->getJson(route('igniter.api.orders.index'))
        ->assertUnauthorized();

    expect(Category::where('name', 'Guest category')->exists())->toBeFalse();
});

it('checks a token sent to an action open to all', function(): void {
    $this->withToken('not-a-token')
        ->getJson(route('igniter.api.menus.index'))
        ->assertUnauthorized();
});

it('answers a customer token on actions open to all', function(): void {
    $customer = Customer::factory()->create();
    $token = Token::createToken($customer, 'mobile', ['customers:*'])->plainTextToken;

    $this->withToken($token)
        ->getJson(route('igniter.api.categories.index'))
        ->assertOk();
});

it('keeps a staff token to its abilities on actions open to all', function(): void {
    $staff = User::factory()->superUser()->create();
    $token = Token::createToken($staff, 'reader', ['orders:index'])->plainTextToken;

    $this->withToken($token)
        ->getJson(route('igniter.api.menus.index'))
        ->assertForbidden();
});
