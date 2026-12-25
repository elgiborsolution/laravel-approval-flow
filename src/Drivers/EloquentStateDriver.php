<?php

namespace ESolution\ApprovalFlow\Drivers;

use ESolution\ApprovalFlow\Contracts\ApprovableStateDriver;
use ESolution\ApprovalFlow\Support\ApprovableTypes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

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
        // Only allow-listed models (approvable_types / morph map) are ever loaded or written.
        $class = ApprovableTypes::resolve($approvableType);

        if (! $class) {
            Log::warning('ApprovalFlow: approvable type not registered in approvable_types; status not updated', ['type' => $approvableType]);

            return null;
        }

        return $class::find($approvableId);
    }
}
