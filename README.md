# [SpheRealm]<br>
<img src="images/spherealm_l.png" width="10%" height="100%">
<img src="images/spherealm1.png" width="100%" height="100%">
<img src="images/spherealm2.png" width="100%" height="100%">
<img src="images/spherealm3.png" width="100%" height="100%">
<img src="images/spherealm4.png" width="100%" height="100%">

# About SpheRealm
## Features
- Local and LDAP user authentication
- Role Management
- Store SSH key pairs
- Remote connection to domain computers in the browser: Linux (SSH, password or stored key), Windows (RDP), MacOs (VNC)
- Active Directory Administration
    - Users: create, edit, rename, move, delete, reset password, profile picture, unlock, enable/disable, expiry, group membership
    - Groups: create, edit, rename, move, delete, members
    - Organizational Units: create, edit, rename, move, delete (with content)
    - Domain Computers: create, edit, move, delete, enable/disable, reset account
    - AD Browser: all of the above in a directory tree, with search
    - DNS: forward and reverse zones (create, delete, dynamic updates, aging), A, AAAA, CNAME, MX, TXT, SRV, PTR, NS and SOA records, with automatic PTR records

## Dependencies
- OS: Linux
- nodejs
- npm
- php8.3+ (ldap, gd, exif, mysql, pgsql, cli, common, curl, fpm, intl, mbstring, opcache, readline, xml, xmlrpc, zip, readline, opcache, apcu, sqlite3)
- postgresql (recommended)
- nginx (or apache2)
- With self signed ldap cert: ldap.conf -> 'TLS_REQCERT never' 
  - MacOs: /usr/local/etc/openldap/ldap.conf
  - Linux: /etc/ldap/ldap.conf or /etc/openldap/ldap.conf

## Install
- Create database: create database spherealm;
- Create database user: create user spherealm WITH PASSWORD 'password';
- Grant privileges: grant all privileges on database spherealm to spherealm;
- Clone repository in your webserver root path: git clone URL
- On Linux permissions: chown -R www-data:www-data /clonedfolder
- Copy .env.example as .env: cp .env.example .env
- Edit .env properties: database section, app url
- Init system: ./init.sh (Answer questions and check results). It empties the database, so use it only once. It also installs the services.
- Webserver webroot example: /var/www/SpheRealm/public

- Sign in with the super admin created by init.sh and set up the directory under Settings

## Update
- `./deploy.sh` gets the new version from git and applies it: composer, npm, build, migrations, permissions, caches and services. The panel shows a maintenance page meanwhile, and stays in maintenance mode if a step fails.
- `--no-pull` uses the files as they are, `--no-services` leaves the systemd services alone
- Run it as the owner of the files (it asks for the sudo password for the services), or as root

## Services
- `./install-services.sh` installs and restarts them, init.sh and deploy.sh call it too. They run as the owner of storage/ (set `APP_USER` to change it).
    - `spherealm-scheduler`: `php artisan schedule:work`, sends the scheduled reports
    - `spherealm-gateway`: remote access
- State and log: `systemctl status spherealm-scheduler spherealm-gateway`, `journalctl -u spherealm-scheduler`

## Settings
- LDAP, email (SMTP), logging and remote access are set up in the panel, on the Settings page. "Test connection", "Send test email" and "Check" try the values of the form without saving them.
- Saved settings win over .env. The variables of earlier versions (LDAP_*, MAIL_*, LOG_*, REMOTE_*, GUACD_*, AD_CACHE_TTL) are used until the page is saved for the first time, and can be removed from .env after that.
- Passwords and the gateway key are encrypted with `APP_KEY`: after changing it they have to be entered again.
- Everybody with `View:Settings` can look at the page, changes need the `super_admin` role.
- Local users can sign in when the directory is unreachable. To go back to the values of .env: `php artisan settings:clear ldap` (or mail, log, remote)

## Reporting
- Settings, Reporting: a summary of the directory, DNS, the computers and the users of the panel, sent by email daily, weekly or monthly to any number of recipients. "Preview" shows it, "Send now" or `php artisan report:send` sends it at once.
- The schedule is run by the Laravel scheduler, as the systemd service `spherealm-scheduler` (see Services). Remove the `schedule:run` line from the crontab if you added one before.

