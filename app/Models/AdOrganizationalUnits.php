<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LdapRecord\Models\ActiveDirectory\OrganizationalUnit;

class AdOrganizationalUnits extends Model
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
        'distinguishedname' => 'string',
        'description' => 'string',
        'whencreated' => 'string',
        'whenchanged' => 'string',
        'showinadvancedviewonly' => 'string',
        'objectcategory' => 'string',
        'iscriticalsystemobject' => 'string',
        'gplink' => 'string',
    ];

    protected function directoryRows(): array
    {
        $ous = OrganizationalUnit::query()->paginate()->sortBy('name');
        foreach ($ous as $ou) {
            $oudata[] = [
                'id' => $ou->getConvertedGuid(),
                'name' => $ou->getFirstAttribute('name'),
                'distinguishedname' => $ou->getFirstAttribute('distinguishedname'),
                'description' => $ou->getFirstAttribute('description'),
                'whencreated' => $ou->getFirstAttribute('whencreated'),
                'whenchanged' => $ou->getFirstAttribute('whenchanged'),
                'showinadvancedviewonly' => $ou->getFirstAttribute('showinadvancedviewonly'),
                'objectcategory' => $ou->getFirstAttribute('objectcategory'),
                'iscriticalsystemobject' => $ou->getFirstAttribute('iscriticalsystemobject'),
                'gplink' => $ou->getFirstAttribute('gplink'),
            ];
        }
        return !empty($oudata) ? $oudata : [];
    }
}
