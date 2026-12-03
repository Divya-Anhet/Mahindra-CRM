<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class MasterData
{
    public function save(Model $model, array $data, User $actor): Model
    {
        return DB::transaction(function () use ($model, $data, $actor) {
            $model = $model->exists
                ? $model->newQuery()->lockForUpdate()->findOrFail($model->getKey())
                : $model->newInstance();

            $fields = $model->getFillable();
            $before = $model->exists ? $model->only($fields) : null;
            $model->fill($data)->save();
            $model->refresh();
            AuditLog::record($actor, $model, $before, $model->only($fields));

            return $model;
        }, 3);
    }
}
