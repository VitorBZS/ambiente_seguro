-- ============================================================
-- Migrate v2 — Ambiente Seguro
-- Aplique após schema.sql estar carregado.
--
-- Idempotência: as etapas ADD COLUMN / INDEX usam IF NOT EXISTS (MariaDB 10.4+).
-- As etapas ADD CONSTRAINT (chaves estrangeiras) NÃO podem ser repetidas com
-- segurança (MariaDB não suporta IF NOT EXISTS para constraints). Elas são
-- protegidas pelo registro em `schema_migrations` (versão "v2") executado por
-- database/MigrationRunner.php, que também aborta em estado parcial.
-- ============================================================

-- ----------------------------------------------------------------
-- A) Alterar tabela users: email, verificação, reset de senha
-- ----------------------------------------------------------------
ALTER TABLE `users`
  ADD COLUMN IF NOT EXISTS `email` VARCHAR(254) NOT NULL DEFAULT '' AFTER `username`,
  ADD COLUMN IF NOT EXISTS `email_verified` TINYINT(1) NOT NULL DEFAULT 0 AFTER `email`,
  ADD COLUMN IF NOT EXISTS `email_verification_token` VARCHAR(64) NULL AFTER `email_verified`,
  ADD COLUMN IF NOT EXISTS `password_reset_token` VARCHAR(64) NULL AFTER `email_verification_token`,
  ADD COLUMN IF NOT EXISTS `password_reset_expires` DATETIME NULL AFTER `password_reset_token`,
  ADD UNIQUE KEY IF NOT EXISTS `unique_users_email` (`email`);

-- ----------------------------------------------------------------
-- B) Owner isolation — adicionar owner_id às tabelas relevantes
-- ----------------------------------------------------------------

-- risk_assessments
ALTER TABLE `risk_assessments`
  ADD COLUMN IF NOT EXISTS `owner_id` INT NULL AFTER `station_id`;
-- ADD CONSTRAINT não suporta IF NOT EXISTS no MariaDB; guarda via information_schema
-- para tornar a etapa idempotente (segura de repetir).
SET @as_fk := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'risk_assessments' AND CONSTRAINT_NAME = 'fk_risk_owner');
SET @as_sql := IF(@as_fk = 0,
  'ALTER TABLE `risk_assessments` ADD CONSTRAINT `fk_risk_owner` FOREIGN KEY (`owner_id`) REFERENCES `users` (`id`) ON DELETE SET NULL',
  'DO 0');
PREPARE as_stmt FROM @as_sql;
EXECUTE as_stmt;
DEALLOCATE PREPARE as_stmt;

-- bulletins
ALTER TABLE `bulletins`
  ADD COLUMN IF NOT EXISTS `owner_id` INT NULL AFTER `assessment_id`;
SET @as_fk := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'bulletins' AND CONSTRAINT_NAME = 'fk_bulletins_owner');
SET @as_sql := IF(@as_fk = 0,
  'ALTER TABLE `bulletins` ADD CONSTRAINT `fk_bulletins_owner` FOREIGN KEY (`owner_id`) REFERENCES `users` (`id`) ON DELETE SET NULL',
  'DO 0');
PREPARE as_stmt FROM @as_sql;
EXECUTE as_stmt;
DEALLOCATE PREPARE as_stmt;

-- telemetry
ALTER TABLE `telemetry`
  ADD COLUMN IF NOT EXISTS `owner_id` INT NULL AFTER `station_id`;
SET @as_fk := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'telemetry' AND CONSTRAINT_NAME = 'fk_telemetry_owner');
SET @as_sql := IF(@as_fk = 0,
  'ALTER TABLE `telemetry` ADD CONSTRAINT `fk_telemetry_owner` FOREIGN KEY (`owner_id`) REFERENCES `users` (`id`) ON DELETE SET NULL',
  'DO 0');
PREPARE as_stmt FROM @as_sql;
EXECUTE as_stmt;
DEALLOCATE PREPARE as_stmt;

-- ----------------------------------------------------------------
-- C) Adicionar expires_at em bulletins e atualizar ENUM de status
-- ----------------------------------------------------------------
ALTER TABLE `bulletins`
  ADD COLUMN IF NOT EXISTS `expires_at` DATETIME NULL AFTER `updated_at`,
  MODIFY COLUMN `status` ENUM('GENERATED','ACCEPTED') NOT NULL DEFAULT 'GENERATED';

-- ----------------------------------------------------------------
-- D) Tabela de quota de uso de IA
-- ----------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ai_usage_quota` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,
  `hour_key` VARCHAR(16) NOT NULL COMMENT 'YYYY-MM-DD-HH',
  `day_key` VARCHAR(10) NOT NULL COMMENT 'YYYY-MM-DD',
  `hourly_count` INT NOT NULL DEFAULT 0,
  `daily_count` INT NOT NULL DEFAULT 0,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_quota_user_hour` (`user_id`, `hour_key`),
  CONSTRAINT `fk_quota_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------
-- E) Adicionar coluna bankfull_level_cm em stations
-- ----------------------------------------------------------------
ALTER TABLE `stations`
  ADD COLUMN IF NOT EXISTS `bankfull_level_cm` INT NULL DEFAULT 300;

-- ----------------------------------------------------------------
-- Atualizar sensores existentes para o novo esquema de sensor_type
-- (seed.sql irá inserir os novos sensores; aqui apenas ajustamos
--  a coluna measurement para compatibilidade se necessário)
-- ----------------------------------------------------------------


-- ----------------------------------------------------------------
-- F) RiskEngine v1.0 & Telemetry v1.0 (adicionado por @risk-engine)
-- ----------------------------------------------------------------
ALTER TABLE `risk_assessments`
  MODIFY COLUMN `risk_level` ENUM('NORMAL','OBSERVATION','ATTENTION','ALERT','CRITICAL','INDETERMINATE') NOT NULL;

ALTER TABLE `telemetry`
  ADD COLUMN IF NOT EXISTS `measurement_id` VARCHAR(36) NULL AFTER `id`,
  ADD COLUMN IF NOT EXISTS `sensor_type` VARCHAR(50) NULL AFTER `sensor_id`,
  ADD COLUMN IF NOT EXISTS `quality_state` ENUM('VALID','SUSPECT','INVALID') NOT NULL DEFAULT 'VALID' AFTER `quality_effective`,
  ADD COLUMN IF NOT EXISTS `sequence` INT NULL AFTER `quality_state`,
  ADD COLUMN IF NOT EXISTS `received_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP AFTER `timestamp`,
  ADD UNIQUE KEY IF NOT EXISTS `unique_measurement_id_field` (`measurement_id`, `measurement`),
  ADD INDEX IF NOT EXISTS `idx_telemetry_measurement_id` (`measurement_id`);

-- ----------------------------------------------------------------
-- G) Estação e sensores padrão do Simulador v1.0 (STATION-01)
-- ----------------------------------------------------------------
-- Removido da migração: os INSERTs de dados (cidade/setor/estação/sensores DEMO)
-- pertencem ao seed.sql, que roda DEPOIS das migrations e já popula `cities` e
-- `sectors`. Insistir aqui violava `fk_stations_sector` (errno 1452) porque
-- `sectors` ainda está vazio durante a fase de schema/migration.
-- Ver database/seed.sql (STATION-01 e SENSOR-*-01).
