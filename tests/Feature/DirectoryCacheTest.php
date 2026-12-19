<?php

namespace Tests\Feature;

use App\Models\AdGroups;
use App\Models\AdOrganizationalUnits;
use App\Models\AdUsers;
use App\Models\Concerns\MirrorsDirectory;
use App\Services\ActiveDirectory;
use Illuminate\Database\Eloquent\Model;
use Sushi\Sushi;
use Tests\TestCase;

/** The mirrored listings are read from the directory once, not in every request. Needs no directory or database. */
class DirectoryCacheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        MirroredObject::$reads = 0;
        $this->nextRequest();
    }

    /** Sushi fills its table when the model boots, once per request. */
    private function nextRequest(): void
    {
        Model::clearBootedModels();
    }

    public function test_rows_are_shared_between_requests(): void
    {
        $this->assertSame('read 1', MirroredObject::query()->value('name'));
        $this->nextRequest();
        $this->assertSame('read 1', MirroredObject::query()->value('name'));
        $this->assertSame(1, MirroredObject::$reads);
    }

    public function test_rows_are_read_again_after_a_change(): void
    {
        MirroredObject::query()->count();
        app(ActiveDirectory::class)->flush();
        MirroredObject::refreshRows();

        $this->assertSame(['read 2'], MirroredObject::query()->pluck('name')->all());
        $this->nextRequest();
        $this->assertSame(['read 2'], MirroredObject::query()->pluck('name')->all());
    }

    public function test_rows_expire(): void
    {
        config(['ldap.cache.ttl' => 120]);
        MirroredObject::query()->count();

        $this->travel(119)->seconds();
        $this->nextRequest();
        MirroredObject::query()->count();
        $this->assertSame(1, MirroredObject::$reads);

        $this->travel(2)->seconds();
        $this->nextRequest();
        MirroredObject::query()->count();
        $this->assertSame(2, MirroredObject::$reads);
    }

    public function test_zero_turns_the_cache_off(): void
    {
        config(['ldap.cache.ttl' => 0]);
        MirroredObject::query()->count();
        $this->nextRequest();
        MirroredObject::query()->count();

        $this->assertSame(2, MirroredObject::$reads);
    }

    public function test_every_listing_uses_the_cache(): void
    {
        foreach ([AdUsers::class, AdGroups::class, AdOrganizationalUnits::class] as $model) {
            $rows = [['id' => 'guid', 'name' => class_basename($model)]];
            app(ActiveDirectory::class)->cached('rows.'.class_basename($model), fn () => $rows);

            $this->assertSame(class_basename($model), $model::query()->sole()->name);
        }
    }
}

class MirroredObject extends Model
{
    use MirrorsDirectory, Sushi {
        MirrorsDirectory::getRows insteadof Sushi;
    }

    public static int $reads = 0;

    protected $schema = ['id' => 'string', 'name' => 'string'];

    protected function directoryRows(): array
    {
        return [['id' => 'guid', 'name' => 'read '.++self::$reads]];
    }
}
