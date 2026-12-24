<?php

declare(strict_types=1);

namespace Igniter\Api\Classes;

use Igniter\Api\Traits\GuardsAttributes;
use Igniter\Api\Traits\HasGlobalScopes;
use Igniter\Flame\Database\Model;
use Igniter\Flame\Exception\SystemException;
use Igniter\Flame\Traits\EventEmitter;
use Igniter\Local\Models\Concerns\Locationable;
use Igniter\User\Models\Customer;
use Igniter\User\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model as IlluminateModel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class AbstractRepository
{
    use EventEmitter;
    use GuardsAttributes;
    use HasGlobalScopes;

    protected ?string $modelClass = null;

    /**
     * @var array List of prepared models that require saving.
     */
    protected $modelsToSave = [];

    protected static $locationAwareConfig;

    protected static $customerAwareConfig;

    /**
     * Request attribute holding the repositories in use in the current request, by class.
     */
    public const string ACTIVE_REPOSITORIES_KEY = 'igniter.api.activeRepositories';

    /**
     * @var array<string, bool> Repository and model class pairs whose model extension is
     * registered. Matches the lifetime of the models' extend callbacks, never request data.
     */
    protected static array $extendedModels = [];

    /**
     * @var array<int, string> Attributes and relations a customer token may not write on the repository model.
     */
    protected array $customerGuarded = [];

    /**
     * @var array<int, string> Relations of the repository model that a nested array may write to.
     */
    protected array $nestedRelations = [];

    public function find(int $id, array $attributes = ['*'])
    {
        $model = $this->createModel();
        $query = $this->prepareQuery($model);

        throw_unless(
            $record = $query->find($id, $attributes),
            new NotFoundHttpException(sprintf('Record with identifier [%s] not found.', $id)),
        );

        return $record;
    }

    public function findBy($attribute, $value, array $attributes = ['*'])
    {
        $model = $this->createModel();
        $query = $this->prepareQuery($model);

        return $query->where($attribute, $value)->first($attributes);
    }

    public function findAll(array $options = [])
    {
        $model = $this->createModel();

        if (method_exists($model, 'scopeListFrontEnd') && array_key_exists('pageLimit', $options)) {
            $query = $this->prepareQuery($model);

            return $query->listFrontEnd($options);
        }

        $page = array_get($options, 'page');
        $pageSize = array_get($options, 'pageLimit', 5);

        return $this->paginate($pageSize, $page);
    }

    public function paginate($perPage = null, $page = null, $pageName = 'page', $columns = ['*'])
    {
        $model = $this->createModel();
        $query = $this->prepareQuery($model);

        return $query->paginate($perPage, $columns, $pageName, $page);
    }

    public function create(Model|IlluminateModel $model, array $attributes): Model|IlluminateModel
    {
        $this->fireSystemEvent('api.repository.beforeCreate', [$model, $attributes]);

        $this->modelsToSave = [];
        $this->setModelAttributes($model, $attributes);

        $this->setCustomerAwareAttributes($model);

        DB::transaction(function(): void {
            foreach ($this->modelsToSave as $modelToSave) {
                $modelToSave->save();
            }
        });

        // Reload attributes
        $model->refresh();

        $this->fireSystemEvent('api.repository.afterCreate', [$model, true]);

        return $model;
    }

    public function update($id, array $attributes = [])
    {
        $model = is_numeric($id)
            ? $this->find($id) : $id;

        if (!$model) {
            return $model;
        }

        $this->fireSystemEvent('api.repository.beforeUpdate', [$model, $attributes]);

        $this->modelsToSave = [];
        $this->setModelAttributes($model, $attributes);

        DB::transaction(function(): void {
            foreach ($this->modelsToSave as $modelToSave) {
                $modelToSave->save();
            }
        });

        $this->fireSystemEvent('api.repository.afterUpdate', [$model, true]);

        return $model;
    }

    public function delete(int $id)
    {
        $model = $this->find($id);

        if (!$model) {
            return $model;
        }

        $deleted = $model->delete();

        $this->fireSystemEvent('api.repository.afterDelete', [$model, $deleted]);

        return $model;
    }

    public function getModelClass(): string
    {
        if (is_null($this->modelClass)) {
            throw new SystemException('Missing model on '.static::class);
        }

        return $this->modelClass;
    }

    public function createModel(): Model|IlluminateModel
    {
        $modelClass = $this->getModelClass();

        if (!class_exists('\\'.ltrim($modelClass, '\\'))) {
            throw new SystemException(sprintf('Class %s does NOT exist!', $modelClass));
        }

        $this->prepareModel($modelClass);

        return new $modelClass;
    }

    /**
     * Mark this repository as the active one for its class in the current request and
     * register its model extension once per worker. Request attributes are forgotten
     * with the request, so the rules never reach later admin or storefront requests.
     */
    protected function prepareModel(string $modelClass): void
    {
        $repositoryClass = static::class;

        $activeRepositories = request()->attributes->get(self::ACTIVE_REPOSITORIES_KEY, []);
        $activeRepositories[$repositoryClass] = $this;
        request()->attributes->set(self::ACTIVE_REPOSITORIES_KEY, $activeRepositories);

        $extensionKey = $repositoryClass.'@'.$modelClass;
        if (isset(self::$extendedModels[$extensionKey])) {
            return;
        }

        self::$extendedModels[$extensionKey] = true;

        $modelClass::extend(static function(Model $model) use ($repositoryClass): void {
            $repository = request()->attributes->get(self::ACTIVE_REPOSITORIES_KEY, [])[$repositoryClass] ?? null;
            if ($repository instanceof self) {
                $repository->applyModelRules($model);
            }
        });
    }

    /**
     * Clear the record of models already extended. Call it whenever the models' extend
     * callbacks are cleared, such as when a new application boots.
     */
    public static function clearExtendedModels(): void
    {
        self::$extendedModels = [];
    }

    protected function applyModelRules(Model $model): void
    {
        if ($fillable = $this->getFillable()) {
            $model->mergeFillable($fillable);
        }

        if ($guarded = $this->getGuarded()) {
            $model->mergeGuarded($guarded);
        }

        if ($hidden = $this->getHidden()) {
            $model->setHidden($hidden);
        }

        if ($visible = $this->getVisible()) {
            $model->setVisible($visible);
        }

        $relationKeys = collect($model->getRelationDefinitions())->collapse()->keys();
        if ($relationKeys->isNotEmpty()) {
            $model->makeHidden($relationKeys->toArray());
        }

        $this->extendModel($model);

        $model->bindEvent('model.getAttribute', $this->getModelAttribute(...));
        $model->bindEvent('model.setAttribute', $this->setModelAttribute(...));

        foreach ([
            'beforeCreate', 'afterCreate',
            'beforeUpdate', 'afterUpdate',
            'beforeSave', 'afterSave',
            'beforeDelete', 'afterDelete',
        ] as $method) {
            $model->bindEvent('model.'.$method, function() use ($model, $method): void {
                if (method_exists($this, $method)) {
                    $this->$method($model);
                }
            });
        }
    }

    protected function prepareQuery(Model|IlluminateModel $model)
    {
        /** @var Builder $query */
        $query = $model->newQuery();

        $this->applyScopes($query);

        $this->applyLocationAwareScope($query);

        $this->applyCustomerAwareScope($query);

        $this->extendQuery($query);

        $this->fireSystemEvent('api.repository.extendQuery', [$query]);

        return $query;
    }

    protected function extendQuery(Builder $query) {}

    protected function extendModel(Model $model) {}

    protected function setModelAttributes($model, $saveData)
    {
        $this->modelsToSave[] = $model;

        $singularTypes = ['belongsTo', 'hasOne', 'morphOne'];
        foreach ($saveData as $attribute => $value) {
            if ($attribute === $model->getKeyName() || !$model->isFillable($attribute)) {
                continue;
            }

            if ($attribute === $this->getCustomerAwareColumn() && request()->user() instanceof Customer) {
                continue;
            }

            if ($this->isCustomerGuarded($model, $attribute)) {
                continue;
            }

            $isNested = ($attribute == 'pivot' || (
                $model->hasRelation($attribute) &&
                in_array($model->getRelationType($attribute), $singularTypes)
            ));

            if ($isNested && is_array($value) && !$this->canWriteNested($model, $attribute)) {
                continue;
            }

            if ($isNested && is_array($value) && $model->{$attribute}) {
                $this->setModelAttributes($model->{$attribute}, $value);
            } elseif (!starts_with($attribute, '_')) {
                $model->{$attribute} = $value;
            }
        }
    }

    /**
     * A nested array writes to another record, which the caller may have no permission for,
     * so only the relations listed by the repository are written, on its own model.
     */
    protected function canWriteNested($model, string $attribute): bool
    {
        return in_array($attribute, $this->nestedRelations, true)
            && ($this->modelClass === null || is_a($model, $this->modelClass));
    }

    protected function applyLocationAwareScope($query)
    {
        if (!is_array($config = static::$locationAwareConfig)) {
            return;
        }

        if (!in_array(Locationable::class, class_uses($query->getModel()))) {
            return;
        }

        /** @var User|null $user Staff users carry locations; others resolve to null */
        $user = request()->user();
        $ids = $user?->locations?->where('location_status', true)->pluck('location_id')->all();
        if (empty($ids)) {
            return;
        }

        array_get($config, 'addAbsenceConstraint', true)
            ? $query->whereHasOrDoesntHaveLocation($ids)
            : $query->whereHasLocation($ids);
    }

    protected function applyCustomerAwareScope($query)
    {
        if (!is_array(static::$customerAwareConfig)) {
            return;
        }

        $columnName = $this->getCustomerAwareColumn();
        if ($columnName && $customer = $this->getCustomerAwareUser()) {
            $query->where($columnName, $customer->getKey());
        }
    }

    protected function setCustomerAwareAttributes($model)
    {
        $columnName = $this->getCustomerAwareColumn();
        if ($columnName && $model->getKeyName() !== $columnName && $customer = $this->getCustomerAwareUser()) {
            $model->{$columnName} = $customer->getKey();
        }
    }

    /**
     * @return array<int, string>
     */
    public function getCustomerGuarded(): array
    {
        return $this->customerGuarded;
    }

    protected function isCustomerGuarded($model, string $attribute): bool
    {
        if (!in_array($attribute, $this->getCustomerGuarded(), true)) {
            return false;
        }

        // Only the repository's own model is checked, nested models keep their own rules.
        return request()->user() instanceof Customer
            && $this->modelClass !== null
            && is_a($model, $this->modelClass);
    }

    protected function getCustomerAwareColumn()
    {
        return array_get(static::$customerAwareConfig, 'column', 'customer_id');
    }

    protected function getCustomerAwareUser(): ?Customer
    {
        return ($customer = request()->user()) instanceof Customer ? $customer : null;
    }
}
