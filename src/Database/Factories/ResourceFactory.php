<?php

declare(strict_types=1);

namespace Igniter\Api\Database\Factories;

use Igniter\Api\Models\Resource;
use Igniter\Flame\Database\Factories\Factory;

class ResourceFactory extends Factory
{
    protected $model = Resource::class;

    public function definition(): array
    {
        return [
            'name' => fake()->sentence(2),
            'endpoint' => fake()->word(),
            'description' => fake()->paragraph(),
            'meta' => [
                'actions' => ['index', 'show', 'store', 'update', 'destroy'],
                'authorization' => [
                    'index' => 'all',
                    'show' => 'admin',
                    'store' => 'admin',
                    'update' => 'admin',
                    'destroy' => 'admin',
                ],
            ],
        ];
    }
}
