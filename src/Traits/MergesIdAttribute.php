<?php

declare(strict_types=1);

namespace Igniter\Api\Traits;

use Igniter\Flame\Database\Model;

trait MergesIdAttribute
{
    /**
     * @param array<int, string>|null $only Attributes to keep from the model, or null to keep all serialized attributes.
     */
    public function mergesIdAttribute(Model $model, array $data = [], ?array $only = null): array
    {
        $array = $model->toArray();
        if ($only !== null) {
            $array = array_only($array, $only);
        }

        if (array_key_exists($model->getKeyName(), $array)) {
            unset($array[$model->getKeyName()]);
        }

        return array_merge(['id' => $model->getKey()], $array, $data);
    }
}
