<?php

namespace App\Models\Concerns;

use LogicException;

// For money records: a mistake is corrected with a new row, never by changing an old one.
trait Immutable
{
    protected static function bootImmutable(): void
    {
        $refuse = fn ($model) => throw new LogicException(class_basename($model).' records cannot be changed or deleted.');
        static::updating($refuse);
        static::deleting($refuse);
    }
}
