<?php

namespace App;
use App\Models\Settings;
use App\Models\User;
use App\Models\Client;
use App\Models;
use Exception;
use LdapRecord\Models\ActiveDirectory\Group;
use Spatie\Dns\Dns;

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
		$servers = Settings::where('option', 'ldap_servers')->first();
		$dns = Settings::where('option', 'dns_server')->first();
		(empty($servers->value)) ? throw new Exception('Ldap server option missing!') : null;
		(empty($dns->value)) ? throw new Exception('DNS server option missing!') : null;
		$members = (! empty(Group::find($servers->value))) ? Group::find($servers->value)->members()->get() : throw new Exception('Ldap server option wrong!');
		$servers =  Client::get();
		// Store & associate ip
		foreach ($members as $member) {
			$name = (!empty($member->name[0])) ? $member->name[0] : 'Unknown';
			$full_dns = (!empty($member->dnshostname[0])) ? $member->dnshostname[0] : 'Unknown';
			$type_def = (!empty($member->operatingsystem[0])) ? strtolower($member->operatingsystem[0]) : 'Unknown';
			$description = (!empty($member->distinguishedname[0])) ? $member->distinguishedname[0] : 'Unknown';		
			$ip = (new Dns)->useNameserver($dns->value)->getRecords($full_dns, 'A')[0]->ip();
			if (str_contains($type_def, 'windows')) {
				$type = 'windows';
				$port = '3389';
			} elseif (str_contains($type_def, 'linux')) {
				$type = 'linux';
				$port = '22';
			} else {
				$type = 'Unknown';
				$port = 'Unknown';
			}
			$server = Client::updateOrCreate(
				[
					'name' => $name,
					'ip' => $ip,
					'type' => $type,
					'description' => $description,
					//'port' => $port,
				],
				[
					'name' => $name,
					'ip' => $ip,
					'type' => $type,
					'description' => $description,
					//'port' => $port,
				]
			);
		}
	}
}