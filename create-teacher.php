<?php
declare(strict_types=1);
// Command-line teacher provisioning, so a second teacher does not need raw SQL.
// There is deliberately no web route to this: run it from the XAMPP shell.
//
//   php create-teacher.php <username> "<Full name>"
//
// The password is read from standard input and the account must change it on
// first sign-in. This file only needs the database, not the session layer.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script runs from the command line only.\n");
}

require __DIR__.'/install.php';

function fail(string $message): never { fwrite(STDERR, "$message\n"); exit(1); }

$username = strtolower(trim($argv[1] ?? ''));
$name = trim($argv[2] ?? '');
if ($username === '' || $name === '') {
    fail("Usage: php create-teacher.php <username> \"<Full name>\"");
}
if (preg_match('/\A[a-z0-9_-]{3,32}\z/', $username) !== 1) {
    fail('Username must have 3-32 letters, numbers, hyphens or underscores.');
}
if (strlen($name) > 120 || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
    fail('Enter a plain full name of at most 120 bytes.');
}

fwrite(STDOUT, "Temporary password for $username (12-72 characters, visible as you type): ");
$password = rtrim((string)fgets(STDIN), "\r\n");
if (strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
    fail('The password must be 12-72 bytes long.');
}

$config = require __DIR__.'/config.php';
$pdo = connectDatabase($config);
ensureSchema($pdo);

$exists = $pdo->prepare('SELECT id FROM users WHERE username=?');
$exists->execute([$username]);
if ($exists->fetch()) fail("The username \"$username\" is already taken.");

$insert = $pdo->prepare("INSERT INTO users (username,password_hash,role,display_name,must_change) VALUES (?,?,'teacher',?,1)");
$insert->execute([$username, password_hash($password, PASSWORD_DEFAULT), $name]);

fwrite(STDOUT, "Created teacher \"$name\" (username $username, id ".$pdo->lastInsertId().").\n");
fwrite(STDOUT, "Share the temporary password privately. It must be changed at first sign-in.\n");
