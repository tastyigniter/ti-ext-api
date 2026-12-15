<?php

declare(strict_types=1);

namespace Igniter\Api\Tests\ApiResources;

use Igniter\Local\Models\Location;
use Igniter\User\Models\Customer;
use Igniter\User\Models\User;
use Igniter\User\Models\UserGroup;
use Igniter\User\Models\UserRole;
use Laravel\Sanctum\Sanctum;

it('returns all users', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['staff:*']);
    $user = User::first();

    $this
        ->get(route('igniter.api.users.index'))
        ->assertOk()
        ->assertJsonPath('data.0.id', (string)$user->getKey())
        ->assertJsonPath('data.0.attributes.name', $user->name);
});

it('shows a user', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['staff:*']);
    $user = User::factory()->create();

    $this
        ->get(route('igniter.api.users.show', [$user->getKey()]))
        ->assertOk()
        ->assertJsonPath('data.id', (string)$user->getKey())
        ->assertJsonPath('data.attributes.name', $user->name)
        ->assertJsonPath('data.attributes.email', $user->email);
});

it('shows a user with groups relationship', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['staff:*']);
    $user = User::factory()->create();
    $userGroup = UserGroup::factory()->create(['user_group_name' => 'Test Group']);
    $user->groups()->attach($userGroup);

    $this
        ->get(route('igniter.api.users.show', [$user->getKey()]).'?'.http_build_query([
            'include' => 'groups',
        ]))
        ->assertOk()
        ->assertJsonPath('data.relationships.groups.data.0.type', 'groups')
        ->assertJsonPath('included.0.id', (string)$userGroup->getKey())
        ->assertJsonPath('included.0.attributes.user_group_name', 'Test Group');
});

it('shows a user with locations relationship', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['staff:*']);
    $user = User::factory()->create();
    $location = Location::factory()->create(['location_name' => 'Test Location']);
    $user->locations()->attach($location);

    $this
        ->get(route('igniter.api.users.show', [$user->getKey()]).'?'.http_build_query([
            'include' => 'locations',
        ]))
        ->assertOk()
        ->assertJsonPath('data.relationships.locations.data.0.type', 'locations')
        ->assertJsonPath('included.0.id', (string)$location->getKey())
        ->assertJsonPath('included.0.attributes.location_name', 'Test Location');
});

it('shows a user with role relationship', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['staff:*']);
    $role = UserRole::factory()->create(['name' => 'Test Role']);
    $user = User::factory()->create(['user_role_id' => $role->getKey()]);

    $this
        ->get(route('igniter.api.users.show', [$user->getKey()]).'?'.http_build_query([
            'include' => 'role',
        ]))
        ->assertOk()
        ->assertJsonPath('data.relationships.role.data.type', 'role')
        ->assertJsonPath('included.0.id', (string)$role->getKey())
        ->assertJsonPath('included.0.attributes.name', 'Test Role');
});

it('creates a user', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['staff:*']);
    $role = UserRole::factory()->create();

    $this
        ->post(route('igniter.api.users.store'), [
            'name' => 'Test User',
            'email' => 'test@example.tld',
            'username' => 'testuser',
            'password' => 'Test@Password123!',
            'password_confirm' => 'Test@Password123!',
            'user_role_id' => $role->getKey(),
            'status' => true,
            'send_invite' => false,
        ])
        ->assertCreated()
        ->assertJsonPath('data.attributes.name', 'Test User')
        ->assertJsonPath('data.attributes.email', 'test@example.tld');
});

it('creates a user fails on validation', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['staff:*']);

    $this
        ->post(route('igniter.api.users.store'), [
            'name' => 'T', // Too short, minimum is 2
            'email' => 'invalid-email', // Invalid email format
        ])
        ->assertStatus(422);
});

it('creates a user fails on missing required fields', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['staff:*']);

    $this
        ->post(route('igniter.api.users.store'))
        ->assertStatus(422);
});

it('creates a user fails on password mismatch', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['staff:*']);
    $role = UserRole::factory()->create();

    $this
        ->post(route('igniter.api.users.store'), [
            'name' => 'Test User',
            'email' => 'test@example.tld',
            'username' => 'testuser',
            'password' => 'Test@Password123!',
            'password_confirm' => 'DifferentPassword123!',
            'user_role_id' => $role->getKey(),
            'status' => true,
            'send_invite' => false,
        ])
        ->assertStatus(422);
});

