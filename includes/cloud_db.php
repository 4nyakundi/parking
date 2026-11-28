<?php
/**
 * Mombasa Mall Basement Parking - Managed Remote MySQL PDO Helper
 * Supports TLS/SSL options required by Managed MySQL providers
 * (DigitalOcean Managed MySQL, AWS RDS, Aiven, Railway, TiDB Cloud, etc.).
 */

declare(strict_types=1);

if (!function_exists('create_cloud_pdo')) {
    /**
     * Create a PDO connection to a remote Managed MySQL/MariaDB server.
     *
     * @param array<string, mixed> $dbCfg
     */
    function create_cloud_pdo(array $dbCfg): PDO
    {
        $host = trim((string)($dbCfg['host'] ?? ''));
        $port = (int)($dbCfg['port'] ?? 3306);
        $dbname = trim((string)($dbCfg['dbname'] ?? ''));
        $username = (string)($dbCfg['username'] ?? '');
        $password = (string)($dbCfg['password'] ?? '');
        $charset = (string)($dbCfg['charset'] ?? 'utf8mb4');
        $timeout = max(2, min(30, (int)($dbCfg['connect_timeout'] ?? 8)));

        if ($host === '' || $dbname === '' || $username === '') {
            throw new RuntimeException('Remote MySQL connection requires host, dbname, and username.');
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $host,
            $port > 0 ? $port : 3306,
            $dbname,
            $charset !== '' ? $charset : 'utf8mb4'
        );

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => $timeout,
        ];

        $initCmdConst = class_exists('Pdo\\Mysql') && defined('Pdo\\Mysql::ATTR_INIT_COMMAND')
            ? constant('Pdo\\Mysql::ATTR_INIT_COMMAND')
            : (defined('PDO::MYSQL_ATTR_INIT_COMMAND') ? PDO::MYSQL_ATTR_INIT_COMMAND : null);
        if ($initCmdConst !== null) {
            $options[$initCmdConst] = 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci';
        }

        $sslMode = strtolower(trim((string)($dbCfg['ssl_mode'] ?? 'disabled')));
        $sslCa = trim((string)($dbCfg['ssl_ca'] ?? ''));
        if ($sslMode !== '' && $sslMode !== 'disabled' && $sslMode !== 'off') {
            $sslCaConst = class_exists('Pdo\\Mysql') && defined('Pdo\\Mysql::ATTR_SSL_CA')
                ? constant('Pdo\\Mysql::ATTR_SSL_CA')
                : (defined('PDO::MYSQL_ATTR_SSL_CA') ? PDO::MYSQL_ATTR_SSL_CA : null);
            $sslVerifyConst = class_exists('Pdo\\Mysql') && defined('Pdo\\Mysql::ATTR_SSL_VERIFY_SERVER_CERT')
                ? constant('Pdo\\Mysql::ATTR_SSL_VERIFY_SERVER_CERT')
                : (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT') ? PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT : null);

            if ($sslCa !== '' && is_file($sslCa) && $sslCaConst !== null) {
                $options[$sslCaConst] = $sslCa;
            }
            if ($sslVerifyConst !== null) {
                $options[$sslVerifyConst] = in_array($sslMode, ['verify_ca', 'verify_identity', 'strict'], true);
            }
        }

        $pdo = new PDO($dsn, $username, $password, $options);
        $pdo->exec("SET time_zone = '+03:00'");
        return $pdo;
    }
}
