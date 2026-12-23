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
- Android phones and tablets: enrolled with a QR code, their state and data in the panel
- Remote connection to domain computers in the browser: Linux (SSH, password or stored key), Windows (RDP), MacOs (VNC)
- Agent for Linux, Windows and MacOs: remote access over port 443, processes, services, logs, files, certificates and settings in the browser, with automatic updates
- Active Directory Administration
    - Users: create, edit, rename, move, delete, reset password, profile picture, unlock, enable/disable, expiry, group membership
    - Groups: create, edit, rename, move, delete, members
    - Organizational Units: create, edit, rename, move, delete (with content)
    - Domain Computers: create, edit, move, delete, enable/disable, reset account
    - AD Browser: all of the above in a directory tree, with search
    - Containers, groups and members are picked in the directory tree everywhere, with search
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
    - `spherealm-scheduler`: `php artisan schedule:work`, sends the scheduled reports and updates the stored agents
    - `spherealm-gateway`: remote access and the connections of the agents
- State and log: `systemctl status spherealm-scheduler spherealm-gateway`, `journalctl -u spherealm-scheduler`

## Settings
- LDAP, email (SMTP), logging and remote access are set up in the panel, on the Settings page. "Test connection", "Send test email" and "Check" try the values of the form without saving them.
- Saved settings win over .env. The variables of earlier versions (LDAP_*, MAIL_*, LOG_*, REMOTE_*, GUACD_*, AD_CACHE_TTL) are used until the page is saved for the first time, and can be removed from .env after that.
- Passwords and the gateway key are encrypted with `APP_KEY`: after changing it they have to be entered again.
- Everybody with `View:Settings` can look at the page, changes need the `super_admin` role.
- Local users can sign in when the directory is unreachable. To go back to the values of .env: `php artisan settings:clear ldap` (or mail, log, remote, agent)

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

## Agent
A program on the computers that connects to the panel, so no port has to be open on them and no firewall has to be changed. A click on a device in the list opens its "Agent data", with "Remote control" while the agent is connected. Without an agent it opens the page of the device, which has SSH, RDP or VNC. "Device" on the agent page leads there too.

### Set up
- The gateway has to work (see Remote access). The agents use the same nginx block, `/remote-gateway`, so nothing has to be added.
- Settings, Agents: set the https address of the panel, if the computers reach it by another name. Add the certificate of the issuer, if they do not trust the one of the panel.
- "Download agent": choose the system. The first installer of a system also downloads its Python (20-35 MB) from GitHub to the server. The package contains a key that enrolls computers, so treat it like a password.
- Linux (with systemd) and MacOs: unpack it and run `sudo sh install.sh`. Windows 10 (1803) or later, 64-bit: unpack it and run `install.cmd` as administrator. To remove it: the same with `uninstall`.
- A computer is recognized by its host name, or added as a new one.
- The agent has the rights of the system, so using it needs the `Manage:Agent` permission (custom permission of the role, created by `php artisan shield:generate --all --option=permissions --panel=admin`). Others get the SSH, RDP or VNC button.

### What it can do
- Overview: hardware (with the serial number), system, security (firewall, disk encryption, Secure Boot, antivirus), load, memory, disks, network, battery, displays and who is logged in. What a computer does not tell is left out.
- While the computer is not connected, "Agent data" opens the overview (and the list of apps of a phone) as it was last known, with its time. The agent sends it when it connects and every 15 minutes (phones every hour), and what an administrator looks at is stored too. Only the last one is kept, in the database, and it is deleted with the agent. When the computer is back, the page connects by itself and shows live data.
- Processes (end, pause, priority), services, logs (Event Viewer, journal and /var/log, MacOs system log), files (upload, download, rename, move, delete), certificates, the most used settings, restart and shutdown
- Remote control: the screen, the mouse and the keyboard, without RDP or VNC turned on, or on Linux and MacOs a new terminal. Display, quality, key combinations, typing the clipboard, full screen
- Desktop (RDP, VNC) and terminal (SSH) through the same connection: Remote Desktop, Screen Sharing or the SSH server has to be turned on, but may be closed in the firewall.
- The user of the computer sees a notice on top of the screen with the name of the administrator when somebody opens its files, its screen or a terminal (also Desktop through the agent). It stays until the remote control ends, or after files until the administrator leaves the page. The overview, processes, services, logs, certificates, settings, restart and shutdown are not told. Its text can be changed in the settings. It cannot be turned off; if it cannot be shown, the administrator is told. On Linux everybody who is logged in on a terminal (console or SSH) gets it as a line of text, and a desktop where the window cannot open gets a notification.
- Who did what is written to the log of the gateway (`journalctl -u spherealm-gateway`) and of the computer (`data/agent.log` in the folder of the agent: /opt/spherealm-agent, /Library/SpheRealmAgent, C:\Program Files\SpheRealm Agent).