it('updates a user', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['staff:*']);
    $user = User::factory()->create();
    $role = UserRole::factory()->create();

    $this
        ->put(route('igniter.api.users.update', [$user->getKey()]), [
            'name' => 'Updated User',
            'email' => 'updated@example.tld',
            'username' => 'updateduser',
            'user_role_id' => $role->getKey(),
            'status' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.attributes.name', 'Updated User')
        ->assertJsonPath('data.attributes.email', 'updated@example.tld');
});

it('updates a user password', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['staff:*']);
    $user = User::factory()->create();
    $role = UserRole::factory()->create();

    $this
        ->put(route('igniter.api.users.update', [$user->getKey()]), [
            'name' => 'Updated Name',
            'email' => 'newemail@example.tld',
            'username' => 'newusername',
            'password' => 'New@Password123!',
            'password_confirm' => 'New@Password123!',
            'user_role_id' => $role->getKey(),
            'status' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.attributes.name', 'Updated Name')
        ->assertJsonPath('data.attributes.email', 'newemail@example.tld');
});

it('deletes a user', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['staff:*']);
    $user = User::factory()->create();

    $this
        ->delete(route('igniter.api.users.destroy', [$user->getKey()]))
        ->assertStatus(204);
});

it('cannot mass assign super user via the api', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['staff:*']);
    $role = UserRole::factory()->create();

    $this
        ->post(route('igniter.api.users.store'), [
            'name' => 'Pwned User',
            'email' => 'attacker@example.tld',
            'username' => 'pwned',
            'password' => 'Attack3r!Pass',
            'password_confirm' => 'Attack3r!Pass',
            'user_role_id' => $role->getKey(),
            'status' => true,
            'send_invite' => false,
            'super_user' => true,
        ])
        ->assertCreated();

    expect(User::where('email', 'attacker@example.tld')->first()->isSuperUser())->toBeFalse();
});

it('denies customers with staff abilities from accessing staff endpoints', function(): void {
    Sanctum::actingAs(Customer::factory()->create(), ['staff:*']);

    $this
        ->post(route('igniter.api.users.store'), [
            'name' => 'Pwned User',
            'email' => 'attacker@example.tld',
            'username' => 'pwned',
            'password' => 'Attack3r!Pass',
            'password_confirm' => 'Attack3r!Pass',
            'status' => true,
            'send_invite' => false,
            'super_user' => true,
        ])
        ->assertForbidden();
});

it('hides super users from the list for non super staff', function(): void {
    $staff = actingAsStaffManager();
    $superUser = User::factory()->superUser()->create();

    $ids = collect($this->get(route('igniter.api.users.index'))->assertOk()->json('data'))->pluck('id');

    expect($ids)->toContain((string)$staff->getKey())
        ->and($ids)->not->toContain((string)$superUser->getKey());
});

it('does not show a super user to non super staff', function(): void {
    actingAsStaffManager();
    $superUser = User::factory()->superUser()->create();

    $this
        ->get(route('igniter.api.users.show', [$superUser->getKey()]))
        ->assertNotFound();
});

it('does not let non super staff update a super user', function(): void {
    actingAsStaffManager();
    $superUser = User::factory()->superUser()->create(['email' => 'owner@example.tld']);
    $passwordHash = $superUser->password;

    $this
        ->put(route('igniter.api.users.update', [$superUser->getKey()]), [
            'name' => 'Owner',
            'email' => 'changed@example.tld',
            'username' => 'owner',
            'password' => 'Taken0ver!Pass',
            'password_confirm' => 'Taken0ver!Pass',
        ])
        ->assertNotFound();

    $superUser->refresh();
    expect($superUser->email)->toBe('owner@example.tld')
        ->and($superUser->password)->toBe($passwordHash);
});

it('does not let non super staff delete a super user', function(): void {
    actingAsStaffManager();
    $superUser = User::factory()->superUser()->create();

    $this
        ->delete(route('igniter.api.users.destroy', [$superUser->getKey()]))
        ->assertNotFound();

    expect(User::find($superUser->getKey()))->not->toBeNull();
});

