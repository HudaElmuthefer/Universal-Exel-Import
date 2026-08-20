<?php

namespace App\Connectors;

/**
 * Expects $config: host, port, database, username, password, and optionally
 * charset/ssl options. Also used for MariaDB targets (same wire protocol).
 */
class MySQLConnector extends AbstractSqlConnector
{
    protected function buildLaravelConnectionArray(array $config): array
    {
        return [
            'driver' => 'mysql',
            'host' => $config['host'] ?? '127.0.0.1',
            'port' => $config['port'] ?? 3306,
            'database' => $config['database'] ?? '',
            'username' => $config['username'] ?? '',
            'password' => $config['password'] ?? '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => false,
            'options' => array_filter([
                \PDO::ATTR_TIMEOUT => $config['connection_timeout'] ?? 10,
            ]),
        ];
    }
}
