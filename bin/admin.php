<?php
// Gives or takes away the admin role: php bin/admin.php grant|revoke <e-mail>

if (PHP_SAPI !== 'cli') {
    exit(1);
}
[, $command, $email] = array_pad($argv, 3, '');
if (!in_array($command, ['grant', 'revoke'], true) || $email === '') {
    fwrite(STDERR, "Usage: php bin/admin.php grant|revoke <e-mail>\n");
    exit(2);
}

// The path can be given for a config that is not in its usual place.
$configPath = getenv('APP_CONFIG') ?: __DIR__ . '/../config/app.json';
$config = json_decode(file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR)['db'];
$db = new PDO(
    "mysql:host={$config['host']};port={$config['port']};dbname={$config['dbname']};charset=utf8mb4",
    $config['username'],
    $config['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$select = $db->prepare('select id, email from user where email = ?');
$select->execute([$email]);
$user = $select->fetch(PDO::FETCH_ASSOC);
if (!$user) {
    fwrite(STDERR, "No user with the e-mail $email\n");
    exit(1);
}
$db->prepare('update user set is_admin = ? where id = ?')->execute([(int) ($command === 'grant'), $user['id']]);
echo "User {$user['id']} ({$user['email']}) is ", $command === 'grant' ? 'now' : 'no longer', " an administrator from the next login.\n";
