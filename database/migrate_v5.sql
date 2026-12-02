-- ============================================================
-- Migrate v5 — Ambiente Seguro
--
-- Objetivo: registrar a ORIGEM da geração de cada boletim, para que a
-- interface possa indicar corretamente:
--   - "gerado por IA" somente quando uma chamada real ao provedor foi
--     concluída com sucesso;
--   - "resumo automático" (sem IA) quando o provedor não está configurado
--     ou está indisponível.
--
-- A coluna armazena apenas um valor interno curto ('ai' ou 'fallback').
-- O suporte documental (RAG) continua derivado de `citations_json`.
--
-- Idempotência: ADD COLUMN IF NOT EXISTS (MariaDB 10.4+). Não usa
-- DROP TABLE/DATABASE nem TRUNCATE; não altera dados existentes.
-- ============================================================

ALTER TABLE `bulletins`
    ADD COLUMN IF NOT EXISTS `generation_source` VARCHAR(16) NULL AFTER `citations_json`;
