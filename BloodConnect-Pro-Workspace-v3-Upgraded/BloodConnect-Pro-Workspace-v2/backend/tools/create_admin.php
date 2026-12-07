<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}
if (!extension_loaded('pdo_sqlite')) {
    fwrite(STDERR, "PDO SQLite is required. Enable pdo_sqlite in XAMPP PHP configuration.\n");
    exit(1);
}
$dbPath = getenv('BLOODCONNECT_DB_PATH') ?: dirname(__DIR__) . '/data/bloodconnect.sqlite';
$dir = dirname($dbPath);
if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
    throw new RuntimeException('Cannot create database directory.');
}
$db = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec((string) file_get_contents(dirname(__DIR__) . '/database/schema.sql'));
$existing = (int) $db->query("SELECT COUNT(*) FROM user_roles WHERE role = 'admin'")->fetchColumn();
if ($existing > 0) {
    fwrite(STDERR, "An admin already exists. Use the existing admin account; this tool will not create another.\n");
    exit(2);
}
$name = trim((string) readline('Admin full name: '));
$email = filter_var(trim((string) readline('Admin email: ')), FILTER_VALIDATE_EMAIL);
$password = (string) readline('Strong password (minimum 12 characters): ');
if ($name === '' || !$email || strlen($password) < 12) {
    fwrite(STDERR, "Invalid name/email or password too short. No account created.\n");
    exit(1);
}
$db->beginTransaction();
try {
    $stmt = $db->prepare('INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)');
    $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
    $id = (int) $db->lastInsertId();
    $db->prepare("INSERT INTO user_roles (user_id, role) VALUES (?, 'admin')")->execute([$id]);
    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    throw $e;
}
fwrite(STDOUT, "Admin account created. Delete/secure this script after setup and sign in through the app.\n");
