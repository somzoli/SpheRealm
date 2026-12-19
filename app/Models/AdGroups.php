<?php

namespace App\Models;
use LdapRecord\Models\ActiveDirectory\Group;

//use LdapRecord\Models\Model;
use Illuminate\Database\Eloquent\Model;

class AdGroups extends Model
{
    use \Sushi\Sushi, Concerns\MirrorsDirectory {
        Concerns\MirrorsDirectory::getRows insteadof \Sushi\Sushi;
    }

    public static array $objectClasses = [
        'top',
        'person',
        'organizationalperson',
        'user',
    ];

    protected $schema = [
        'id' => 'string',
        'name' => 'string',
        'mail' => 'string',
        'description' => 'string',
        'proxyaddresses' => 'string',
        'distinguishedname' => 'string',
        'whencreated' => 'string',
        'whenchanged' => 'string',
        'member' => 'string',
        'gidnumber' => 'string',
        'iscriticalsystemobject' => 'string',
        'objectcategory' => 'string',
        'objectclass' => 'string',
        'samaccountname' => 'string',
    ];

    protected function directoryRows(): array
    {
        $groups = Group::query()->paginate()->sortBy('name');
        foreach ($groups as $group) {
            $groupdata[] = [
                'id' => $group->getConvertedGuid(),
                'name' => $group->getFirstAttribute('name'),
                'mail' => $group->getFirstAttribute('mail'),
                'description' => $group->getFirstAttribute('description'),
                'proxyaddresses' => $group->getFirstAttribute('proxyaddresses'),
                'distinguishedname' => $group->getFirstAttribute('distinguishedname'),
                // More data for detailed view
                'whencreated' => $group->getFirstAttribute('whencreated'),
                'whenchanged' => $group->getFirstAttribute('whenchanged'),
                'member' => !empty($group->member) ? nl2br(implode(",\n",$group->member)) : null,
                'gidnumber' => $group->getFirstAttribute('gidnumber'),
                'iscriticalsystemobject' => $group->getFirstAttribute('iscriticalsystemobject'),
                'objectcategory' => $group->getFirstAttribute('objectcategory'),
                'objectclass' => !empty($group->objectclass) ? nl2br(implode(",\n",$group->objectclass)) : null,
                'samaccountname' => $group->getFirstAttribute('samaccountname'),
            ];
        }
        return !empty($groupdata) ? $groupdata : [];
    }
}
