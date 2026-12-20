<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use LdapRecord\Models\ActiveDirectory\User;
use LdapRecord\Models\Attributes\AccountControl;
use LdapRecord\Models\Attributes\Timestamp;
use LdapRecord\Models\Model;

/** Turns directory objects into the label => count series of the dashboard charts. */
class AdStatistics
{
    /** Attributes the given objects have to be loaded with. */
    public const ATTRIBUTES = [
        'objectclass', 'name', 'whencreated', 'memberof', 'useraccountcontrol', 'accountexpires', 'lockouttime',
        'msds-user-account-control-computed', 'lastlogontimestamp', 'pwdlastset', 'operatingsystem',
    ];

    private const MONTHS = 12;

    private const TOP = 6;

    /** Upper limit in days => label. */
    private const LOGON_AGES = [30 => 'Last 30 days', 90 => '31–90 days', 180 => '91–180 days', PHP_INT_MAX => 'Over 180 days'];

    private const PASSWORD_AGES = [30 => 'Up to 30 days', 90 => '31–90 days', 180 => '91–180 days', 365 => '181–365 days', PHP_INT_MAX => 'Over a year'];

    /**
     * @param  Collection<int, Model>  $users
     * @param  Collection<int, Model>  $computers
     * @param  Collection<int, Model>  $groups
     */
    public static function summarize(Collection $users, Collection $computers, Collection $groups): array
    {
        $enabledUsers = $users->reject(self::isDisabled(...));

        return [
            'totals' => ['Users' => $users->count(), 'Computers' => $computers->count(), 'Groups' => $groups->count()],
            'created' => [
                'Users' => self::createdPerMonth($users),
                'Computers' => self::createdPerMonth($computers),
                'Groups' => self::createdPerMonth($groups),
            ],
            'status' => self::count($users->map(self::status(...)), ['Active', 'Locked', 'Expired', 'Disabled']),
            'logons' => [
                'Users' => self::ages($enabledUsers, 'lastlogontimestamp', self::LOGON_AGES, 'Never'),
                'Computers' => self::ages($computers->reject(self::isDisabled(...)), 'lastlogontimestamp', self::LOGON_AGES, 'Never'),
            ],
            'passwords' => self::ages($enabledUsers, 'pwdlastset', self::PASSWORD_AGES, 'Not set or must change'),
            'systems' => self::systems($computers),
            'groups' => self::largestGroups($groups, $users->concat($computers)->concat($groups)),
        ];
    }

    private static function isDisabled(Model $account): bool
    {
        return ((int) $account->getFirstAttribute('useraccountcontrol') & AccountControl::ACCOUNTDISABLE) !== 0;
    }

    /** Every user has exactly one status, so the bars add up to the number of users. */
    private static function status(User $user): string
    {
        $expires = $user->getAttribute('accountexpires');

        return match (true) {
            self::isDisabled($user) => 'Disabled',
            $expires instanceof Carbon && $expires->isPast() => 'Expired',
            ActiveDirectory::isLocked($user) => 'Locked',
            default => 'Active',
        };
    }

    private static function createdPerMonth(Collection $entries): array
    {
        $months = collect(range(self::MONTHS - 1, 0))
            ->map(fn (int $ago) => now()->startOfMonth()->subMonths($ago)->format('Y-m'))
            ->all();

        return self::count($entries->map(function (Model $entry) {
            $created = $entry->getAttribute('whencreated');

            return $created instanceof Carbon ? $created->copy()->setTimezone(config('app.timezone'))->format('Y-m') : null;
        }), $months);
    }

    /** @param  array<int, string>  $limits */
    private static function ages(Collection $entries, string $attribute, array $limits, string $never): array
    {
        return self::count($entries->map(function (Model $entry) use ($attribute, $limits, $never) {
            // Read raw: LdapRecord converts these dates on users, but not on computers.
            $value = (string) ($entry->getRawAttribute($attribute)[0] ?? '0');
            $date = $value === '0' ? null : (new Timestamp(Timestamp::TYPE_WINDOWS_INT))->toDateTime($value);
            if (! $date instanceof Carbon) {
                return $never;
            }
            $days = $date->diffInDays(now());

            return collect($limits)->first(fn (string $label, int $limit) => $days <= $limit);
        }), [...array_values($limits), $never]);
    }

    private static function systems(Collection $computers): array
    {
        $counts = $computers
            ->countBy(fn (Model $computer) => trim(str_replace(['®', '™'], '', (string) $computer->getFirstAttribute('operatingsystem'))) ?: 'Unknown')
            ->sortDesc();
        $other = $counts->skip(self::TOP)->sum();

        return $counts->take(self::TOP)->all() + ($other ? ['Other' => $other] : []);
    }

    /** Counted from memberOf, because the member attribute of a large group is returned in parts. */
    private static function largestGroups(Collection $groups, Collection $members): array
    {
        $names = $groups->mapWithKeys(fn (Model $group) => [mb_strtolower($group->getDn()) => (string) $group->getFirstAttribute('name')]);

        return $members
            ->flatMap(fn (Model $entry) => array_map(mb_strtolower(...), (array) $entry->getAttribute('memberof')))
            ->countBy()
            ->intersectByKeys($names)
            ->sortDesc()
            ->take(self::TOP)
            ->mapWithKeys(fn (int $count, string $dn) => [$names[$dn] => $count])
            ->all();
    }

    /** Occurrences of the given labels, in their order and including the zeros. */
    private static function count(Collection $values, array $labels): array
    {
        $counts = $values->filter()->countBy();

        return collect($labels)->mapWithKeys(fn (string $label) => [$label => $counts->get($label, 0)])->all();
    }
}
