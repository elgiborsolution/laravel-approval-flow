<?php

namespace ESolution\ApprovalFlow\Models;

use ESolution\ApprovalFlow\Traits\HasGeneratedColumns;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string|null $tenant_id
 * @property string|null $module
 * @property string $setting_key
 * @property string $setting_value
 * @property string $tenant_key
 * @property string $module_key
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class ApprovalSetting extends Model
{
    use HasGeneratedColumns;
    use HasUuids;

    protected $guarded = ['id'];

    /** @var string[] */
    protected array $generatedColumns = ['tenant_key', 'module_key'];

    protected $casts = [
        'setting_value' => 'string',
    ];

    public function getTable(): string
    {
        return config('approval-flow.table_prefix', 'approval_').'settings';
    }
}
