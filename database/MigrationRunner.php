<?php
declare(strict_types=1);

namespace AmbienteSeguro\Database;

use AmbienteSeguro\Config\Database;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Executa o schema base e as migrations versionadas (v2, v3, v4) contra um banco
 * EXPLÍCITO, com preflight que impede alterações acidentais em bancos legados
 * ou parcialmente migrados.
 *
 * Regras de segurança:
 *  - Nunca apaga nem recria dados do usuário (sem DROP DATABASE/TABLE/TRUNCATE).
 *  - Se o banco já contiver um schema legado/incompatível, aborta ANTES de aplicar DDL.
 *  - Se detectar estado parcial de migration, aborta sem tentar "consertar".
 *  - Toda migration aplicada é registrada em `schema_migrations` (versão + checksum).
 */
final class MigrationRunner
{
    /** Tabelas gerenciadas pelo schema atual. Qualquer tabela fora deste conjunto indica banco legado. */
    public const MANAGED_TABLES = [
        'cities', 'sectors', 'stations', 'sensors', 'telemetry', 'risk_assessments',
        'risk_rules', 'users', 'bulletins', 'occurrences', 'audit_logs', 'prompt_versions',
        'document_chunks', 'document_sources', 'ai_usage_quota', 'rate_limits',
        'ai_global_quota', 'weather_cache', 'schema_migrations',
    ];

    /**
     * Tipos esperados das colunas envolvidas nas chaves estrangeiras da cadeia
     * cities -> sectors -> stations -> sensors. Comparado com information_schema.
     */
    private const EXPECTED_FK_TYPES = [
        'cities'   => ['id' => 'varchar(50)'],
        'sectors'  => ['id' => 'varchar(50)', 'city_id' => 'varchar(50)'],
        'stations' => ['id' => 'varchar(50)', 'sector_id' => 'varchar(50)'],
        'sensors'  => ['id' => 'varchar(50)', 'station_id' => 'varchar(50)'],
    ];

    private string $dbName;
    private PDO $serverPdo;

    public function __construct(string $dbName, PDO $serverPdo)
    {
        $this->dbName    = $dbName;
        $this->serverPdo = $serverPdo;
    }

