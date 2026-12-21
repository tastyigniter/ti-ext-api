<?php

declare(strict_types=1);

namespace Igniter\Api\Tests\Classes;

use Igniter\Api\Classes\AbstractRepository;
use Igniter\User\Models\Customer;
use Illuminate\Http\Request;
use ReflectionProperty;

/**
 * A long-running worker such as Octane keeps the models' extend callbacks for its whole
 * life. The API's model rules must apply only within the requests that use the repository.
 */
class CustomerRulesRepository extends AbstractRepository
{
    protected ?string $modelClass = Customer::class;

    protected $hidden = ['telephone'];

    public int $savedCount = 0;

    protected function afterSave(): void
    {
        $this->savedCount++;
    }
}

function startRequest(string $uri): void
{
    app()->instance('request', Request::create($uri));
}

function customerExtendCallbackCount(): int
{
    $callbacks = (new ReflectionProperty(Customer::class, 'extendableCallbacks'))->getValue();

    return count($callbacks[Customer::class] ?? []);
}

it('applies the repository rules to query results only in api requests', function(): void {
    $customer = Customer::factory()->create(['telephone' => '5551234']);

    startRequest('/api/customers');
    $repository = new CustomerRulesRepository;
    $record = $repository->find($customer->getKey());

    expect($record->getHidden())->toContain('telephone', 'orders')
        ->and($record->toArray())->not->toHaveKey('telephone');

    $record->fireEvent('model.afterSave');
    expect($repository->savedCount)->toBe(1);

    startRequest('/admin/customers');
    $adminRecord = Customer::find($customer->getKey());

    expect($adminRecord->getHidden())->not->toContain('telephone')->not->toContain('orders')
        ->and($adminRecord->toArray())->toHaveKey('telephone');

    $adminRecord->fireEvent('model.afterSave');
    expect($repository->savedCount)->toBe(1);

    startRequest('/api/customers');
    $nextRepository = new CustomerRulesRepository;
    $nextRecord = $nextRepository->find($customer->getKey());

    expect($nextRecord->getHidden())->toContain('telephone');

    $nextRecord->fireEvent('model.afterSave');
    expect($nextRepository->savedCount)->toBe(1)
        ->and($repository->savedCount)->toBe(1);
});

it('extends the repository model once across requests', function(): void {
    $customer = Customer::factory()->create();

    startRequest('/api/customers');
    (new CustomerRulesRepository)->find($customer->getKey());
    $count = customerExtendCallbackCount();

    foreach (range(1, 3) as $ignored) {
        startRequest('/api/customers');
        (new CustomerRulesRepository)->find($customer->getKey());
        startRequest('/');
        Customer::find($customer->getKey());
    }

    expect(customerExtendCallbackCount())->toBe($count);
});
