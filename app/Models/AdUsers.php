<?php

namespace App\Models;

use App\Services\ActiveDirectory;

//use LdapRecord\Models\Model;
use Illuminate\Database\Eloquent\Model;
use LdapRecord\Models\ActiveDirectory\User;
use Illuminate\Support\Facades\Storage;
use LdapRecord\Models\Attributes\Timestamp;

class AdUsers extends Model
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
        'active' => 'string',
        'locked' => 'string',
        'name' => 'string',
        'samaccountname' => 'string',
        'mail' => 'string',
        'description' => 'string',
        'otherMailbox' => 'string',
        'distinguishedname' => 'string',
        'jpegphoto' => 'string',
        'memberof' => 'string',
        'displayname' => 'string',
        'lastlogon' => 'string',
        'accountexpires' => 'string',
        'userprincipalname' => 'string',
        'uidnumber' => 'string',
        'whenchanged' => 'string',
        'badpwdcount' => 'string',
        'loginshell' => 'string',
    ];

    public static function getExpire($user)
    {
        if ($user->accountExpires === false) {
            return 'No expire set';
        } else if (in_array($user->accountExpires, [0, Timestamp::WINDOWS_INT_MAX], $strict = true)) {
            return 'Never expire';
        } else if ($user->accountExpires->isPast()) {
            return 'Account expired';
        } else {
            return 'Account is not expired';
        }
    }

    public static function getGroups($user)
    {
        $groups = $user->groups()->get();
        foreach ($groups as $group) {
            $data[] =  $group->getName();
        }
        return (!empty($data)) ? implode(",",$data) : null;
    }

    protected function directoryRows(): array
    {
        $users = User::query()->select(['*', 'msds-user-account-control-computed'])->paginate()->sortBy('name');
        foreach ($users as $user) {
            // Store avatar
            $avatar = (! empty($user->getFirstAttribute('jpegphoto'))) ? $user->getFirstAttribute('jpegphoto') : $user->getFirstAttribute('thumbnailPhoto');
            $avatar_exist = !empty($avatar) ? Storage::disk('public')->exists('storage/avatars/'.$user->getFirstAttribute('samaccountname').'.jpeg') : null;
            $avatar_local = $avatar_exist ? Storage::disk('public')->get('storage/avatars/'.$user->getFirstAttribute('samaccountname').'.jpeg') : null;
            $avatar != $avatar_local ? Storage::disk('public')->put('storage/avatars/'.$user->getFirstAttribute('samaccountname').'.jpeg', $avatar) : null;
            $imageurl = !empty($avatar) ? Storage::disk('public')->url('storage/avatars/'.$user->getFirstAttribute('samaccountname').'.jpeg') : null;
            $data[] = [
                'id' => $user->getConvertedGuid(),
                'active' => $user->isEnabled() ? 'True' : 'False',
                'locked' => ActiveDirectory::isLocked($user) ? 'True' : 'False',
                'name' => $user->getFirstAttribute('name'),
                'samaccountname' => $user->getFirstAttribute('samaccountname'),
                'mail' => $user->getFirstAttribute('mail'),
                'description' => $user->getFirstAttribute('description'),
                'otherMailbox' => $user->getFirstAttribute('otherMailbox'),
                'distinguishedname' => $user->getFirstAttribute('distinguishedname'),
                // More data for detail view
                'jpegphoto' => $imageurl,
                'memberof' => !empty($user->memberof) ? nl2br(implode(",\n",$user->memberof)) : null,
                'displayname' => $user->getFirstAttribute('displayname'),
                'lastlogon' => $user->getFirstAttribute('lastlogon'),
                'accountexpires' => self::getExpire($user),
                'userprincipalname' => $user->getFirstAttribute('userprincipalname'),
                'uidnumber' => $user->getFirstAttribute('uidnumber'),
                'whenchanged' => $user->getFirstAttribute('whenchanged'),
                'badpwdcount' => $user->getFirstAttribute('badpwdcount'),
                'loginshell' => $user->getFirstAttribute('loginshell'),
            ];
        }
        return !empty($data) ? $data : [];
    }
}
