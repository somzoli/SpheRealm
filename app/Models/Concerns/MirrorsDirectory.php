<?php

namespace App\Models\Concerns;

use App\Services\ActiveDirectory;

/**
 * For Sushi models that mirror directory objects.
 *
 * The key is the object GUID: a row number would point to a different object
 * as soon as somebody adds or removes one while a dialog is open.
 */
trait MirrorsDirectory
{
    /** Read every mirrored object from the directory. */
    abstract protected function directoryRows(): array;

    /**
     * Sushi fills a new in-memory table from these rows in every request, and its own
     * file cache never expires: the rows are shared through the cache of the service.
     */
    public function getRows()
    {
        ini_set('memory_limit', '1024M');
        ini_set('max_execution_time', '3000');

        return app(ActiveDirectory::class)->cached('rows.'.class_basename(static::class), fn () => $this->directoryRows());
    }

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
        $all = (new static)->getRows();
        static::query()->delete();

        foreach (array_chunk($all, 100) as $rows) {
            static::insert($rows);
        }
    }
}
