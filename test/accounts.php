<?php
/**
 * Tries the account rules through the real controllers, models and sessions; only the page output is replaced.
 * It needs the Phalcon and pdo_mysql extensions and a MySQL server where it may create a database of its own,
 * phalcon_demo_check_<random>, and drop it again. No other database is touched. The PHP image comes without pdo_mysql, so it is added first.
 *
 *   docker run -d --rm --name accounts-db -e MYSQL_ROOT_PASSWORD=check mysql:8.2
 *   (wait until the server answers, about 20 seconds)
 *   docker run --rm --network container:accounts-db -e DB_PASSWORD=check -v "$PWD:/repo:ro" \
 *     --user root --entrypoint sh arturwork/phalcon-5.8-alpine:latest \
 *     -c 'docker-php-ext-install pdo_mysql >/dev/null 2>&1; php /repo/test/accounts.php'
 *   docker stop accounts-db
 *
 * DB_HOST, DB_PORT, DB_USER and DB_PASSWORD change the server. The exit code is 1 when a check fails.
 */

use Auth\Controllers\LoginController;
use Auth\Controllers\RegisterController;
use Auth\Models\EmailUser;
use Profile\Controllers\ProfileController;

// A new name each time: a database that was already there is never dropped.
define('CHECK_DB', 'phalcon_demo_check_' . bin2hex(random_bytes(6)));
const OLD_ADMIN_EMAIL = 'admin@project.local';

// A session cannot start after output, so everything is printed at the end.
ob_start();
ini_set('session.save_path', sys_get_temp_dir());
ini_set('session.use_cookies', '0');
ini_set('session.use_strict_mode', '1');

$root = dirname(__DIR__);
require $root . '/includes/Constants.php';

function __($text, ...$args)
{
    return $args ? vsprintf($text, $args) : $text;
}

$loader = new \Phalcon\Autoload\Loader();
$loader->setDirectories([INCLUDES_DIR, SERVICES_DIR]);
$loader->setNamespaces([
    'Auth\Controllers' => MODULES_DIR . 'auth/controllers/',
    'Auth\Models' => MODULES_DIR . 'auth/models/',
    'Profile\Controllers' => MODULES_DIR . 'profile/controllers/',
]);
$loader->register();

$server = [
    'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => (int) (getenv('DB_PORT') ?: 3306),
    'username' => getenv('DB_USER') ?: 'root',
    'password' => getenv('DB_PASSWORD') ?: '',
];

/** Keeps what the user would be told. */
class Messages
{
    public array $errors = [];
    public function error($text) { $this->errors[] = $text; }
    public function success($text) { }
}

class Mails
{
    public int $sent = 0;
    public function send(...$args) { $this->sent++; return true; }
}

class Check
{
    public static int $failed = 0;
    private static bool $created = false;
    public static \PDO $pdo;
    public static array $server;

    public static function that(string $what, bool $ok, $seen = null)
    {
        self::$failed += $ok ? 0 : 1;
        echo $ok ? 'ok    ' : 'FAIL  ', $what, $ok || $seen === null ? '' : ' - got ' . json_encode($seen), "\n";
    }

    /** Runs one of the project's SQL files against the check database. */
    public static function sql(string $sql)
    {
        $statement = self::$pdo->query(str_replace('use project;', 'use ' . CHECK_DB . ';', $sql));
        // An error in a later statement shows up only when its result is reached.
        while ($statement->nextRowset());
    }

    /** Drops the database only when this run made it. */
    public static function dropDb()
    {
        if (self::$created) {
            self::$pdo->exec('drop database ' . CHECK_DB);
            self::$created = false;
        }
    }

    public static function emptyDb()
    {
        self::dropDb();
        self::$pdo->exec('create database ' . CHECK_DB);
        self::$created = true;
        self::$pdo->exec('use ' . CHECK_DB);
    }

