<?php

namespace App;
use App\Models\Settings;
use App\Models\User;
use App\Models\Client;
use App\Models;
use App\Services\ActiveDirectory;
use App\Services\RemoteAccess;
use Exception;
use LdapRecord\Models\ActiveDirectory\Computer;
use LdapRecord\Models\ActiveDirectory\Group;

class Controller
{
    public static function importUsers()
	{
		$admins = Settings::where('option', 'ldap_admin_users')->first();
		(empty($admins->value)) ? throw new Exception('Ldap Admin Group DN missing!') : null;
		$members = (! empty(Group::find($admins->value))) ? Group::find($admins->value)->members()->recursive()->get() : throw new Exception('Ldap Admin Group DN Wrong!');
		$adminusers =  User::get();
		// Collect datas
		foreach ($members as $member) {
			$objectguid = (! empty($member->getConvertedGuid())) ? $member->getConvertedGuid() : null;
			$guids[] = $objectguid;
		}
		// Delete if not exist anymore
		if (! empty($guids)) {
			foreach ($adminusers as $adminuser) {
				(! in_array($adminuser->guid, $guids) && $adminuser->guid) ? User::where('guid', $adminuser->guid)->delete() : null;
			}
		}
		// Store
		foreach ($members as $member) {
			if (!empty($member->objectclass) && !in_array('user', $member->objectclass)) {
				continue;
			}
			$realname = (empty($member->displayname[0])) ? $member->name[0] : $member->displayname[0];
			$email = (! empty($member->mail[0])) ? $member->mail[0] : null;
			$objectguid = (! empty($member->getConvertedGuid())) ? $member->getConvertedGuid() : null;
			$samaccountname = $member->samaccountname[0];
			User::updateOrCreate(
				['guid' => $objectguid],
				[
					'name' => $samaccountname,
					'realname' => $realname,
					'email' => $email,
					'domain' => env('LDAP_CONNECTION', 'LDAP'),
					'guid' => $objectguid,
				]
			);
		}
	}

	public static function importUsersFromGroup($groupName)
	{
		$members = (! empty(Group::find($groupName['name']))) ? Group::find($groupName['name'])->members()->get() : throw new Exception('Ldap group query failed!');
		$adminusers =  User::get();
		// Collect datas
		foreach ($members as $member) {
			$objectguid = (! empty($member->getConvertedGuid())) ? $member->getConvertedGuid() : null;
			$guids[] = $objectguid;
		}
		// Delete if not exist anymore
		/*if (! empty($guids)) {
			foreach ($adminusers as $adminuser) {
				(! in_array($adminuser->guid, $guids) && $adminuser->guid) ? User::where('guid', $adminuser->guid)->delete() : null;
			}
		}*/
		// Store
		foreach ($members as $member) {
			$realname = (empty($member->displayname[0])) ? $member->name[0] : $member->displayname[0];
			$email = (! empty($member->mail[0])) ? $member->mail[0] : null;
			$objectguid = (! empty($member->getConvertedGuid())) ? $member->getConvertedGuid() : null;
			$samaccountname = $member->samaccountname[0];
			User::updateOrCreate(
				['guid' => $objectguid],
				[
					'name' => $samaccountname,
					'realname' => $realname,
					'email' => $email,
					'domain' => env('LDAP_CONNECTION', 'LDAP'),
					'guid' => $objectguid,
				]
			);
		}
	}

	public static function importServers()
	{
		// Set php limits for large datas
		ini_set('memory_limit', '256M');
		ini_set('max_execution_time', '300');
		$group = Settings::where('option', 'ldap_servers')->value('value');
		// Without a computers group every computer joined to the domain is imported
		if (empty($group)) {
			$members = Computer::query()->paginate();
		} else {
			$group = Group::find($group) ?? throw new Exception('Ldap server option wrong!');
			$members = $group->members()->recursive()->get()->filter(fn ($member) => ActiveDirectory::type($member) === 'computer');
		}
		$remote = app(RemoteAccess::class);
		$result = ['imported' => 0, 'unresolved' => []];
		// Store & associate ip
		foreach ($members as $member) {
			$name = $member->getFirstAttribute('name');
			$hostname = $member->getFirstAttribute('dnshostname');
			$ip = $hostname ? $remote->resolve($hostname) : null;
			$type = self::clientType($member->getFirstAttribute('operatingsystem'));
			// Clients imported before the guid was stored are recognized by name
			$client = Client::where('guid', $member->getConvertedGuid())->first()
				?? Client::whereNull('guid')->where('name', $name)->first()
				?? new Client;
			$client->fill([
				'guid' => $member->getConvertedGuid(),
				'name' => $name,
				'hostname' => $hostname,
				'description' => $member->getFirstAttribute('distinguishedname'),
				// Keep what was set by hand when the directory does not know better
				'ip' => $ip ?? $client->ip,
				'type' => $type ?? $client->type ?? 'Unknown',
			])->save();
			$result['imported']++;
			if (empty($client->ip)) {
				$result['unresolved'][] = $name;
			}
		}

		return $result;
	}

	/** Client type from the operatingSystem attribute of a computer. */
	public static function clientType(?string $os): ?string
	{
		$os = strtolower((string) $os);

		return match (true) {
			str_contains($os, 'windows') => 'windows',
			(bool) preg_match('/mac ?os|os x|darwin/', $os) => 'macos',
			(bool) preg_match('/linux|gnu|ubuntu|debian|centos|red ?hat|rhel|fedora|suse|rocky|samba/', $os) => 'linux',
			default => null,
		};
	}
}
