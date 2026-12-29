<?php

declare(strict_types=1);

namespace Igniter\Api\Tests\ApiResources;

use Igniter\Cart\Models\Menu;
use Igniter\Cart\Models\MenuItemOption;
use Igniter\Cart\Models\MenuOption;
use Igniter\Local\Models\Location;
use Igniter\User\Models\User;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Sanctum\Sanctum;

it('returns all menu item options', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['menu_item_options:*']);
    $menuItemOption = MenuItemOption::first();

    $this
        ->get(route('igniter.api.menu_item_options.index'))
        ->assertOk()
        ->assertJsonPath('data.0.id', (string)$menuItemOption->getKey())
        ->assertJsonPath('data.0.attributes.option_name', $menuItemOption->option_name);
});

it('shows a menu item option', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['menu_item_options:*']);
    $menuItemOption = MenuItemOption::first();

    $this
        ->get(route('igniter.api.menu_item_options.show', [$menuItemOption->getKey()]))
        ->assertOk()
        ->assertJsonPath('data.id', (string)$menuItemOption->getKey())
        ->assertJson(fn(AssertableJson $json): AssertableJson => $json
            ->has('data.attributes.option')
            ->has('data.attributes', fn(AssertableJson $json): AssertableJson => $json
                ->where('option_id', $menuItemOption->option->getKey())
                ->etc(),
            )->etc(),
        );
});

it('shows a menu item option with menu_option_values relationship', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['menu_item_options:*']);
    $menuItemOption = MenuItemOption::first();
    $menuItemOption->menu_option_values()->create(['option_value_id' => 1]);

    $this
        ->get(route('igniter.api.menu_item_options.show', [$menuItemOption->getKey()]).'?'.http_build_query([
            'include' => 'menu_option_values',
        ]))
        ->assertOk()
        ->assertJsonPath('data.relationships.menu_option_values.data.0.type', 'menu_option_values');
});

it('creates a menu item option', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['menu_item_options:*']);
    $menuOption = MenuOption::first();

    $this
        ->post(route('igniter.api.menu_item_options.store'), [
            'menu_id' => 1,
            'option_id' => $menuOption->getKey(),
            'menu_option_values' => [
                ['menu_id' => 1, 'option_id' => 1],
            ],
        ])
        ->assertCreated()
        ->assertJson(fn(AssertableJson $json): AssertableJson => $json
            ->has('data.attributes', fn(AssertableJson $json): AssertableJson => $json
                ->where('option_id', $menuOption->getKey())
                ->etc(),
            ));
});

it('updates a menu item option', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['menu_item_options:*']);
    $menuItemOption = MenuItemOption::first();

    $this
        ->put(route('igniter.api.menu_item_options.update', [$menuItemOption->getKey()]), [
            'option_id' => $menuItemOption->option->getKey(),
        ])
        ->assertOk()
        ->assertJson(fn(AssertableJson $json): AssertableJson => $json
            ->has('data.attributes', fn(AssertableJson $json): AssertableJson => $json
                ->where('option_id', $menuItemOption->option->getKey())
                ->etc(),
            )->etc());
});

it('deletes a menu item option', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['menu_item_options:*']);
    $menuItemOption = MenuItemOption::first();

    $this
        ->delete(route('igniter.api.menu_item_options.destroy', [$menuItemOption->getKey()]))
        ->assertStatus(204);
});

function menuItemOptionAt(?Location $location): MenuItemOption
{
    $menu = Menu::factory()->create();
    if ($location instanceof Location) {
        $menu->locations()->attach($location->getKey());
    }

    return MenuItemOption::create([
        'menu_id' => $menu->getKey(),
        'option_id' => MenuOption::first()->getKey(),
        'priority' => 1,
    ]);
}

function actingAsMenuStaffAt(Location $location, array $attributes = []): User
{
    $user = staffUserWithPermissions(['Admin.Menus']);
    $user->forceFill($attributes)->save();
    $user->locations()->attach($location->getKey());
    Sanctum::actingAs($user->fresh(), ['menu_item_options:*']);

    return $user;
}

it('hides menu item options of other locations from staff', function(): void {
    actingAsMenuStaffAt($location = Location::factory()->create());
    $own = menuItemOptionAt($location);
    $shared = menuItemOptionAt(null);
    $other = menuItemOptionAt(Location::factory()->create());

    $ids = collect($this->getJson(route('igniter.api.menu_item_options.index').'?pageLimit=1000')->assertOk()->json('data'))->pluck('id');

    expect($ids)->not->toContain((string)$other->getKey());
    $this->getJson(route('igniter.api.menu_item_options.show', [$own->getKey()]))->assertOk();
    $this->getJson(route('igniter.api.menu_item_options.show', [$shared->getKey()]))->assertOk();
    $this->getJson(route('igniter.api.menu_item_options.show', [$other->getKey()]))->assertNotFound();
});

it('refuses staff changes to menu item options of other locations', function(): void {
    actingAsMenuStaffAt(Location::factory()->create());
    $other = menuItemOptionAt(Location::factory()->create());

    $this->putJson(route('igniter.api.menu_item_options.update', [$other->getKey()]), [
        'option_id' => $other->option_id,
        'priority' => 9,
    ])->assertNotFound();
    $this->deleteJson(route('igniter.api.menu_item_options.destroy', [$other->getKey()]))->assertNotFound();

    expect($other->fresh()?->priority)->toBe(1);
});

it('refuses to add or move a menu item option to a menu item of another location', function(): void {
    actingAsMenuStaffAt($location = Location::factory()->create());
    $own = menuItemOptionAt($location);
    $other = menuItemOptionAt(Location::factory()->create());

    $this->postJson(route('igniter.api.menu_item_options.store'), [
        'menu_id' => $other->menu_id,
        'option_id' => $own->option_id,
    ])->assertUnprocessable()->assertJsonValidationErrors(['menu_id']);
    $this->putJson(route('igniter.api.menu_item_options.update', [$own->getKey()]), [
        'menu_id' => $other->menu_id,
        'option_id' => $own->option_id,
    ])->assertUnprocessable()->assertJsonValidationErrors(['menu_id']);

    expect($own->fresh()->menu_id)->toBe($own->menu_id)
        ->and(MenuItemOption::where('menu_id', $other->menu_id)->count())->toBe(1);
});

it('lets staff change menu item options of their own location', function(): void {
    actingAsMenuStaffAt($location = Location::factory()->create());
    $own = menuItemOptionAt($location);

    $this->putJson(route('igniter.api.menu_item_options.update', [$own->getKey()]), [
        'menu_id' => $own->menu_id,
        'option_id' => $own->option_id,
        'priority' => 9,
    ])->assertOk();

    expect($own->fresh()->priority)->toBe(9);
});

it('keeps staff limited when their only location is disabled', function(): void {
    actingAsMenuStaffAt($location = Location::factory()->create(['location_status' => false]));
    $own = menuItemOptionAt($location);
    $other = menuItemOptionAt(Location::factory()->create());

    $this->getJson(route('igniter.api.menu_item_options.show', [$own->getKey()]))->assertOk();
    $this->getJson(route('igniter.api.menu_item_options.show', [$other->getKey()]))->assertNotFound();
});

it('does not limit super users to their assigned locations', function(): void {
    actingAsMenuStaffAt(Location::factory()->create(), ['super_user' => true]);
    $other = menuItemOptionAt(Location::factory()->create());

    $this->getJson(route('igniter.api.menu_item_options.show', [$other->getKey()]))->assertOk();
});