    /**
     * Lista as tabelas base existentes em um banco.
     *
     * @return string[]
     */
    public static function listTables(PDO $serverPdo, string $dbName): array
    {
        $stmt = $serverPdo->prepare(
            "SELECT TABLE_NAME FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = :db AND TABLE_TYPE = 'BASE TABLE'
             ORDER BY TABLE_NAME"
        );
        $stmt->execute([':db' => $dbName]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
    }

    public static function databaseExists(PDO $serverPdo, string $dbName): bool
    {
        $stmt = $serverPdo->prepare("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = :db");
        $stmt->execute([':db' => $dbName]);
        return (int)$stmt->fetchColumn() > 0;
    }

    /**
     * Inspeciona um banco existente e reporta incompatibilidades.
     *
     * @return array{exists:bool, tables:string[], legacyTables:string[], fkProblems:string[]}
     */
    public static function inspect(PDO $serverPdo, string $dbName): array
    {
        $exists = self::databaseExists($serverPdo, $dbName);
        if (!$exists) {
            return ['exists' => false, 'tables' => [], 'legacyTables' => [], 'fkProblems' => []];
        }

        $tables = self::listTables($serverPdo, $dbName);

        $legacyTables = array_values(array_diff($tables, self::MANAGED_TABLES));

        $fkProblems = [];
        foreach (self::EXPECTED_FK_TYPES as $table => $columns) {
            if (!in_array($table, $tables, true)) {
                continue;
            }
            foreach ($columns as $column => $expectedType) {
                $actual = self::columnType($serverPdo, $dbName, $table, $column);
                if ($actual === null) {
                    $fkProblems[] = "{$table}.{$column} ausente (esperado {$expectedType})";
                    continue;
                }
                if (strcasecmp($actual, $expectedType) !== 0) {
                    $fkProblems[] = "{$table}.{$column} é '{$actual}', esperado '{$expectedType}' (chave estrangeira incompatível)";
                }
            }
        }

        return [
            'exists'       => true,
            'tables'       => $tables,
            'legacyTables' => $legacyTables,
            'fkProblems'   => $fkProblems,
        ];
    }

    private static function columnType(PDO $serverPdo, string $dbName, string $table, string $column): ?string
    {
        $stmt = $serverPdo->prepare(
            "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = :db AND TABLE_NAME = :t AND COLUMN_NAME = :c LIMIT 1"
        );
        $stmt->execute([':db' => $dbName, ':t' => $table, ':c' => $column]);
        $type = $stmt->fetchColumn();
        return $type === false ? null : (string)$type;
    }

    /**
     * Executa o preflight. Retorna null se seguro; caso contrário, um array de falha.
     *
     * @return array{ok:false, reason:string, message:string, details?:array}|null
     */
    public function preflight(): ?array
    {
        $inspection = self::inspect($this->serverPdo, $this->dbName);

        if (!$inspection['exists']) {
            return null; // banco novo: seguro criar do zero
        }

        if ($inspection['legacyTables'] !== []) {
            return [
                'ok'      => false,
                'reason'  => 'legacy_schema',
                'message' => 'Banco "' . $this->dbName . '" contém tabelas que não pertencem ao schema atual '
                    . '(provável schema legado). Migração abortada para não corromper dados existentes.',
                'details' => ['tabelas_incompativeis' => $inspection['legacyTables']],
            ];
        }

        if ($inspection['fkProblems'] !== []) {
            return [
                'ok'      => false,
                'reason'  => 'incompatible_foreign_key',
                'message' => 'Banco "' . $this->dbName . '" possui colunas de chave estrangeira incompatíveis. '
                    . 'Migração abortada para não aplicar DDL sobre um schema divergente.',
                'details' => ['problemas' => $inspection['fkProblems']],
            ];
        }

        return null;
    }

    /**
     * Executa o ciclo completo: preflight, schema base, migrations versionadas e seed.
     *
     * @return array{ok:bool, reason:string, message:string, steps:string[]}
     */
    public function migrate(): array
    {
        $steps = [];

        if (!preg_match('/^[A-Za-z0-9_]+$/', $this->dbName)) {
            return ['ok' => false, 'reason' => 'invalid_db_name', 'message' => 'Nome de banco inválido (use apenas letras, números e _).', 'steps' => $steps];
        }

        $failure = $this->preflight();
        if ($failure !== null) {
            return $failure + ['steps' => $steps];
        }

        try {
            if (!self::databaseExists($this->serverPdo, $this->dbName)) {
                $this->serverPdo->exec(
                    "CREATE DATABASE `{$this->dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
                );
                $steps[] = "Banco `{$this->dbName}` criado.";
            } else {
                $steps[] = "Banco `{$this->dbName}` já existe; schema será aplicado de forma idempotente.";
            }

            $dbPdo = Database::getConnection($this->dbName);

            // Schema base (CREATE TABLE IF NOT EXISTS — idempotente)
            $schemaSql = (string)file_get_contents(__DIR__ . '/schema.sql');
            $dbPdo->exec($schemaSql);
            $steps[] = 'schema.sql aplicado.';

            $this->ensureSchemaMigrationsTable($dbPdo);

            // Normaliza ENUM legado da coluna users.role, se presente (apenas schema nosso).
            $this->normalizeUsersRoleEnum($dbPdo, $steps);

            // Migrations versionadas
            foreach ($this->migrationDefinitions() as $version => $definition) {
                $result = $this->applyVersionedMigration($dbPdo, $version, $definition);
                if ($result['ok'] === false) {
                    return $result + ['steps' => $steps];
                }
                $steps[] = $result['message'];
            }

            // Seed idempotente (ON DUPLICATE KEY UPDATE; não contém contas/credenciais padrão)
            $seedSql = (string)file_get_contents(__DIR__ . '/seed.sql');
            $dbPdo->exec($seedSql);
            $steps[] = 'seed.sql aplicado.';

            return ['ok' => true, 'reason' => 'success', 'message' => "Migração concluída em `{$this->dbName}`.", 'steps' => $steps];
        } catch (Throwable $e) {
            return [
                'ok'      => false,
                'reason'  => 'migration_error',
                'message' => 'Falha ao executar a migração: ' . $e->getMessage(),
                'steps'   => $steps,
            ];
        }
    }

    /**
     * Definição declarativa das migrations: objetos esperados + arquivo SQL.
     *
     * @return array<string, array{file:string, columns:array<string,string[]>, tables:string[]}>
     */
    private function migrationDefinitions(): array
    {
        return [
            'v2' => [
                'file'    => __DIR__ . '/migrate_v2.sql',
                'columns' => [
                    'users'            => ['email', 'email_verified', 'email_verification_token', 'password_reset_token', 'password_reset_expires'],
                    'risk_assessments' => ['owner_id'],
                    'bulletins'        => ['owner_id', 'expires_at'],
                    'telemetry'        => ['owner_id', 'measurement_id', 'sensor_type', 'quality_state', 'sequence', 'received_at'],
                ],
                'tables'  => ['ai_usage_quota'],
            ],
            'v3' => [
                'file'    => __DIR__ . '/migrate_v3.sql',
                'columns' => [
                    'users'            => ['email_verification_expires'],
                    'telemetry'        => ['run_id'],
                    'risk_assessments' => ['run_id'],
                    'bulletins'        => ['run_id', 'citations_json'],
                    'document_chunks'  => ['chunk_code', 'source_id', 'printed_page', 'citation', 'topics_json', 'status'],
                ],
                'tables'  => ['rate_limits', 'ai_global_quota', 'document_sources'],
            ],
            // v4 altera apenas o escopo da chave única de telemetria (índice),
            // sem adicionar colunas/tabelas — por isso as listas ficam vazias.
            'v4' => [
                'file'    => __DIR__ . '/migrate_v4.sql',
                'columns' => [],
                'tables'  => [],
            ],
            // v5 registra a origem da geração do boletim (IA real vs. resumo automático).
            'v5' => [
                'file'    => __DIR__ . '/migrate_v5.sql',
                'columns' => [
                    'bulletins' => ['generation_source'],
                ],
                'tables'  => [],
            ],
            // v6 cria a tabela de cache da previsão meteorológica real (fonte externa).
            'v6' => [
                'file'    => __DIR__ . '/migrate_v6.sql',
                'columns' => [],
                'tables'  => ['weather_cache'],
            ],
            // v7 adapta document_chunks para importar o corpus experimental
            // (alarga `section` e adiciona metadados preservados do corpus).
            'v7' => [
                'file'    => __DIR__ . '/migrate_v7.sql',
                'columns' => [
                    'document_chunks' => [
                        'retrieved_at', 'content_basis', 'experimental_status',
                        'external_rights_status', 'external_rights_evidence',
                    ],
                ],
                'tables'  => [],
            ],
        ];
    }

    /**
     * Aplica uma migration versionada com detecção de estado parcial.
     *
     * @param array{file:string, columns:array<string,string[]>, tables:string[]} $definition
     * @return array{ok:bool, reason:string, message:string}
     */
    private function applyVersionedMigration(PDO $dbPdo, string $version, array $definition): array
    {
        $checksum = hash_file('sha256', $definition['file']);
        $applied  = $this->getAppliedMigration($dbPdo, $version);

        $missing     = [];
        $expectedTotal = 0;
        foreach ($definition['columns'] as $table => $columns) {
            foreach ($columns as $column) {
                $expectedTotal++;
                if (!$this->columnExists($dbPdo, $table, $column)) {
                    $missing[] = "{$table}.{$column}";
                }
            }
        }
        foreach ($definition['tables'] as $table) {
            $expectedTotal++;
            if (!$this->tableExists($dbPdo, $table)) {
                $missing[] = "table:{$table}";
            }
        }

        $presentCount = $expectedTotal - count($missing);

        if ($applied !== null) {
            if ($missing !== []) {
                return [
                    'ok'      => false,
                    'reason'  => 'partial_migration',
                    'message' => "Estado parcial na migração {$version}: registrada em schema_migrations mas faltam "
                        . implode(', ', $missing) . '. Abortado sem tentar correção automática.',
                ];
            }
            return [
                'ok'      => true,
                'reason'  => 'already_applied',
                'message' => "Migração {$version} já aplicada ({$expectedTotal}/{$expectedTotal} objetos presentes).",
            ];
        }

        // Não registrada
        if ($presentCount === 0) {
            $dbPdo->exec((string)file_get_contents($definition['file']));
            $this->recordMigration($dbPdo, $version, $checksum);
            return ['ok' => true, 'reason' => 'applied', 'message' => "Migração {$version} aplicada e registrada."];
        }

        if ($missing === []) {
            $this->recordMigration($dbPdo, $version, $checksum);
            return ['ok' => true, 'reason' => 'recorded', 'message' => "Migração {$version} já estava completa; versão registrada."];
        }

        // Estado parcial: parte presente, parte ausente — não aplicar DDL de forma cega.
        return [
            'ok'      => false,
            'reason'  => 'partial_migration',
            'message' => "Estado parcial detectado na migração {$version} ({$presentCount}/{$expectedTotal} objetos presentes): faltam "
                . implode(', ', $missing) . '. Abortado sem tentar correção destrutiva.',
        ];
    }

    private function ensureSchemaMigrationsTable(PDO $dbPdo): void
    {
        $dbPdo->exec("
            CREATE TABLE IF NOT EXISTS `schema_migrations` (
                `version` VARCHAR(64) NOT NULL PRIMARY KEY,
                `checksum` VARCHAR(64) NOT NULL,
                `applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    private function getAppliedMigration(PDO $dbPdo, string $version): ?array
    {
        $stmt = $dbPdo->prepare("SELECT version, checksum, applied_at FROM schema_migrations WHERE version = :v LIMIT 1");
        $stmt->execute([':v' => $version]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function recordMigration(PDO $dbPdo, string $version, string $checksum): void
    {
        $stmt = $dbPdo->prepare("
            INSERT INTO schema_migrations (version, checksum)
            VALUES (:v, :c)
            ON DUPLICATE KEY UPDATE checksum = VALUES(checksum), applied_at = CURRENT_TIMESTAMP
        ");
        $stmt->execute([':v' => $version, ':c' => $checksum]);
    }

    private function tableExists(PDO $dbPdo, string $table): bool
    {
        $stmt = $dbPdo->prepare("
            SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND TABLE_TYPE = 'BASE TABLE'
        ");
        $stmt->execute([':t' => $table]);
        return (int)$stmt->fetchColumn() > 0;
    }

    private function columnExists(PDO $dbPdo, string $table, string $column): bool
    {
        $stmt = $dbPdo->prepare("
            SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c
        ");
        $stmt->execute([':t' => $table, ':c' => $column]);
        return (int)$stmt->fetchColumn() > 0;
    }

    /**
     * Compatibiliza ENUM de users.role de versões anteriores deste mesmo projeto
     * ('operator','approver','publisher' -> 'responsible'). Não é aplicado a bancos legados,
     * pois o preflight interrompe antes em caso de schema estranho.
     *
     * @param string[] $steps
     */
    private function normalizeUsersRoleEnum(PDO $dbPdo, array &$steps): void
    {
        $colInfo = $dbPdo->query("SHOW COLUMNS FROM `users` LIKE 'role'")->fetch(PDO::FETCH_ASSOC);
        if ($colInfo && !str_contains((string)$colInfo['Type'], "'responsible'")) {
            $dbPdo->exec("ALTER TABLE `users` MODIFY COLUMN `role` ENUM('viewer', 'responsible', 'operator', 'approver', 'publisher') NOT NULL");
            $dbPdo->exec("UPDATE `users` SET `role` = 'responsible' WHERE `role` IN ('operator', 'approver', 'publisher')");
            $dbPdo->exec("ALTER TABLE `users` MODIFY COLUMN `role` ENUM('viewer', 'responsible') NOT NULL");
            $steps[] = 'ENUM users.role normalizado para (viewer, responsible).';
        }
    }
}
