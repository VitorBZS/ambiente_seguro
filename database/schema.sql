-- Schema Ambiente Seguro (MariaDB)
-- Este arquivo é independente do nome do banco: o banco alvo é selecionado
-- pela conexão (DB_NAME explícito em database/migrate.php). NÃO contém
-- CREATE DATABASE/USE para nunca apontar silenciosamente ao banco legado.

-- Cidades DEMO
CREATE TABLE IF NOT EXISTS `cities` (
    `id` VARCHAR(50) NOT NULL PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `state` VARCHAR(2) NOT NULL,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Setores
CREATE TABLE IF NOT EXISTS `sectors` (
    `id` VARCHAR(50) NOT NULL PRIMARY KEY,
    `city_id` VARCHAR(50) NOT NULL,
    `name` VARCHAR(100) NOT NULL,
    `description` TEXT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_sectors_city` FOREIGN KEY (`city_id`) REFERENCES `cities` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Estações
CREATE TABLE IF NOT EXISTS `stations` (
    `id` VARCHAR(50) NOT NULL PRIMARY KEY,
    `sector_id` VARCHAR(50) NOT NULL,
    `device_uid` VARCHAR(50) NOT NULL,
    `name` VARCHAR(100) NOT NULL,
    `latitude` DECIMAL(10, 7) NOT NULL,
    `longitude` DECIMAL(10, 7) NOT NULL,
    `bankfull_level_cm` INT NULL DEFAULT 300,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_stations_sector` FOREIGN KEY (`sector_id`) REFERENCES `sectors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sensores
CREATE TABLE IF NOT EXISTS `sensors` (
    `id` VARCHAR(50) NOT NULL PRIMARY KEY,
    `station_id` VARCHAR(50) NOT NULL,
    `measurement` VARCHAR(50) NOT NULL,
    `unit` VARCHAR(20) NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_sensors_station` FOREIGN KEY (`station_id`) REFERENCES `stations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Telemetria com chave UNIQUE para idempotência
CREATE TABLE IF NOT EXISTS `telemetry` (
    `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `station_id` VARCHAR(50) NOT NULL,
    `sensor_id` VARCHAR(50) NOT NULL,
    `measurement` VARCHAR(50) NOT NULL,
    `value` DECIMAL(10, 4) NOT NULL,
    `unit` VARCHAR(20) NOT NULL,
    `quality_effective` DECIMAL(3, 2) NOT NULL DEFAULT 1.00,
    `is_late` TINYINT(1) NOT NULL DEFAULT 0,
    `timestamp` DATETIME(3) NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_sensor_measurement_timestamp` (`sensor_id`, `measurement`, `timestamp`),
    INDEX `idx_telemetry_station_measurement` (`station_id`, `measurement`, `timestamp`),
    INDEX `idx_telemetry_created_at` (`created_at`),
    CONSTRAINT `fk_telemetry_station` FOREIGN KEY (`station_id`) REFERENCES `stations` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_telemetry_sensor` FOREIGN KEY (`sensor_id`) REFERENCES `sensors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Avaliação de Risco (Risk Engine)
CREATE TABLE IF NOT EXISTS `risk_assessments` (
    `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `station_id` VARCHAR(50) NOT NULL,
    `score_final` INT NULL,
    `risk_level` ENUM('NORMAL', 'OBSERVATION', 'ATTENTION', 'ALERT', 'CRITICAL', 'INDETERMINATE') NOT NULL,
    `details_json` LONGTEXT NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_risk_station` (`station_id`, `created_at`),
    CONSTRAINT `fk_risk_station` FOREIGN KEY (`station_id`) REFERENCES `stations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Regras e Thresholds do Risk Engine
CREATE TABLE IF NOT EXISTS `risk_rules` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `dimension` VARCHAR(50) NOT NULL UNIQUE,
    `attention_min` DECIMAL(10, 2) NOT NULL,
    `critical_min` DECIMAL(10, 2) NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Usuários e RBAC (viewer e responsible)
CREATE TABLE IF NOT EXISTS `users` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `username` VARCHAR(50) NOT NULL UNIQUE,
    `password_hash` VARCHAR(255) NOT NULL,
    `role` ENUM('viewer', 'responsible') NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Boletins da Defesa Civil
CREATE TABLE IF NOT EXISTS `bulletins` (
    `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `assessment_id` BIGINT NULL,
    `title` VARCHAR(200) NOT NULL,
    `content` TEXT NOT NULL,
    `status` ENUM('GENERATED', 'PENDING_APPROVAL', 'APPROVED', 'REJECTED', 'PUBLISHED') NOT NULL DEFAULT 'GENERATED',
    `approval_id` VARCHAR(100) NULL,
    `version` INT NOT NULL DEFAULT 1,
    `created_by` INT NULL,
    `reviewed_by` INT NULL,
    `published_by` INT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_bulletins_assessment` FOREIGN KEY (`assessment_id`) REFERENCES `risk_assessments` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_bulletins_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_bulletins_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_bulletins_publisher` FOREIGN KEY (`published_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ocorrências registradas
CREATE TABLE IF NOT EXISTS `occurrences` (
    `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(200) NOT NULL,
    `description` TEXT NOT NULL,
    `station_id` VARCHAR(50) NOT NULL,
    `assessment_id` BIGINT NULL,
    `status` ENUM('OPEN', 'IN_PROGRESS', 'RESOLVED', 'CLOSED') NOT NULL DEFAULT 'OPEN',
    `created_by` INT NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_occurrences_station` FOREIGN KEY (`station_id`) REFERENCES `stations` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_occurrences_assessment` FOREIGN KEY (`assessment_id`) REFERENCES `risk_assessments` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_occurrences_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Trilha de auditoria imutável
CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `actor_type` VARCHAR(50) NOT NULL,
    `actor_id` VARCHAR(100) NULL,
    `action` VARCHAR(100) NOT NULL,
    `entity_type` VARCHAR(50) NOT NULL,
    `entity_id` VARCHAR(100) NOT NULL,
    `before_json` LONGTEXT NULL,
    `after_json` LONGTEXT NULL,
    `ip_address` VARCHAR(45) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_audit_entity` (`entity_type`, `entity_id`),
    INDEX `idx_audit_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Versões de Prompt para IA
CREATE TABLE IF NOT EXISTS `prompt_versions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `version` INT NOT NULL DEFAULT 1,
    `prompt_text` TEXT NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_prompt_name_version` (`name`, `version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Document Chunks para RAG via FULLTEXT
CREATE TABLE IF NOT EXISTS `document_chunks` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(200) NOT NULL,
    `section` VARCHAR(100) NOT NULL,
    `content` TEXT NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_chunk_title_section` (`title`, `section`),
    FULLTEXT KEY `idx_chunk_fulltext` (`title`, `section`, `content`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

