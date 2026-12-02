-- ============================================================
-- Migrate v3 — Ambiente Seguro
-- Versioned migration: isolamento por run_id, hashing/expiração de tokens,
-- rate limiting em DB, quota global de IA, rastreabilidade e aprovação RAG,
-- e padronização de unidades canônicas.
-- ============================================================

-- 1. Controle de versão de migrations
CREATE TABLE IF NOT EXISTS `schema_migrations` (
    `version` VARCHAR(64) NOT NULL PRIMARY KEY,
    `checksum` VARCHAR(64) NOT NULL,
    `applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Expiração do token de verificação de e-mail
ALTER TABLE `users`
    ADD COLUMN IF NOT EXISTS `email_verification_expires` DATETIME NULL AFTER `email_verification_token`;

-- 3. Identificador de execução/lote (run_id) para isolamento e recusa exata
ALTER TABLE `telemetry`
    ADD COLUMN IF NOT EXISTS `run_id` VARCHAR(64) NULL AFTER `owner_id`,
    ADD INDEX IF NOT EXISTS `idx_telemetry_owner_run` (`owner_id`, `run_id`);

ALTER TABLE `risk_assessments`
    ADD COLUMN IF NOT EXISTS `run_id` VARCHAR(64) NULL AFTER `owner_id`,
    ADD INDEX IF NOT EXISTS `idx_risk_owner_run` (`owner_id`, `run_id`);

ALTER TABLE `bulletins`
    ADD COLUMN IF NOT EXISTS `run_id` VARCHAR(64) NULL AFTER `owner_id`,
    ADD COLUMN IF NOT EXISTS `citations_json` LONGTEXT NULL AFTER `content`,
    ADD INDEX IF NOT EXISTS `idx_bulletins_owner_run` (`owner_id`, `run_id`);

-- 4. Rate limiting persistente em banco (não dependente apenas de sessão)
CREATE TABLE IF NOT EXISTS `rate_limits` (
    `key_hash` VARCHAR(64) NOT NULL PRIMARY KEY,
    `hits` INT NOT NULL DEFAULT 1,
    `window_start` DATETIME NOT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Quota global de chamadas de IA (concorrência atômica)
CREATE TABLE IF NOT EXISTS `ai_global_quota` (
    `quota_key` VARCHAR(32) NOT NULL PRIMARY KEY,
    `hits` INT NOT NULL DEFAULT 0,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Fontes e Chunks do RAG com rastreabilidade e estado de aprovação
CREATE TABLE IF NOT EXISTS `document_sources` (
    `id` VARCHAR(32) NOT NULL PRIMARY KEY,
    `title` VARCHAR(255) NOT NULL,
    `issuer` VARCHAR(255) NOT NULL,
    `author` VARCHAR(255) NULL,
    `publication_date` VARCHAR(64) NULL,
    `version` VARCHAR(64) NULL,
    `jurisdiction` VARCHAR(255) NULL,
    `source_url` TEXT NULL,
    `license_or_usage_terms` TEXT NULL,
    `status` ENUM('draft_for_human_review','approved','pending_permission','pending_document','excluded') NOT NULL DEFAULT 'pending_document',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `document_chunks`
    ADD COLUMN IF NOT EXISTS `chunk_code` VARCHAR(64) NULL AFTER `id`,
    ADD COLUMN IF NOT EXISTS `source_id` VARCHAR(32) NULL AFTER `chunk_code`,
    ADD COLUMN IF NOT EXISTS `printed_page` INT NULL AFTER `section`,
    ADD COLUMN IF NOT EXISTS `citation` TEXT NULL AFTER `content`,
    ADD COLUMN IF NOT EXISTS `topics_json` TEXT NULL AFTER `citation`,
    ADD COLUMN IF NOT EXISTS `status` ENUM('draft_for_human_review','approved','pending','excluded') NOT NULL DEFAULT 'draft_for_human_review' AFTER `topics_json`,
    ADD UNIQUE KEY IF NOT EXISTS `unique_chunk_code` (`chunk_code`);

-- 7. Padronização de unidades canônicas em sensores existentes
UPDATE `sensors` SET `unit` = '°C' WHERE `unit` = 'C';
UPDATE `sensors` SET `unit` = 'µg/m³' WHERE `unit` = 'ug/m3';
UPDATE `sensors` SET `unit` = '°' WHERE `unit` = 'deg';
