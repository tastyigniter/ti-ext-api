<?php

declare(strict_types=1);

namespace Igniter\Api\ApiResources\Repositories;

use Igniter\Api\Classes\AbstractRepository;
use Igniter\Cart\Models\Menu;
use Igniter\Cart\Models\MenuItemOption;
use Igniter\Flame\Database\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model as IlluminateModel;
use Illuminate\Validation\ValidationException;
use Override;

class MenuItemOptionRepository extends AbstractRepository
{
    protected ?string $modelClass = MenuItemOption::class;

    protected $fillable = ['menu_option_values'];

    #[Override]
    public function create(Model|IlluminateModel $model, array $attributes): Model|IlluminateModel
    {
        $this->validateMenuLocation($attributes);

        return parent::create($model, $attributes);
    }

    #[Override]
    public function update($id, array $attributes = [])
    {
        $this->validateMenuLocation($attributes);

        return parent::update($id, $attributes);
    }

    /**
     * Menu item options have no location of their own, they follow their menu item.
     */
    #[Override]
    protected function extendQuery(Builder $query): void
    {
        if ($this->assignedLocationIds() !== []) {
            $query->whereHas('menu', fn($query) => $this->applyLocationScope($query));
        }
    }

    protected function validateMenuLocation(array $attributes): void
    {
        if (!isset($attributes['menu_id']) || $this->assignedLocationIds() === []) {
            return;
        }

        $query = Menu::query();
        $this->applyLocationScope($query);

        if (!$query->whereKey($attributes['menu_id'])->exists()) {
            throw ValidationException::withMessages([
                'menu_id' => [lang('validation.exists', [
                    'attribute' => lang('igniter.cart::default.menus.label_menu_id'),
                ])],
            ]);
        }
    }
}
