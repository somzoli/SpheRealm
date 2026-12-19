<?php

namespace Tests\Unit;

use App\Services\AdStatistics;
use Illuminate\Support\Carbon;
use LdapRecord\Models\ActiveDirectory\Computer;
use LdapRecord\Models\ActiveDirectory\Group;
use LdapRecord\Models\ActiveDirectory\User;
use LdapRecord\Models\Attributes\Timestamp;
use Tests\TestCase;

class AdStatisticsTest extends TestCase
{
    private function entry(string $model, string $name, array $attributes = []): mixed
    {
        $raw = ['dn' => ["CN=$name,DC=lab,DC=test"], 'name' => [$name], 'whencreated' => ['20200101000000.0Z']];
        foreach ($attributes as $key => $value) {
            $raw[$key] = array_map(strval(...), (array) $value);
        }

        return (new $model)->setRawAttributes($raw);
    }

    private function fileTime(string $when): string
    {
        return (string) (new Timestamp(Timestamp::TYPE_WINDOWS_INT))->fromDateTime(Carbon::parse($when));
    }

    public function test_it_summarizes_the_directory(): void
    {
        Carbon::setTestNow('2026-12-31 12:00:00');
        $admins = 'CN=Admins,DC=lab,DC=test';
        $never = (string) Timestamp::WINDOWS_INT_MAX;

        $stats = AdStatistics::summarize(
            collect([
                $this->entry(User::class, 'active', ['useraccountcontrol' => 512, 'accountexpires' => $never, 'lastlogontimestamp' => $this->fileTime('-10 days'), 'pwdlastset' => $this->fileTime('-400 days'), 'memberof' => [$admins], 'whencreated' => '20261201080000.0Z']),
                $this->entry(User::class, 'locked', ['useraccountcontrol' => 512, 'accountexpires' => 0, 'msds-user-account-control-computed' => 16, 'pwdlastset' => 0]),
                $this->entry(User::class, 'expired', ['useraccountcontrol' => 512, 'accountexpires' => $this->fileTime('-1 day'), 'lastlogontimestamp' => $this->fileTime('-200 days'), 'pwdlastset' => $this->fileTime('-60 days')]),
                $this->entry(User::class, 'disabled', ['useraccountcontrol' => 514, 'lockouttime' => 5, 'memberof' => [strtoupper($admins)]]),
            ]),
            collect([
                $this->entry(Computer::class, 'PC1', ['useraccountcontrol' => 4096, 'operatingsystem' => 'Windows® 11 Pro', 'lastlogontimestamp' => $this->fileTime('-45 days')]),
                $this->entry(Computer::class, 'PC2', ['useraccountcontrol' => 4098]),
                ...array_map(fn (int $i) => $this->entry(Computer::class, "L$i", ['useraccountcontrol' => 4098, 'operatingsystem' => "Linux $i"]), range(1, 6)),
            ]),
            collect([$this->entry(Group::class, 'Admins')]),
        );

        $this->assertSame(['Active' => 1, 'Locked' => 1, 'Expired' => 1, 'Disabled' => 1], $stats['status']);
        $this->assertSame([1, 0, 0, 1, 1], array_values($stats['logons']['Users']));
        $this->assertSame([0, 1, 0, 0, 0], array_values($stats['logons']['Computers']));
        $this->assertSame([0, 1, 0, 0, 1, 1], array_values($stats['passwords']));
        $this->assertSame(['Admins' => 2], $stats['groups']);
        $this->assertSame(1, $stats['systems']['Windows 11 Pro']);
        $this->assertSame(8, array_sum($stats['systems']));
        $this->assertSame(2, $stats['systems']['Other']);
        $this->assertCount(12, $stats['created']['Users']);
        $this->assertSame('2026-01', array_key_first($stats['created']['Users']));
        $this->assertSame(1, $stats['created']['Users']['2026-12']);
        $this->assertSame(1, array_sum($stats['created']['Users']));
    }

    public function test_an_empty_directory_has_no_errors(): void
    {
        $stats = AdStatistics::summarize(collect(), collect(), collect());

        $this->assertSame([], $stats['groups']);
        $this->assertSame(0, array_sum($stats['status']));
    }
}
