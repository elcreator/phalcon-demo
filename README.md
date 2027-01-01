# phalcon-demo
Basic app that I created to demonstrate capabilities of the Phalcon framework v5.
Implemented
- https
- localization
- static page serving
- API
- basic ACL (admin, user, quest)
- user registration and login
- profile
- admin panel

Image based on Ubuntu 20.

Vagrantfile contains scripts that automatically installs
- Nginx
- PHP 7.4
- Phalcon 5.0.4
- MySQL8
- XDebug
- and minor handy or required tools

to the VM.

## Installation
Install Vagrant https://www.vagrantup.com/downloads

`vagrant up`

Add

`192.168.56.37 project.local`

to your /etc/hosts file.

Open https://project.local in your browser. Type `thisisunsafe` on the Chrome error page if Chrome blocks self-signed certificate.

Use `vagrant ssh` to use sudo.

Use `ssh://127.0.0.1:2222` login: `project` password: `project` for regular tasks like the code deployment.

DB can be accessed via `jdbc:mysql://192.168.56.37:3306/project` login: `project` password: `project`

It's seeded with the next user records:

admin@project.local / Password

tester1@project.local / tester1

## Administrators

The admin role is stored in the database, in `user.is_admin`. The seed gives it to the first user. To give it to somebody or take it away, run on the server

`php bin/admin.php grant somebody@example.com`

`php bin/admin.php revoke somebody@example.com`

Roles are read at login, so a change works from the user's next login.

## Upgrading an existing installation

Earlier versions made whoever had the `admin_email` address from `config/app.json` an administrator. That setting gives no rights any more, and two users can no longer share an e-mail.

1. Make a backup of the database.
2. Look for addresses used more than once and change or delete the extra users, otherwise step 3 stops without changing anything:
   `select email, count(*) from user group by email having count(*) > 1;`
3. Stop the site, update the code and run `db/upgrade-admin-role.sql`. Like the installer, it uses the database `project`; change its first line if yours has another name.
4. Nobody is an administrator now. The address was never confirmed, so first check that the account with your old `admin_email` is really yours, then run `php bin/admin.php grant <e-mail>`.
5. Delete the session files in `tmp/sessions/`: sessions opened before the upgrade keep their old roles.
6. Delete `tmp/cache/config.php` and remove `admin_email` from your `config/app.json`.
7. Restart PHP-FPM: `config/php-fpm/project.conf` now accepts the session id from the cookie only.

## Checks

`test/accounts.php` tries the admin role, the unique e-mail, the password length and the session id at login against a real MySQL server. It creates and drops a database of its own with a random name, `phalcon_demo_check_<random>`. How to run it is written at its top.

## Logs

Earlier versions wrote the typed password to the log after a failed login. If you ran one, delete the old log files in `logs/`.