### Remote control
- Linux and MacOs: choose between Screen and Terminal above the picture; the browser remembers it. Terminal opens a new terminal of the computer, without an SSH server and without touching the desktop. It asks for the name and password of an account of the computer, which needs a password for that.
- Windows: also shows the login screen and the questions of User Account Control. Ctrl+Alt+Del only works if the policy "Disable or enable software Secure Attention Sequence" allows it for services.
- MacOs: somebody at the Mac has to turn on SpheRealmAgent in System Settings, Privacy & Security, under Screen Recording and Accessibility. The page tells its exact path. MacOs asks again after an update of Python. An entry called python3.14 is from an earlier version of the agent and can be removed. The login screen cannot be shown, use the terminal or Desktop (VNC) there.
- Linux with Xorg: the screen needs libXtst (`apt install libxtst6`).
- Linux with Wayland: works where the desktop has the RemoteDesktop portal (GNOME, KDE Plasma), and needs the PipeWire plugin of GStreamer (`apt install gstreamer1.0-pipewire gstreamer1.0-plugins-base`, `dnf install pipewire-gstreamer gstreamer1-plugins-base`). The user of the computer has two minutes to allow it in a window of the desktop, and chooses which displays are shared. GNOME has a switch there, "Allow Remote Interaction", which is off at first: without it the screen can only be looked at, and the user is asked again next time. If the desktop can remember the permission it is not asked again; the token is in `~/.local/state/spherealm-agent` of the user. When the user stops the sharing it ends, and is not started again by itself; GNOME also stops it when the screen is locked. The login screen cannot be shown. GNOME only types characters that are on the keyboard layout of the computer, and leaves out the others.
- Linux without a screen that can be shown (a server, nobody logged in, another Wayland desktop, or the user did not allow it): the terminal opens by itself.
- Characters are typed as text, so the keyboard layouts may differ. What is typed is not written to any log.
- After updating the panel restart the gateway (deploy.sh does it), then the agents update themselves.

### Security
- The agent only connects outwards, with TLS to port 443, checks the certificate of the panel, and refuses an address without encryption.
- It gets a secret when it is enrolled, and signs a JWT with it for every request. A JWT is valid for a minute, and only once. "Remove" in the settings ends its access at once.

### Updates
- On the server: every night (`php artisan agents:update`, or "Check for updates") a new Python of the chosen series is looked for and its checksum is checked. The agent itself comes with the panel (deploy.sh).
- On the computers: they ask for a new version every hour. "Update" or "Update the computers" does it at once, after the end of running sessions. If a new version cannot connect in 5 minutes, the agent goes back to the old one and tells it in the settings. Both can be turned off.

### Good to know
- guacd has to reach the tunnels of the gateway. With the docker-compose.yml of the panel it runs on the network of the server: run `docker compose up -d` again after updating from an earlier version. With Docker Desktop use `docker compose up -d guacd-desktop` and set "This server for guacd" to host.docker.internal.
- MacOs: the folders of the users need Full Disk Access for SpheRealmAgent (see README.txt in the installer), and MacOs may refuse to trust a root certificate without somebody at the computer.

### Android
An app for phones and tablets (Android 8 or later, source in `android/`). It enrolls the device, shows in the panel whether it is connected, and tells about it: hardware, display, system, security (screen lock, security update, encryption, signs of root, USB debugging), battery, memory, storage, network, mobile operator, and the installed apps with where they came from. It can show the screen, but not control the device, and does not read files, messages, the location, the name of the Wi-Fi, the phone number or the IMEI.
- Screen: the administrator asks for it, and the user gets a notification and has to allow it within two minutes, every time (Android asks once more). It can be stopped on the device at any time, and stops when the administrator leaves the page. Only one administrator can look at it. Android may stop it when the device is locked, and what apps protect (banks, passwords) stays black. It needs notifications to be on. Who asked for it is in the log of the gateway.
- It cannot be controlled: Google Play Protect blocks apps that can (they use accessibility) when they are installed from a browser or a file.
- The list of apps is personal data: tell the users about it before the devices are connected. The last list is stored in the panel until the agent is removed. The app also says on its screen what the panel can see.
- The panel builds and signs it. The server needs Java 17 or later (`apt install openjdk-17-jdk-headless`), x86-64 Linux (Google has no build tools for ARM), about 2 GB of free memory for the build and 3 GB of disk.
- Once: `php artisan agents:android --setup` downloads the Android SDK from Google to `storage/app/agents/android/sdk` and accepts its licenses (it asks first). Other places: AGENT_ANDROID_SDK, AGENT_ANDROID_JAVA_HOME, AGENT_ANDROID_GRADLE_HOME.
- `php artisan agents:android` builds it, or "Build now" in Settings, Agents, Android app (runs in the scheduler within a minute). deploy.sh builds it when its source changed; if something is missing it only warns. The first build downloads Gradle and its packages (about 1 GB).
- The first build creates the signing key: `storage/app/agents/android/signing.p12` and its password in `signing.json`. Back up both. Phones only install updates signed with the same key: if it is lost, the build stops, and `--new-key` makes a new one, after which every phone has to remove the app and be connected again.
- Building it by hand also works (`cd android && ./gradlew assembleRelease`, signed with `android/keystore.properties`), then copy it to `storage/app/agents/spherealm-agent.apk`, or set AGENT_ANDROID_APP.
- Settings, Agents, "Connect Android" makes a QR code. The page it opens installs the app and connects it. The app asks before it connects, and can disconnect itself.
- A certificate of an own authority has to be installed on the phone first (Settings, Security, Install a certificate). "Certificate to trust" is not used by phones.
- The user is only notified when an administrator asks for the screen, not when the data of the device is looked at.
- Updates are installed by hand from the same page: the settings show which devices have an old version.
- Allow running in the background (button in the app), otherwise Android may end the connection to save the battery.

## Test Commands
- Unit and feature tests: php artisan test
- JavaScript tests: npm test
- Tests of the agent: python3 -m unittest discover -s tests/agent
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
- xterm.js: MIT License
- python-build-standalone (the Python of the agents): MPL 2.0, Python itself: PSF License

## Sources
- Laravel: https://laravel.com/
- Filamentphp: https://filamentphp.com/
- LdapRecord: https://ldaprecord.com/docs/laravel/v3
- Filament-shield: https://github.com/bezhanSalleh/filament-shield
- Calebporzio/sushi: https://github.com/calebporzio/sushi
- Spatie/dns: https://github.com/spatie/dns