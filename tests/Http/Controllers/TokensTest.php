<?php

declare(strict_types=1);

namespace Igniter\Api\Tests\Http\Controllers;

use Igniter\Api\Http\Controllers\Tokens;
use Igniter\Api\Models\Token;

it('loads tokens page', function(): void {
    actingAsSuperUser()
        ->get(route('igniter.api.tokens'))
        ->assertOk();
});

it('deletes token on tokens page', function(): void {
    $token = Token::factory()->create();

    actingAsSuperUser()
        ->post(route('igniter.api.tokens'), [
            'checked' => [$token->getKey()],
        ], [
            'X-Requested-With' => 'XMLHttpRequest',
            'X-IGNITER-REQUEST-HANDLER' => 'onDelete',
        ])
        ->assertOk();
});

it('requires the api permission for every tokens action', function(): void {
    $controller = new Tokens;

    foreach (['index', 'makeLists', 'onRefresh', 'onBulkAction', 'onDelete'] as $action) {
        expect(callProtectedMethod($controller, 'getRequiredPermissionsForAction', [$action]))
            ->toBe(['Igniter.Api.*']);
    }
});

it('refuses staff without the api permission the token list handlers', function(string $slug, string $handler, array $data): void {
    $token = Token::factory()->create();
    $tokenCount = Token::count();

    $this->actingAs(staffUserWithPermissions(['Admin.Orders']), 'igniter-admin')
        ->post(route('igniter.api.tokens', ['slug' => $slug]), $data, [
            'X-Requested-With' => 'XMLHttpRequest',
            'X-IGNITER-REQUEST-HANDLER' => $handler,
        ])
        ->assertDontSee($token->name);

    expect(Token::count())->toBe($tokenCount)
        ->and(Token::whereKey($token->getKey())->exists())->toBeTrue();
})->with([
    'list refresh' => ['makeLists', 'list::onRefresh', []],
    'bulk delete all' => ['makeLists', 'list::onBulkAction', ['code' => 'delete', 'checked' => ['1'], 'select_all' => '1']],
    'bulk delete on index' => ['', 'list::onBulkAction', ['code' => 'delete', 'checked' => ['1'], 'select_all' => '1']],
]);

it('offers the token bulk delete only to staff with the api permission', function(): void {
    $config = require __DIR__.'/../../../resources/models/token.php';

    expect($config['list']['bulkActions']['delete']['permissions'])->toBe('Igniter.Api.*');
});
