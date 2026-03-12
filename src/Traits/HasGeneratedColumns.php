<?php

namespace ESolution\ApprovalFlow\Traits;

/**
 * Strip database-generated columns before Eloquent insert/update
 * to prevent SQLite errors and ensure compatibility across all DB engines.
 *
 * Override $generatedColumns in the model to specify which columns are generated.
 */
trait HasGeneratedColumns
{
    public static function bootHasGeneratedColumns(): void
    {
        static::creating(function ($model) {
            $model->stripGeneratedColumns();
        });

        static::updating(function ($model) {
            $model->stripGeneratedColumns();
        });
    }

    protected function stripGeneratedColumns(): void
    {
        foreach ($this->getGeneratedColumns() as $column) {
            unset($this->attributes[$column]);
        }
    }

    /**
     * @return string[]
     */
    protected function getGeneratedColumns(): array
    {
        return property_exists($this, 'generatedColumns')
            ? $this->generatedColumns
            : [];
    }
}