## Active Directory administration
- Changes need the `super_admin` role. Others can browse with the view permissions; for the AD Browser grant `View:AdBrowser` (created by `php artisan shield:generate --all`).
- The LDAP account in the settings needs write permission in the directory, and passwords can only be set over LDAPS or StartTLS.
- Listings are cached for 5 minutes (Settings, Active Directory; 0 turns it off). Changes made in the panel are visible immediately; changes made elsewhere after the cache expires or with the Refresh button.

## DNS
- Manages the zones stored in Active Directory over LDAP, so it works with Windows and Samba domain controllers. Changes need the `super_admin` role, others can browse with `View:Dns` (created by `php artisan shield:generate --all`).
- The LDAP account needs write permission on the zones (Domain Admins or DnsAdmins).
- Windows DNS servers read changes from the directory every 3 minutes by default. Samba uses them at once.
- Settings of the DNS servers themselves (forwarders, root hints, scavenging schedule, DNSSEC signing) are not stored in the zones and cannot be changed here. Conditional forwarders, secondary and stub zones are listed and can be deleted.

## Dashboard charts
- New objects, last logon, account status, password age, operating systems and largest groups, read from the directory and cached like the listings.
- Every chart has its own permission (for example `View:AdAccountStatus`). After an update create the new ones: php artisan shield:generate --all --option=permissions --panel=admin

## Remote access
The browser talks to a small gateway (`gateway/server.js`), which uses Apache Guacamole's guacd for SSH, RDP and VNC.
- Generate and save the gateway key in the panel: Settings, Remote access
- Start guacd: docker compose up -d
- Start the gateway: init.sh installs it as a service, for testing use npm run gateway. It reads its settings from the panel, so it needs the `php` command (or its path in `PHP_BINARY`)
- Publish the gateway in the nginx server block of the panel, with HTTPS:
```
location /remote-gateway {
    proxy_pass http://127.0.0.1:8090;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_read_timeout 1h;
    access_log off;
}
```
- Without a reverse proxy set "Address for browsers" to ws://HOST:8090 and "Listens on" to 0.0.0.0 (unencrypted, for testing only)
- The gateway has to keep running: it is the systemd service `spherealm-gateway` (see Services)
- Restart the gateway after changing its settings: systemctl restart spherealm-gateway
- Check the way to the gateway with the "Check" button of the settings, or: `curl -i --http1.1 https://HOST/remote-gateway`
    - 426: it works
    - 502: the gateway is not running
    - 404 or a page of the panel: the nginx block above is missing
- "Which port?" in the same place explains every port and the commands to look them up.
- guacd has to reach the computers on the network. Windows: enable Remote Desktop. MacOs: enable Screen Sharing.
- MacOs with two displays: "All displays", "Display 1" and "Display 2" in the console choose what is shown. The Mac does not tell where its displays are, so they are looked for in the picture; if that is wrong, press "Adjust" and draw around the display. The choice is remembered in the browser for each computer.
- "Import Clients" imports the group set in "Computers group DN", or every computer of the domain when it is empty.

## Test Commands
- Unit and feature tests: php artisan test
- JavaScript tests: npm test
- The Active Directory tests write to the directory and only run with AD_TEST=1. Use a throwaway domain controller, never production.
- DB connection test
``php artisan db:monitor ``
- LDAP test
``php artisan ldap:test ``

## License
- The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
- FilamentPHP: MIT License
- Filament-shield: MIT License
- LdapRecord: MIT License
- Calebporzio/sushi: MIT License
- Spatie/dns: MIT license
- guacamole-common-js, guacamole-lite: Apache License 2.0

## Sources
- Laravel: https://laravel.com/
- Filamentphp: https://filamentphp.com/
- LdapRecord: https://ldaprecord.com/docs/laravel/v3
- Filament-shield: https://github.com/bezhanSalleh/filament-shield
- Calebporzio/sushi: https://github.com/calebporzio/sushi
- Spatie/dns: https://github.com/spatie/dns