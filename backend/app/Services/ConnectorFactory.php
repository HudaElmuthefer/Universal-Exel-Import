<?php

namespace App\Services;

use App\Connectors\MySQLConnector;
use App\Connectors\SQLiteConnector;
use App\Connectors\TargetConnectorInterface;
use App\Models\TargetConnection;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Builds the correct connector for a TargetConnection at runtime.
 * This is the ONLY place in the app that knows the mapping from
 * database_type -> concrete connector class. Adding a new database
 * technology later means adding one case here plus one new connector
 * class -- nothing else in the app changes.
 */
class ConnectorFactory
{
    public static function make(TargetConnection $connection): TargetConnectorInterface
    {
        $config = [
            'host' => $connection->host,
            'port' => $connection->port,
            'database' => $connection->database_name,
            'schema' => $connection->schema_name,
            'username' => $connection->username,
            'password' => $connection->password, // decrypted transparently by the Eloquent cast
            'connection_timeout' => $connection->connection_timeout,
        ];

        return match ($connection->database_type) {
            'mysql', 'mariadb' => new MySQLConnector($config),
            'sqlite' => new SQLiteConnector($config),
            default => throw new HttpResponseException(response()->json([
                'message' => "لا يوجد موصّل مُفعَّل حالياً لنوع القاعدة: {$connection->database_type} (سيُضاف في مرحلة لاحقة)",
                'message_key' => 'connector.type_not_supported',
                'message_params' => ['type' => $connection->database_type],
            ], 422)),
        };
    }
}
