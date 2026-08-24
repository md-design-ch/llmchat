<?php
declare(strict_types=1);

$url = getenv('DATABASE_URL');
$timeout = max(1, (int) ($argv[1] ?? 60));
if (!$url) { exit(0); }
$parts = parse_url($url);
if (!is_array($parts) || !isset($parts['host'], $parts['path'])) {
    fwrite(STDERR, "DATABASE_URL is invalid.\n"); exit(1);
}
$dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $parts['host'], $parts['port'] ?? 5432, ltrim($parts['path'], '/'));
$user = isset($parts['user']) ? rawurldecode($parts['user']) : '';
$password = isset($parts['pass']) ? rawurldecode($parts['pass']) : '';
$deadline = time() + $timeout;
do {
    try {
        $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_TIMEOUT => 3, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->query('SELECT 1');
        fwrite(STDOUT, "Database is ready.\n"); exit(0);
    } catch (Throwable $error) {
        if (time() >= $deadline) { fwrite(STDERR, "Database did not become ready: {$error->getMessage()}\n"); exit(1); }
        sleep(2);
    }
} while (true);
