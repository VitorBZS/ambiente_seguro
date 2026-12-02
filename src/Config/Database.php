<?php
declare(strict_types=1);

namespace AmbienteSeguro\Config;

use PDO;
use PDOException;

class Database {
    private static ?PDO $pdo = null;

    public static function getConnection(?string $overrideDb = null): PDO {
        if (self::$pdo !== null && $overrideDb === null) {
            return self::$pdo;
        }

        self::loadEnv();
        date_default_timezone_set('America/Sao_Paulo');

        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $port = getenv('DB_PORT') ?: '3306';
        // Sem fallback silencioso para "ambiente_seguro" (banco legado):
        // se DB_NAME não estiver definido, conecta sem selecionar banco.
        $dbname = $overrideDb ?? (getenv('DB_NAME') ?: '');
        $user = getenv('DB_USER') ?: 'root';
        $pass = getenv('DB_PASS') ?: '';

        $dsn = "mysql:host={$host};port={$port};charset=utf8mb4";
        if ($dbname !== '') {
            $dsn .= ";dbname={$dbname}";
        }

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        try {
            $pdo = new PDO($dsn, $user, $pass, $options);
            if ($overrideDb === null) {
                self::$pdo = $pdo;
            }
            return $pdo;
        } catch (PDOException $e) {
            throw new PDOException("Database connection error: " . $e->getMessage(), (int)$e->getCode());
        }
    }

    public static function loadEnv(): void {
        $envFile = __DIR__ . '/../../.env';
        if (file_exists($envFile)) {
            $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }
                [$key, $value] = explode('=', $line, 2) + ['', ''];
                $key = trim($key);
                $value = trim($value);
                if ($key !== '' && getenv($key) === false) {
                    putenv("{$key}={$value}");
                    $_ENV[$key] = $value;
                }
            }
        }
    }
}

