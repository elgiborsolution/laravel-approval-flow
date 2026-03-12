<?php

namespace ESolution\ApprovalFlow\Drivers;

use ESolution\ApprovalFlow\Contracts\ApprovableStateDriver;
use Illuminate\Database\Eloquent\Model;

class EloquentStateDriver implements ApprovableStateDriver
{
    public function getStatus(string $approvableType, string $approvableId): ?string
    {
        $model = $this->resolveModel($approvableType, $approvableId);
        $field = config('approval-flow.default_status_field', 'status_txt');

        return $model?->{$field};
    }

    public function setStatus(string $approvableType, string $approvableId, string $status): void
    {
        $model = $this->resolveModel($approvableType, $approvableId);

        if (! $model) {
            return;
        }

        $field = config('approval-flow.default_status_field', 'status_txt');
        $model->{$field} = $status;
        $model->save();
    }

    protected function resolveModel(string $approvableType, string $approvableId): ?Model
    {
        if (! class_exists($approvableType)) {
            return null;
        }

        /** @var class-string<Model> $approvableType */
        return $approvableType::find($approvableId);
    }
}
