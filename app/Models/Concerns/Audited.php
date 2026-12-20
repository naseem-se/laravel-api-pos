<?php

namespace App\Models\Concerns;

use App\Models\AuditLog;

// Logs changes to the fields a model lists in AUDITED, from whichever
// code path saves it. Bulk query updates do not fire model events.
trait Audited
{
    protected static function bootAudited(): void
    {
        static::updated(function ($model) {
            $before = [];
            $after = [];

            foreach (array_intersect(static::AUDITED, array_keys($model->getChanges())) as $field) {
                $before[$field] = $model->getOriginal($field);
                $after[$field] = $model->getAttribute($field);
            }

            if ($after) {
                if (property_exists($model, 'auditReason') && $model->auditReason) {
                    $after['reason'] = $model->auditReason;
                }
                AuditLog::record('updated', $model, $before, $after);
            }
        });

        static::deleted(fn ($model) => AuditLog::record('deleted', $model, $model->only(static::AUDITED)));
    }
}
