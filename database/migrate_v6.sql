-- ============================================================
-- Migrate v6 — Ambiente Seguro
--
-- Objetivo: cache de previsão meteorológica REAL (fonte externa
-- verificável). Separa os dados de clima real dos dados simulados
-- do usuário: nada aqui é calculado por IA/RAG nem derivado do
-- simulador.
--
-- A tabela guarda a resposta já normalizada da fonte, com os
-- horários de observação/atualização e a validade do cache, de modo
-- que o Painel saiba quando os dados estão desatualizados.
--
-- Idempotência: CREATE TABLE IF NOT EXISTS. Não usa DROP/TRUNCATE
-- nem altera tabelas/dados existentes.
-- ============================================================

CREATE TABLE IF NOT EXISTS `weather_cache` (
    `cache_key`    VARCHAR(191) NOT NULL PRIMARY KEY,
    `provider`     VARCHAR(50)  NOT NULL,
    `location_key` VARCHAR(120) NOT NULL,
    `payload_json` LONGTEXT     NOT NULL,
    `fetched_at`   DATETIME     NOT NULL,
    `expires_at`   DATETIME     NOT NULL,
    `created_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_weather_cache_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