it('ignores role and status changes by non super staff on their own account', function(): void {
    $staff = actingAsStaffManager();
    $roleId = $staff->user_role_id;
    $adminRole = UserRole::factory()->create(['permissions' => ['Admin.Settings' => 1]]);

    $this
        ->put(route('igniter.api.users.update', [$staff->getKey()]), [
            'name' => 'Renamed Staff',
            'email' => $staff->email,
            'username' => $staff->username,
            'user_role_id' => $adminRole->getKey(),
            'status' => false,
            'super_user' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.attributes.name', 'Renamed Staff');

    $staff->refresh();
    expect($staff->user_role_id)->toBe($roleId)
        ->and($staff->status)->toBeTrue()
        ->and($staff->isSuperUser())->toBeFalse();
});

it('ignores role and status when non super staff create a user', function(): void {
    actingAsStaffManager();
    $adminRole = UserRole::factory()->create(['permissions' => ['Admin.Settings' => 1]]);

    $this
        ->post(route('igniter.api.users.store'), [
            'name' => 'New Staff',
            'email' => 'newstaff@example.tld',
            'username' => 'newstaff',
            'password' => 'New@Password123!',
            'password_confirm' => 'New@Password123!',
            'user_role_id' => $adminRole->getKey(),
            'status' => true,
            'super_user' => true,
            'send_invite' => false,
        ])
        ->assertCreated();

    $created = User::firstWhere('email', 'newstaff@example.tld');
    expect($created->user_role_id)->toBeNull()
        ->and($created->isSuperUser())->toBeFalse();
});

it('lets non super staff update other non super staff', function(): void {
    actingAsStaffManager();
    $user = User::factory()->create();

    $this
        ->put(route('igniter.api.users.update', [$user->getKey()]), [
            'name' => 'Updated Staff',
            'email' => $user->email,
            'username' => $user->username,
        ])
        ->assertOk()
        ->assertJsonPath('data.attributes.name', 'Updated Staff');
});

it('lets super users manage super users and assign roles', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['staff:*']);
    $otherSuperUser = User::factory()->superUser()->create();
    $role = UserRole::factory()->create();

    // The index is paginated and the database may hold other users, so read the last page, where the newest user is.
    $lastPage = $this->get(route('igniter.api.users.index'))->assertOk()->json('meta.pagination.total_pages');
    $ids = collect($this->get(route('igniter.api.users.index', ['page' => $lastPage]))->assertOk()->json('data'))->pluck('id');
    expect($ids)->toContain((string)$otherSuperUser->getKey());

    $this
        ->get(route('igniter.api.users.show', [$otherSuperUser->getKey()]))
        ->assertOk();

    $this
        ->put(route('igniter.api.users.update', [$otherSuperUser->getKey()]), [
            'name' => 'Other Owner',
            'email' => 'other-owner@example.tld',
            'username' => 'otherowner',
            'user_role_id' => $role->getKey(),
            'status' => false,
        ])
        ->assertOk();

    $otherSuperUser->refresh();
    expect($otherSuperUser->email)->toBe('other-owner@example.tld')
        ->and($otherSuperUser->user_role_id)->toBe($role->getKey())
        ->and($otherSuperUser->status)->toBeFalse();

    $this
        ->post(route('igniter.api.users.store'), [
            'name' => 'Role Staff',
            'email' => 'rolestaff@example.tld',
            'username' => 'rolestaff',
            'password' => 'New@Password123!',
            'password_confirm' => 'New@Password123!',
            'user_role_id' => $role->getKey(),
            'status' => true,
            'send_invite' => false,
        ])
        ->assertCreated();

    expect(User::firstWhere('email', 'rolestaff@example.tld')->user_role_id)->toBe($role->getKey());

    $this
        ->delete(route('igniter.api.users.destroy', [$otherSuperUser->getKey()]))
        ->assertStatus(204);

    expect(User::find($otherSuperUser->getKey()))->toBeNull();
});

function actingAsStaffManager(): User
{
    $role = UserRole::factory()->create([
        'permissions' => ['Admin.Staffs' => 1, 'Admin.DeleteStaffs' => 1],
    ]);
    $staff = User::factory()->for($role, 'role')->create(['status' => true, 'is_activated' => true]);

    Sanctum::actingAs($staff, ['staff:*']);

    return $staff;
}
