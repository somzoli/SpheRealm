<?php

namespace App\Models\Concerns;

/**
 * For Sushi models that mirror directory objects.
 *
 * The key is the object GUID: a row number would point to a different object
 * as soon as somebody adds or removes one while a dialog is open.
 */
trait MirrorsDirectory
{
    public function getIncrementing()
    {
        return false;
    }

    public function getKeyType()
    {
        return 'string';
    }

    protected function initializeMirrorsDirectory(): void
    {
        $this->incrementing = false;
        $this->keyType = 'string';
    }

    /** Read the rows again after the directory was changed during this request. */
    public static function refreshRows(): void
    {
        static::query()->delete();

        foreach (array_chunk((new static)->getRows(), 100) as $rows) {
            static::insert($rows);
        }
    }
}
