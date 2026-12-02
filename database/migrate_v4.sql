-- ============================================================
-- Migrate v4 — Ambiente Seguro
--
-- Objetivo: corrigir o escopo da idempotência de telemetria para o
-- simulador multi-usuário. A chave única legada
--   unique_sensor_measurement_timestamp (sensor_id, measurement, timestamp)
-- NÃO distinguia proprietário (owner_id) nem execução (run_id). Como o
-- simulador usa o mesmo sensor_id por tipo (ex.: SENSOR-RAIN-01) para todos
-- os usuários/execuções, duas execuções distintas (ou dois usuários distintos)
-- no mesmo instante colidiam: o segundo lote recebia 1062 e era descartado
-- como "duplicate_ignored", misturando/derrubando dados de execuções diferentes.
--
-- Correção: recriar a idempotência já escopada por sensor, proprietário e
-- execução, mantendo a proteção contra reenvio dentro da mesma execução.
--
-- Segurança/idempotência:
--  - Não usa DROP TABLE/DATABASE/TRUNCATE.
--  - Guardas em information_schema + IF NOT EXISTS permitem reexecução.
--  - Adiciona a nova chave ANTES de remover a antiga, porque a FK
--    fk_telemetry_sensor(sensor_id) precisa de um índice com sensor_id como
--    prefixo (a nova chave começa por sensor_id e satisfaz o requisito).
-- ============================================================

-- 1. Nova chave única escopada por proprietário e execução.
--    Inclui sensor_id como prefixo para atender a FK fk_telemetry_sensor.
ALTER TABLE `telemetry`
    ADD UNIQUE KEY IF NOT EXISTS `unique_sensor_measurement_run_ts`
        (`sensor_id`, `owner_id`, `run_id`, `measurement`, `timestamp`);

-- 2. Remove a chave única legada (sensor_id, measurement, timestamp), que
--    permitia colisão entre execuções/usuários distintos.
SET @has_legacy := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'telemetry'
      AND INDEX_NAME = 'unique_sensor_measurement_timestamp');
SET @sql := IF(@has_legacy > 0,
    'ALTER TABLE `telemetry` DROP INDEX `unique_sensor_measurement_timestamp`',
    'DO 0');
PREPARE v4_stmt FROM @sql;
EXECUTE v4_stmt;
DEALLOCATE PREPARE v4_stmt;
