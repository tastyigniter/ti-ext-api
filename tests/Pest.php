<?php

declare(strict_types=1);

use Igniter\User\Models\User;
use Igniter\User\Models\UserRole;
use SamPoyigi\Testbench\TestCase;

uses(TestCase::class)->in(__DIR__);

function callProtectedMethod(object $condition, string $methodName, array $args = []): mixed
{
    $reflection = new ReflectionClass($condition);
    $method = $reflection->getMethod($methodName);

    return $method->invokeArgs($condition, $args);
}

function actingAsSuperUser()
{
    return test()->actingAs(User::factory()->superUser()->create(), 'igniter-admin');
}

function staffUserWithPermissions(array $permissions): User
{
    $role = UserRole::factory()->create(['permissions' => array_fill_keys($permissions, 1)]);

    return User::factory()->for($role, 'role')->create(['super_user' => false, 'is_activated' => true, 'status' => true]);
}
