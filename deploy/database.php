<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $exception): never {
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(1);
});

if (
    ! $app->isProduction() || config('app.debug') || config('wms.demo')
    || ! config('wms.git_updates') || config('app.maintenance.driver') !== 'file'
    || parse_url(config('app.url'), PHP_URL_SCHEME) !== 'https'
) {
    fwrite(STDERR, "Проверьте параметры production.env.example в shared/.env.\n");
    exit(1);
}

$connection = DB::connection();
if (
    ! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)
    || ! preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_-]*$/D', $connection->getDatabaseName())
) {
    fwrite(STDERR, "Укажите отдельную базу MySQL или MariaDB.\n");
    exit(1);
}

if ($argv[1] === 'check-install') {
    if (Schema::getTables($connection->getDatabaseName()) !== []) {
        fwrite(STDERR, "Для первой установки требуется пустая база данных.\n");
        exit(1);
    }

    exit;
}

if ($argv[1] !== 'backup' || $argc !== 4) {
    exit(2);
}

[, , $dumpBinary, $backupDirectory] = $argv;
$options = tempnam($backupDirectory, '.mysql-');
if ($options === false) {
    exit(1);
}

try {
    $settings = [
        'host' => $connection->getConfig('host'),
        'port' => $connection->getConfig('port'),
        'user' => $connection->getConfig('username'),
        'password' => $connection->getConfig('password'),
    ];
    if ($connection->getConfig('unix_socket')) {
        unset($settings['host'], $settings['port']);
        $settings['socket'] = $connection->getConfig('unix_socket');
    }
    $sslCaOption = PHP_VERSION_ID >= 80500 ? Pdo\Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA;
    if ($connection->getConfig('options')[$sslCaOption] ?? false) {
        $settings['ssl-ca'] = $connection->getConfig('options')[$sslCaOption];
    }

    $contents = "[client]\n";
    foreach ($settings as $name => $value) {
        $contents .= $name.'="'.addcslashes((string) $value, "\\\"\n\r\t")."\"\n";
    }
    if (file_put_contents($options, $contents) === false) {
        throw new RuntimeException('Не удалось записать настройки резервного копирования.');
    }

    $command = [$dumpBinary, '--defaults-file='.$options, '--single-transaction', '--quick', '--no-tablespaces', '--skip-lock-tables'];
    $version = (new Symfony\Component\Process\Process([$dumpBinary, '--version']))->mustRun()->getOutput();
    if (stripos($version, 'mariadb') === false) {
        $command[] = '--set-gtid-purged=OFF';
    }
    $command[] = $connection->getDatabaseName();

    $process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
    $result = is_resource($process) ? proc_close($process) : 1;
} finally {
    unlink($options);
}

exit($result);
