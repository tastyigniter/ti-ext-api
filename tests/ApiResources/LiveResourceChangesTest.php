<?php

declare(strict_types=1);

namespace Igniter\Api\Tests\ApiResources;

use Igniter\Api\Classes\ApiManager;
use Igniter\Api\Models\Resource;
use Igniter\Cart\Models\Menu;
use Illuminate\Routing\RouteCollection;

/**
 * Admins change resources while the application runs. In a long-running worker such as
 * Octane the routes are built once, so each change has to apply from the next request on.
 */
function changeResource(string $endpoint, callable $change): void
{
    $resource = Resource::where('endpoint', $endpoint)->firstOrFail();
    $meta = (array)$resource->meta;
    $resource->meta = $change($meta);
    $resource->save();

    // The request ends: Octane drops scoped instances before the next one.
    app()->forgetScopedInstances();
}

it('gives each request its own api manager', function(): void {
    $manager = resolve(ApiManager::class);

    expect(resolve(ApiManager::class))->toBe($manager);

    app()->forgetScopedInstances();

    expect(resolve(ApiManager::class))->not->toBe($manager);
});

it('applies a changed access rule to the next request', function(): void {
    $this->getJson(route('igniter.api.menus.index'))->assertOk();

    changeResource('menus', function(array $meta): array {
        $meta['authorization']['index'] = 'admin';

        return $meta;
    });

    $this->getJson(route('igniter.api.menus.index'))->assertUnauthorized();
});

it('refuses an action disabled after the routes were built, and answers it again once enabled', function(): void {
    $menuId = Menu::first()->getKey();
    $this->getJson(route('igniter.api.menus.show', [$menuId]))->assertOk();

    changeResource('menus', function(array $meta): array {
        $meta['actions'] = array_values(array_diff($meta['actions'], ['show']));

        return $meta;
    });

    $this->getJson(route('igniter.api.menus.show', [$menuId]))->assertNotFound();
    $this->getJson(route('igniter.api.menus.index'))->assertOk();

    changeResource('menus', function(array $meta): array {
        $meta['actions'][] = 'show';

        return $meta;
    });

    $this->getJson(route('igniter.api.menus.show', [$menuId]))->assertOk();
});

it('refuses a disabled action before asking for a token', function(): void {
    changeResource('orders', function(array $meta): array {
        $meta['actions'] = array_values(array_diff($meta['actions'], ['index']));

        return $meta;
    });

    $this->getJson(route('igniter.api.orders.index'))->assertNotFound();
});

it('refuses a resource no longer registered after the routes were built', function(): void {
    $this->getJson(route('igniter.api.menus.index'))->assertOk();

    // Its extension stops registering it, so the next request removes it when syncing resources.
    $unregister = function(): void {
        unset(static::$registeredResources['menus']);
    };
    $unregister->bindTo(null, Resource::class)();
    app()->forgetScopedInstances();

    try {
        $this->getJson(route('igniter.api.menus.index'))->assertNotFound();
        $this->getJson(route('igniter.api.categories.index'))->assertOk();
    } finally {
        Resource::clearInternalCache();
    }

    expect(Resource::where('endpoint', 'menus')->exists())->toBeFalse();
});

it('builds routes for registered actions that are not enabled', function(): void {
    $resource = Resource::where('endpoint', 'menus')->firstOrFail();
    $resource->meta = array_merge((array)$resource->meta, ['actions' => ['index']]);
    $resource->save();
    app()->forgetInstance(ApiManager::class);

    $router = app('router');
    $router->setRoutes(new RouteCollection);
    ApiManager::registerRoutes();
    $router->getRoutes()->refreshNameLookups();

    expect($router->has('igniter.api.menus.show'))->toBeTrue()
        ->and($router->has('igniter.api.menus.destroy'))->toBeTrue();
});
