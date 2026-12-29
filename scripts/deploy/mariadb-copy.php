<?php

/*
 * A copy of a MariaDB database, made with the server's own dump tool inside one transaction, read back to the end and checked for every table.
 * deploy.yml runs the copy of this file that belongs to the release it is about to install, before anything changes. It uses nothing of the
 * application. Restore: php artisan down; gunzip -c <copy> | mariadb <database>; php artisan up
 *
 *   DEPLOY_PATH=<app folder> OUT=<file.sql.gz> php scripts/deploy/mariadb-copy.php
 */

$app = getenv('DEPLOY_PATH');
$env = [];
foreach (@file($app.'/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    if (preg_match('/^\s*(DB_[A-Z]+)\s*=\s*(.*)$/', $line, $m)) {
        $value = trim(preg_replace('/\s+#.*$/', '', rtrim($m[2], "\r")));
        $env[$m[1]] = trim($value, "\"'");
    }
}
// Settings given on the way in win over the file.
foreach (['DB_CONNECTION', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DB_HOST', 'DB_PORT', 'DB_SOCKET'] as $key) {
    if (getenv($key) !== false) {
        $env[$key] = getenv($key);
    }
}
if (in_array($env['DB_CONNECTION'] ?? '', ['mysql', 'mariadb'], true)) {
    $target = (string) getenv('OUT');
    $options = $target.'.cnf';
    umask(0077);
    try {
        $name = $env['DB_DATABASE'] ?? '';
        $at = ($env['DB_SOCKET'] ?? '') !== '' ? 'unix_socket='.$env['DB_SOCKET'] : 'host='.($env['DB_HOST'] ?? '127.0.0.1').';port='.($env['DB_PORT'] ?? '3306');
        $server = new PDO("mysql:$at;dbname=$name", $env['DB_USERNAME'] ?? '', $env['DB_PASSWORD'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 15]);
        $missing = array_flip($server->query("select table_name from information_schema.tables where table_schema = database() and table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN));
        $count = count($missing);
        if ($count === 0) {
            throw new RuntimeException('the database has no tables');
        }
        // The password goes through a file only this user can read, never on the command line.
        $lines = "[client]\n";
        foreach (['DB_HOST' => 'host', 'DB_PORT' => 'port', 'DB_SOCKET' => 'socket', 'DB_USERNAME' => 'user', 'DB_PASSWORD' => 'password'] as $from => $to) {
            $lines .= ($env[$from] ?? '') !== '' ? $to.'="'.addcslashes($env[$from], '\\"')."\"\n" : '';
        }
        file_put_contents($options, $lines);
        $dump = proc_open(['mariadb-dump', '--defaults-extra-file='.$options, '--single-transaction', '--quick', '--routines', '--triggers', '--hex-blob', '--no-tablespaces', '--default-character-set=utf8mb4', $name], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
        if (! is_resource($dump)) {
            throw new RuntimeException('mariadb-dump could not be started');
        }
        $zip = gzopen($target, 'wb6');
        while (! feof($pipes[1])) {
            $bytes = (string) fread($pipes[1], 262144);
            if (gzwrite($zip, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('the disk did not take the whole copy');
            }
        }
        gzclose($zip);
        fclose($pipes[1]);
        if (($code = proc_close($dump)) !== 0) {
            throw new RuntimeException('mariadb-dump stopped with code '.$code);
        }
        $last = '';
        for ($zip = gzopen($target, 'rb'); ($line = @gzgets($zip)) !== false;) {
            if (preg_match('/^CREATE TABLE `(.+)` \($/', rtrim($line), $m)) {
                unset($missing[$m[1]]);
            }
            $last = trim($line) !== '' ? $line : $last;
        }
        if (strncmp($last, '-- Dump completed', 17) !== 0 || $missing !== []) {
            throw new RuntimeException('the copy is not whole');
        }
    } catch (Throwable $e) {
        @unlink($options);
        @unlink($target);
        fwrite(STDERR, 'the copy failed: '.$e->getMessage()."\n");
        exit(1);
    }
    @unlink($options);
    chmod($target, 0600);
    echo $count;
    exit(0);
}
fwrite(STDERR, "this makes copies of MariaDB only\n");
exit(1);