    /** Sends one request. $beforeWrite runs between the controller's own checks and its write. */
    public static function request(string $class, string $action, array $post, ?callable $beforeWrite = null,
        array $session = []): array
    {
        $di = new \Phalcon\Di\FactoryDefault();
        \Phalcon\Di\Di::setDefault($di);
        $flash = new Messages();
        $mails = new Mails();
        $di->setShared('db', fn () => new \Phalcon\Db\Adapter\Pdo\Mysql(
            self::$server + ['dbname' => CHECK_DB, 'charset' => 'utf8mb4']));
        $di->setShared('config', new \Phalcon\Config\Config(['admin_email' => OLD_ADMIN_EMAIL]));
        $di->setShared('log', new \Phalcon\Logger\Logger('messages', ['local' => new \Phalcon\Logger\Adapter\Noop()]));
        $di->setShared('view', new class { function pick($path) {} function disable() {} });
        $di->setShared('i18n', new \I18n());
        $di->setShared('flash', $flash);
        $di->setShared('flashSession', $flash);
        $di->setShared('mailer', $mails);
        $di->setShared('session', function () {
            $manager = new \Phalcon\Session\Manager();
            $manager->setAdapter(new \Phalcon\Session\Adapter\Stream(['savePath' => sys_get_temp_dir()]));
            return $manager;
        });
        $di->getShared('i18n')->defaultLanguageCode = 'en';
        $di->getShared('url')->setBaseUri('/');
        if ($beforeWrite) {
            $events = new \Phalcon\Events\Manager();
            $events->attach('model:beforeSave', function () use (&$beforeWrite) {
                $beforeWrite && $beforeWrite();
                $beforeWrite = null;
                return true;
            });
            $di->getShared('modelsManager')->setEventsManager($events);
        }

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $post;
        // The visitor comes with a session, as one does after following a prepared link.
        session_id('');
        $di->getShared('session')->start();
        foreach ($session as $key => $value) {
            $di->getShared('session')->set($key, $value);
        }
        $oldId = session_id();

        $controller = new $class();
        $controller->setDI($di);
        $thrown = null;
        try {
            $controller->{$action . 'Action'}();
        } catch (\Throwable $e) {
            $thrown = get_class($e) . ': ' . $e->getMessage();
        }
        $newId = session_id();
        $result = [
            'thrown' => $thrown,
            'errors' => $flash->errors,
            'mails' => $mails->sent,
            'userId' => $di->getShared('session')->get('id'),
            'roles' => unserialize($di->getShared('session')->get('roles') ?? 'a:0:{}'),
            'location' => $di->getShared('response')->getHeaders()->get('Location'),
            'newSessionId' => $newId !== $oldId,
        ];
        session_write_close();
        $_SESSION = [];
        session_id($oldId);
        ini_set('session.use_strict_mode', '0');
        session_start();
        $result['oldSession'] = $_SESSION;
        session_destroy();
        ini_set('session.use_strict_mode', '1');
        return $result;
    }

    public static function register(string $email, string $password = 'long enough', ?callable $beforeWrite = null)
    {
        return self::request(RegisterController::class, 'index',
            ['email' => $email, 'password' => $password, 'fullname' => 'Somebody'], $beforeWrite);
    }

    public static function login(string $email, string $password = 'long enough')
    {
        return self::request(LoginController::class, 'login', ['login' => $email, 'password' => $password]);
    }

    public static function profile(string $action, int $userId, string $value, ?callable $beforeWrite = null)
    {
        return self::request(ProfileController::class, $action,
            ["new-$action" => $value, "new-$action-repeat" => $value], $beforeWrite, ['id' => $userId]);
    }

    public static function users(string $email): int
    {
        return (int) self::value('select count(*) from user where email = ?', $email);
    }

    public static function value(string $sql, ...$bind)
    {
        $statement = self::$pdo->prepare($sql);
        $statement->execute($bind);
        return $statement->fetchColumn();
    }

    /** Another visitor's finished registration, through a connection of its own. */
    public static function rival(string $email): callable
    {
        return function () use ($email) {
            self::$pdo->prepare("insert into user (email, password) values (?, 'x')")->execute([$email]);
        };
    }

    public static function admin(string $configPath, string ...$args): array
    {
        exec('APP_CONFIG=' . escapeshellarg($configPath) . ' ' . escapeshellarg(PHP_BINARY) . ' '
            . escapeshellarg(BASE_PATH . 'bin/admin.php') . ' ' . implode(' ', array_map('escapeshellarg', $args))
            . ' 2>&1', $output, $code);
        return [$code, implode("\n", $output)];
    }
}

const TAKEN = ['User with provided email already exists!'];
$tooShort = fn (int $length) =>
    ["Password containing $length symbols is easy to hack. Should be at least 6."];

