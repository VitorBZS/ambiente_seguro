-- Seed base — executado no banco já selecionado pela conexão.
-- Idempotente (ON DUPLICATE KEY UPDATE). Nunca cria credenciais/contas padrão.

-- 1. Cidade base
INSERT INTO `cities` (`id`, `name`, `state`, `is_demo`)
VALUES ('MATAO-SP-DEMO', 'Matão-SP', 'SP', 1)
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`);

-- 2. Setores
INSERT INTO `sectors` (`id`, `city_id`, `name`, `description`)
VALUES 
('environment', 'MATAO-SP-DEMO', 'Bacia Hidrográfica e Meio Ambiente', 'Monitoramento fluvial e pluviométrico'),
('hillside', 'MATAO-SP-DEMO', 'Encosta e Estabilidade de Solo', 'Monitoramento geotécnico de risco de deslizamento')
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `description` = VALUES(`description`);

-- 3. Estações (com bankfull_level_cm)
INSERT INTO `stations` (`id`, `sector_id`, `device_uid`, `name`, `latitude`, `longitude`, `bankfull_level_cm`)
VALUES 
('STATION-01',       'environment', 'ESP32-SIM-01',   'Estação Simulador Principal', -21.6033000, -48.3656000, 300),
('STATION-RIVER-01', 'environment', 'ESP32-RIVER-01', 'Estação Rio Matão Centro', -21.6033000, -48.3656000, 300),
('STATION-HILL-01',  'hillside',    'ESP32-HILL-01',  'Estação Encosta Jardim Paraíso', -21.6150000, -48.3580000, 300)
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `latitude` = VALUES(`latitude`), `longitude` = VALUES(`longitude`), `bankfull_level_cm` = VALUES(`bankfull_level_cm`);

-- 4. Sensores — todos os 7 tipos em cada estação
-- Estação Simulador Principal (STATION-01) — sensores envelope v1.0
INSERT INTO `sensors` (`id`, `station_id`, `measurement`, `unit`, `is_active`)
VALUES
  ('SENSOR-RAIN-01',          'STATION-01', 'rain_rate_mm_h',  'mm/h',  1),
  ('SENSOR-TEMP_HUMIDITY-01', 'STATION-01', 'temperature_c',   '°C',    1),
  ('SENSOR-AIR_QUALITY-01',   'STATION-01', 'pm10_ug_m3',      'µg/m³', 1),
  ('SENSOR-SMOKE-01',         'STATION-01', 'ringelmann_grade','grade', 1),
  ('SENSOR-RIVER_LEVEL-01',   'STATION-01', 'level_cm',        'cm',    1),
  ('SENSOR-SOIL_MOISTURE-01', 'STATION-01', 'vwc_pct',         '%',     1),
  ('SENSOR-WIND-01',          'STATION-01', 'wind_speed_m_s',  'm/s',   1)
ON DUPLICATE KEY UPDATE `unit` = VALUES(`unit`), `is_active` = VALUES(`is_active`);
-- Estação Rio Matão Centro (STATION-RIVER-01)
INSERT INTO `sensors` (`id`, `station_id`, `measurement`, `unit`, `is_active`)
VALUES
  -- rain
  ('RAIN-01',         'STATION-RIVER-01', 'rain_rate_mm_h',       'mm/h',  1),
  -- temp_humidity
  ('THMID-RIVER-01',  'STATION-RIVER-01', 'temperature_c',        '°C',    1),
  ('THMID-RIVER-01H', 'STATION-RIVER-01', 'relative_humidity_pct','%',     1),
  -- air_quality
  ('AQ-RIVER-01-PM10','STATION-RIVER-01', 'pm10_ug_m3',           'µg/m³', 1),
  ('AQ-RIVER-01-PM25','STATION-RIVER-01', 'pm25_ug_m3',           'µg/m³', 1),
  ('AQ-RIVER-01-O3',  'STATION-RIVER-01', 'o3_ug_m3',             'µg/m³', 1),
  ('AQ-RIVER-01-CO',  'STATION-RIVER-01', 'co_ppm',               'ppm',   1),
  ('AQ-RIVER-01-NO2', 'STATION-RIVER-01', 'no2_ug_m3',            'µg/m³', 1),
  ('AQ-RIVER-01-SO2', 'STATION-RIVER-01', 'so2_ug_m3',            'µg/m³', 1),
  -- smoke
  ('SMOKE-RIVER-01',  'STATION-RIVER-01', 'ringelmann_grade',     'grade', 1),
  -- river_level
  ('RIVER-01-LVL',    'STATION-RIVER-01', 'level_cm',             'cm',    1),
  -- soil_moisture
  ('SOIL-RIVER-01',   'STATION-RIVER-01', 'vwc_pct',              '%',     1),
  -- wind
  ('WIND-RIVER-01-S', 'STATION-RIVER-01', 'wind_speed_m_s',       'm/s',   1),
  ('WIND-RIVER-01-D', 'STATION-RIVER-01', 'wind_direction_deg',   '°',     1),
  ('WIND-RIVER-01-G', 'STATION-RIVER-01', 'wind_gust_m_s',        'm/s',   1),

-- Estação Encosta Jardim Paraíso (STATION-HILL-01)
  -- rain
  ('RAIN-HILL-01',    'STATION-HILL-01',  'rain_rate_mm_h',       'mm/h',  1),
  -- temp_humidity
  ('THMID-HILL-01',   'STATION-HILL-01',  'temperature_c',        '°C',    1),
  ('THMID-HILL-01H',  'STATION-HILL-01',  'relative_humidity_pct','%',     1),
  -- air_quality
  ('AQ-HILL-01-PM10', 'STATION-HILL-01',  'pm10_ug_m3',           'µg/m³', 1),
  ('AQ-HILL-01-PM25', 'STATION-HILL-01',  'pm25_ug_m3',           'µg/m³', 1),
  ('AQ-HILL-01-O3',   'STATION-HILL-01',  'o3_ug_m3',             'µg/m³', 1),
  ('AQ-HILL-01-CO',   'STATION-HILL-01',  'co_ppm',               'ppm',   1),
  ('AQ-HILL-01-NO2',  'STATION-HILL-01',  'no2_ug_m3',            'µg/m³', 1),
  ('AQ-HILL-01-SO2',  'STATION-HILL-01',  'so2_ug_m3',            'µg/m³', 1),
  -- smoke
  ('SMOKE-HILL-01',   'STATION-HILL-01',  'ringelmann_grade',     'grade', 1),
  -- river_level (nível de lençol freático na encosta)
  ('RIVER-HILL-01',   'STATION-HILL-01',  'level_cm',             'cm',    1),
  -- soil_moisture
  ('SOIL-01',         'STATION-HILL-01',  'vwc_pct',              '%',     1),
  -- wind
  ('WIND-HILL-01-S',  'STATION-HILL-01',  'wind_speed_m_s',       'm/s',   1),
  ('WIND-HILL-01-D',  'STATION-HILL-01',  'wind_direction_deg',   '°',     1),
  ('WIND-HILL-01-G',  'STATION-HILL-01',  'wind_gust_m_s',        'm/s',   1)
ON DUPLICATE KEY UPDATE `unit` = VALUES(`unit`), `is_active` = VALUES(`is_active`);

-- 5. Remove contas legadas (sem credenciais padrão no seed)
DELETE FROM `users`
WHERE `username` IN ('viewer_demo', 'operator_demo', 'approver_demo', 'publisher_demo');

-- 6. Regras determinísticas do Risk Engine (limiares padrão)
INSERT INTO `risk_rules` (`dimension`, `attention_min`, `critical_min`, `is_active`)
VALUES 
('rain_1h',    15.00, 30.00,  1),
('rain_6h',    30.00, 60.00,  1),
('rain_24h',   50.00, 100.00, 1),
('water_level',60.00, 80.00,  1),
('soil_moisture',70.00, 85.00, 1)
ON DUPLICATE KEY UPDATE `attention_min` = VALUES(`attention_min`), `critical_min` = VALUES(`critical_min`), `is_active` = VALUES(`is_active`);

-- 7. Versão de Prompt IA (educacional/simulado)
INSERT INTO `prompt_versions` (`name`, `version`, `prompt_text`, `is_active`)
VALUES 
('bulletin_generator_v1', 1, 'Você é um assistente educacional do simulador Ambiente Seguro. Gere rascunhos de boletins simulados baseados estritamente nos dados de telemetria validados e trechos documentais aprovados fornecidos. Não apresente o conteúdo como alerta oficial da Defesa Civil nem altere classificações determinísticas.', 1)
ON DUPLICATE KEY UPDATE `prompt_text` = VALUES(`prompt_text`);

-- 8. Corpus RAG: nenhum chunk artificial ou draft_for_human_review é ativado no seed.
-- Fontes e chunks devem passar por curadoria e aprovação explícita antes da ingestão.
