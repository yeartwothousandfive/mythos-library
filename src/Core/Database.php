<?php

declare(strict_types=1);

namespace Mythos\Core;

use Mythos\Config\Config;
use PDO;
use PDOException;

final class Database
{
    private static ?PDO $instance = null;

    public static function connect(Config $config): PDO
    {
        if (self::$instance !== null) {
            return self::$instance;
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $config->dbHost(),
            $config->dbPort(),
            $config->dbName()
        );

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 15,
        ];

        // Return matched row counts on UPDATE (prevents false 0-row fallback INSERTs on MySQL/TiDB)
        if (defined('Pdo\\Mysql::ATTR_FOUND_ROWS')) {
            $options[\Pdo\Mysql::ATTR_FOUND_ROWS] = true;
        } elseif (defined('PDO::MYSQL_ATTR_FOUND_ROWS')) {
            $options[PDO::MYSQL_ATTR_FOUND_ROWS] = true;
        }

        $sslCa = $config->resolveDbSslCa();
        if ($config->requiresDbTls() && ($sslCa === '' || !is_file($sslCa) || !is_readable($sslCa))) {
            throw new \RuntimeException(
                'Database TLS is required (DB_SSL_CA / TiDB port 4000) but no readable CA certificate bundle was found.'
            );
        }
        if ($sslCa !== '') {
            if (defined('Pdo\\Mysql::ATTR_SSL_CA')) {
                $options[\Pdo\Mysql::ATTR_SSL_CA] = $sslCa;
                if (defined('Pdo\\Mysql::ATTR_SSL_VERIFY_SERVER_CERT')) {
                    $options[\Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = true;
                }
            } elseif (defined('PDO::MYSQL_ATTR_SSL_CA')) {
                $options[PDO::MYSQL_ATTR_SSL_CA] = $sslCa;
                if (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
                    $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
                }
            }
        }

        // Brief retry absorbs TiDB Cloud Starter scale-to-zero cold-start wakeups
        $attempts = 0;
        $maxAttempts = 3;
        while (true) {
            $attempts++;
            try {
                $pdo = new PDO($dsn, $config->dbUser(), $config->dbPass(), $options);
                // Keep all DATETIME / CURRENT_TIMESTAMP operations strictly UTC across Render & TiDB
                try {
                    $pdo->exec("SET time_zone = '+00:00'");
                } catch (PDOException $tzEx) {
                    Logger::warning('db.timezone_fallback', $tzEx->getMessage());
                }
                self::$instance = $pdo;
                return self::$instance;
            } catch (PDOException $e) {
                if ($attempts >= $maxAttempts) {
                    throw $e;
                }
                usleep(400000 * $attempts);
            }
        }
    }

    public static function reset(): void
    {
        self::$instance = null;
    }
}