Check::$server = $server;
Check::$pdo = new \PDO("mysql:host={$server['host']};port={$server['port']};charset=utf8mb4",
    $server['username'], $server['password'],
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::MYSQL_ATTR_MULTI_STATEMENTS => true]);
$configPath = tempnam(sys_get_temp_dir(), 'config');
file_put_contents($configPath, json_encode(['db' => $server + ['dbname' => CHECK_DB]]));

try {
    echo "Admin role\n";
    Check::emptyDb();
    Check::sql(file_get_contents($root . '/db/install.sql'));
    $r = Check::register(OLD_ADMIN_EMAIL);
    Check::that('registering with the admin_email address gives a plain user', $r['roles'] === ['user'], $r);
    $r = Check::login(OLD_ADMIN_EMAIL);
    Check::that('logging in with it gives a plain user', $r['roles'] === ['user'] && $r['location'] === '/profile', $r);
    Check::register('mover@example.test');
    Check::$pdo->exec("delete from user where email = '" . OLD_ADMIN_EMAIL . "'");
    $moverId = (int) Check::value("select id from user where email = 'mover@example.test'");
    Check::profile('email', $moverId, OLD_ADMIN_EMAIL);
    $r = Check::login(OLD_ADMIN_EMAIL);
    Check::that('changing the e-mail to it gives a plain user', $r['roles'] === ['user'], $r);
    $granted = Check::admin($configPath, 'grant', OLD_ADMIN_EMAIL);
    $r = Check::login(OLD_ADMIN_EMAIL);
    Check::that('the console command gives the role',
        $granted[0] === 0 && $r['roles'] === ['user', 'admin'] && $r['location'] === '/admin', [$granted, $r]);
    $r = Check::profile('email', $moverId, 'moved@example.test');
    $r = Check::login('moved@example.test');
    Check::that('the role stays with the user, not with the address', $r['roles'] === ['user', 'admin'], $r);
    Check::$pdo->exec("update user set is_banned = 1 where id = $moverId");
    $r = Check::login('moved@example.test');
    Check::that('a banned admin has no admin role', $r['roles'] === ['banned'], $r);
    Check::$pdo->exec("update user set is_banned = 0 where id = $moverId");
    $revoked = Check::admin($configPath, 'revoke', 'moved@example.test');
    $r = Check::login('moved@example.test');
    Check::that('the console command takes it away', $revoked[0] === 0 && $r['roles'] === ['user'], [$revoked, $r]);
    $unknown = Check::admin($configPath, 'grant', 'nobody@example.test');
    Check::that('the console command refuses an unknown e-mail',
        $unknown === [1, 'No user with the e-mail nobody@example.test'], $unknown);

    echo "Unique e-mail\n";
    Check::register('first@example.test');
    Check::register('second@example.test');
    $secondId = (int) Check::value("select id from user where email = 'second@example.test'");
    $r = Check::register('First@example.test');
    Check::that('registration refuses a taken e-mail', $r['errors'] === TAKEN && !$r['userId'], $r);
    $r = Check::register('race@example.test', 'long enough', Check::rival('race@example.test'));
    Check::that('two registrations at once: the later one gets the same answer',
        $r['thrown'] === null && $r['errors'] === TAKEN && !$r['userId'], $r);
    Check::that('two registrations at once: one user', Check::users('race@example.test') === 1,
        Check::users('race@example.test'));
    $r = Check::profile('email', $secondId, 'first@example.test');
    Check::that('the profile refuses a taken e-mail', $r['errors'] === TAKEN && $r['mails'] === 0
        && Check::users('first@example.test') === 1, $r);
    $r = Check::profile('email', $secondId, 'race2@example.test', Check::rival('race2@example.test'));
    Check::that('taken while the profile is saved: the same answer and no mail',
        $r['thrown'] === null && $r['errors'] === TAKEN && $r['mails'] === 0
        && Check::users('race2@example.test') === 1, $r);
    $r = Check::profile('email', $secondId, 'Second@example.test');
    Check::that('the profile lets a user change the case of the own e-mail', $r['errors'] === []
        && $r['thrown'] === null && Check::value("select email from user where id = $secondId") === 'Second@example.test', $r);
    $r = Check::register('');
    Check::that('registration without an e-mail is refused',
        $r['thrown'] === null && count($r['errors']) === 1 && !$r['userId'], $r);

    echo "Password length\n";
    $r = Check::register('short@example.test', '12345');
    Check::that('registration refuses 5 characters', $r['errors'] === $tooShort(5)
        && Check::users('short@example.test') === 0, $r);
    $r = Check::register('short@example.test', '<<');
    Check::that('registration counts the typed characters, not the escaped ones', $r['errors'] === $tooShort(2), $r);
    $r = Check::register('six@example.test', '123456');
    Check::that('registration takes 6 characters', $r['errors'] === [] && $r['userId'] > 0, $r);
    $r = Check::profile('password', $secondId, '12345');
    Check::that('the profile refuses 5 characters', $r['errors'] === $tooShort(5), $r);
    $r = Check::profile('password', $secondId, '<<');
    Check::that('the profile counts the typed characters', $r['errors'] === $tooShort(2), $r);
    Check::profile('password', $secondId, 'a<b&"c');
    $r = Check::login('second@example.test', 'a<b&"c');
    Check::that('a password changed in the profile works at login', $r['userId'] === $secondId, $r);

    echo "Session id\n";
    foreach (['login' => $r, 'registration' => Check::register('session@example.test')] as $when => $r) {
        Check::that("$when changes the session id", $r['newSessionId'] && $r['userId'] > 0, $r);
        Check::that("the session id from before the $when is not logged in", empty($r['oldSession']), $r['oldSession']);
    }

    echo "Seed and upgrade\n";
    Check::emptyDb();
    Check::sql(file_get_contents($root . '/db/install.sql'));
    Check::sql(file_get_contents($root . '/db/seed.sql'));
    $installed = Check::$pdo->query('show create table user')->fetchColumn(1);
    $admin = Check::login(OLD_ADMIN_EMAIL, 'Password');
    $tester = Check::login('tester1@project.local', 'tester1');
    Check::that('the seed makes the first user an admin and the second a plain user',
        $admin['roles'] === ['user', 'admin'] && $tester['roles'] === ['user'], [$admin, $tester]);
    $r = Check::profile('email', 2, 'tester2@project.local');
    Check::that('a seeded user can change the e-mail', $r['thrown'] === null && $r['mails'] === 1
        && Check::users('tester2@project.local') === 1, $r);

    Check::emptyDb();
    Check::$pdo->exec("set sql_mode = ''");
    // db/install.sql as it was before the upgrade file.
    Check::$pdo->exec("create table user
    (
      id                int primary key                     not null auto_increment,
      email             varchar(255) default ''             not null,
      is_banned         tinyint default 0                   not null,
      is_test           tinyint default 0                   not null,
      created_at        timestamp default current_timestamp not null,
      updated_at        timestamp default '0000-00-00 00:00:00' not null,
      password          varchar(255)                        not null,
      token             varchar(255)                        null,
      fullname          varchar(255) default 'Anonymous'    not null
    )");
    Check::$pdo->exec("insert into user (email, password) values ('admin@project.local', 'x'), ('admin@project.local', 'y')");
    Check::$pdo->exec('set sql_mode = default');
    $before = Check::$pdo->query('show create table user')->fetchColumn(1);
    $upgrade = is_file($root . '/db/upgrade-admin-role.sql')
        ? file_get_contents($root . '/db/upgrade-admin-role.sql') : 'select 1';
    $code = null;
    try {
        Check::sql($upgrade);
    } catch (\PDOException $e) {
        $code = $e->errorInfo[1];
    }
    $after = Check::$pdo->query('show create table user')->fetchColumn(1);
    Check::that('the upgrade stops at duplicate e-mails and changes nothing', $code === 1062 && $after === $before,
        [$code, $after]);
    Check::$pdo->exec("delete from user where password = 'y'");
    Check::$pdo->exec('set sql_mode = default');
    Check::sql($upgrade);
    $upgraded = Check::$pdo->query('show create table user')->fetchColumn(1);
    $withoutCounter = fn (string $sql) => preg_replace('/ AUTO_INCREMENT=\d+/', '', $sql);
    Check::that('the upgraded table is the same as an installed one',
        $withoutCounter($upgraded) === $withoutCounter($installed), $upgraded);
    Check::that('the upgrade makes nobody an admin',
        str_contains($upgraded, 'is_admin') && (int) Check::value('select sum(is_admin) from user') === 0);
} catch (\Throwable $e) {
    Check::that('the script runs to its end', false, get_class($e) . ': ' . $e->getMessage() . ' at line ' . $e->getLine());
} finally {
    Check::dropDb();
    unlink($configPath);
}
echo Check::$failed ? Check::$failed . " failed\n" : "All passed\n";
ob_end_flush();
exit(Check::$failed ? 1 : 0);
