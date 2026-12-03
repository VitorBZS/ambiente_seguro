<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Services/AuditService.php';
require_once __DIR__ . '/../src/Services/IQArService.php';
require_once __DIR__ . '/../src/Services/RiskEngine.php';
require_once __DIR__ . '/../src/Services/TelemetryService.php';
require_once __DIR__ . '/../src/Services/RAGService.php';
require_once __DIR__ . '/../src/AI/AIProviderInterface.php';
require_once __DIR__ . '/../src/AI/GeminiAIProvider.php';
require_once __DIR__ . '/../src/Services/BulletinService.php';
require_once __DIR__ . '/../src/Auth/AuthService.php';

use AmbienteSeguro\Services\RiskEngine;
use AmbienteSeguro\Services\IQArService;
use AmbienteSeguro\Services\TelemetryService;
use AmbienteSeguro\Services\BulletinService;
use AmbienteSeguro\AI\AIProviderInterface;

$passed = 0;
$failed = 0;

function assertEq($actual, $expected, string $label): void {
    global $passed, $failed;
    if ($actual === $expected) {
        $passed++;
    } else {
        $failed++;
        echo "[FAIL] {$label}: expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n";
    }
}

function assertTrue(bool $cond, string $label): void {
    assertEq($cond, true, $label);
}

// Create SQLite in-memory DB compatible with v2 schema
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('NOW', fn() => gmdate('Y-m-d H:i:s'), 0);
$pdo->sqliteCreateFunction('UNIX_TIMESTAMP', fn(?string $dt = null) => $dt ? (int)strtotime($dt) : time());

$pdo->exec("
CREATE TABLE users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL UNIQUE,
    email TEXT NOT NULL DEFAULT '',
    email_verified INTEGER NOT NULL DEFAULT 0,
    email_verification_token TEXT NULL,
    email_verification_expires TEXT NULL,
    password_reset_token TEXT NULL,
    password_reset_expires TEXT NULL,
    password_hash TEXT NOT NULL,
    role TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE stations (
    id TEXT PRIMARY KEY,
    sector_id TEXT NOT NULL,
    device_uid TEXT NOT NULL,
    name TEXT NOT NULL,
    latitude REAL NOT NULL,
    longitude REAL NOT NULL,
    bankfull_level_cm INTEGER DEFAULT 300,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE sensors (
    id TEXT PRIMARY KEY,
    station_id TEXT NOT NULL,
    measurement TEXT NOT NULL,
    unit TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE telemetry (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    measurement_id TEXT NULL,
    station_id TEXT NOT NULL,
    owner_id INTEGER NULL,
    run_id TEXT NULL,
    sensor_id TEXT NOT NULL,
    sensor_type TEXT NULL,
    measurement TEXT NOT NULL,
    value REAL NOT NULL,
    unit TEXT NOT NULL,
    quality_effective REAL NOT NULL DEFAULT 1.0,
    quality_state TEXT NOT NULL DEFAULT 'VALID',
    sequence INTEGER NULL,
    is_late INTEGER NOT NULL DEFAULT 0,
    timestamp TEXT NOT NULL,
    received_at TEXT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(measurement_id, measurement)
);
CREATE TABLE risk_assessments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    station_id TEXT NOT NULL,
    owner_id INTEGER NULL,
    run_id TEXT NULL,
    score_final INTEGER NULL,
    risk_level TEXT NOT NULL,
    details_json TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE bulletins (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    assessment_id INTEGER NULL,
    owner_id INTEGER NULL,
    run_id TEXT NULL,
    title TEXT NOT NULL,
    content TEXT NOT NULL,
    citations_json TEXT NULL,
    generation_source TEXT NULL,
    status TEXT NOT NULL DEFAULT 'GENERATED',
    approval_id TEXT NULL,
    version INTEGER NOT NULL DEFAULT 1,
    created_by INTEGER NULL,
    reviewed_by INTEGER NULL,
    published_by INTEGER NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at TEXT NULL
);
CREATE TABLE ai_usage_quota (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    hour_key TEXT NOT NULL,
    day_key TEXT NOT NULL,
    hourly_count INTEGER NOT NULL DEFAULT 0,
    daily_count INTEGER NOT NULL DEFAULT 0,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(user_id, hour_key)
);
CREATE TABLE ai_global_quota (
    quota_key TEXT PRIMARY KEY,
    hits INTEGER NOT NULL DEFAULT 0,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE rate_limits (
    key_hash TEXT PRIMARY KEY,
    hits INTEGER NOT NULL DEFAULT 1,
    window_start TEXT NOT NULL,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    actor_type TEXT NOT NULL,
    actor_id TEXT NULL,
    action TEXT NOT NULL,
    entity_type TEXT NOT NULL,
    entity_id TEXT NOT NULL,
    before_json TEXT NULL,
    after_json TEXT NULL,
    ip_address TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE document_sources (
    id TEXT PRIMARY KEY,
    title TEXT NOT NULL,
    issuer TEXT NOT NULL,
    author TEXT NULL,
    publication_date TEXT NULL,
    version TEXT NULL,
    jurisdiction TEXT NULL,
    source_url TEXT NULL,
    license_or_usage_terms TEXT NULL,
    status TEXT NOT NULL DEFAULT 'pending_document',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE document_chunks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    chunk_code TEXT NULL,
    source_id TEXT NULL,
    title TEXT NOT NULL,
    section TEXT NOT NULL,
    printed_page INTEGER NULL,
    content TEXT NOT NULL,
    citation TEXT NULL,
    topics_json TEXT NULL,
    status TEXT NOT NULL DEFAULT 'draft_for_human_review',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
");

// Seed test users & station & sensors
$hash = password_hash('Secret#123', PASSWORD_BCRYPT);
$pdo->exec("INSERT INTO users (id, username, email, email_verified, password_hash, role) VALUES
    (1, 'user1@test.com', 'user1@test.com', 1, '{$hash}', 'responsible'),
    (2, 'user2@test.com', 'user2@test.com', 0, '{$hash}', 'viewer')
");
$pdo->exec("INSERT INTO stations (id, sector_id, device_uid, name, latitude, longitude, bankfull_level_cm) VALUES
    ('STATION-01', 'environment', 'ESP32-SIM-01', 'Estação 01', -21.6, -48.36, 300)");
$pdo->exec("INSERT INTO sensors (id, station_id, measurement, unit, is_active) VALUES
    ('SENSOR-RAIN-01', 'STATION-01', 'rain_rate_mm_h', 'mm/h', 1),
    ('SENSOR-TEMP_HUMIDITY-01', 'STATION-01', 'temperature_c', '°C', 1),
    ('SENSOR-AIR_QUALITY-01', 'STATION-01', 'pm10_ug_m3', 'µg/m³', 1),
    ('SENSOR-SMOKE-01', 'STATION-01', 'ringelmann_grade', 'grade', 1),
    ('SENSOR-RIVER_LEVEL-01', 'STATION-01', 'level_cm', 'cm', 1),
    ('SENSOR-SOIL_MOISTURE-01', 'STATION-01', 'vwc_pct', '%', 1),
    ('SENSOR-WIND-01', 'STATION-01', 'wind_speed_m_s', 'm/s', 1)");

// ------------------------------------------------------------------
// 1. RiskEngine v1.0 — Escala de Chuva (11 faixas, mm/h) & Thresholds
//    Escala interna experimental (chunk INT-R01-CH001):
//      <0,5 Sem chuva | 0,5–<1 Garoa | 1–<1,5 Muito fraca | 1,5–<3 Fraca
//      3–<6 Moderada fraca | 6–<12 Moderada | 12–<25 Moderada forte
//      25–<50 Forte | 50–<100 Muito forte | 100–<200 Muitíssimo forte
//      >=200 Extrema
// ------------------------------------------------------------------
$riskEngine = new RiskEngine($pdo);
$ref = new ReflectionClass($riskEngine);

$mRain = $ref->getMethod('classifyRainRate');
$mRain->setAccessible(true);
// Limites: imediatamente abaixo, iguais e acima de cada fronteira da escala.
$rainCases = [
    [0.0,    'Sem chuva',        'NORMAL'],      // abaixo de 0,5
    [0.49,   'Sem chuva',        'NORMAL'],      // logo abaixo de 0,5
    [0.5,    'Garoa',            'OBSERVATION'], // igual a 0,5
    [0.99,   'Garoa',            'OBSERVATION'], // logo abaixo de 1
    [1.0,    'Muito fraca',      'OBSERVATION'], // igual a 1
    [1.49,   'Muito fraca',      'OBSERVATION'], // logo abaixo de 1,5
    [1.5,    'Fraca',            'OBSERVATION'], // igual a 1,5
    [2.99,   'Fraca',            'OBSERVATION'], // logo abaixo de 3
    [3.0,    'Moderada fraca',   'ATTENTION'],   // igual a 3
    [5.99,   'Moderada fraca',   'ATTENTION'],   // logo abaixo de 6
    [6.0,    'Moderada',         'ATTENTION'],   // igual a 6
    [10.0,   'Moderada',         'ATTENTION'],   // caso exigido: 10 mm/h
    [11.99,  'Moderada',         'ATTENTION'],   // logo abaixo de 12
    [12.0,   'Moderada forte',   'ALERT'],       // igual a 12
    [24.99,  'Moderada forte',   'ALERT'],       // logo abaixo de 25
    [25.0,   'Forte',            'ALERT'],       // igual a 25
    [49.99,  'Forte',            'ALERT'],       // logo abaixo de 50
    [50.0,   'Muito forte',      'CRITICAL'],    // igual a 50
    [99.99,  'Muito forte',      'CRITICAL'],    // logo abaixo de 100
    [100.0,  'Muitíssimo forte', 'CRITICAL'],    // igual a 100
    [199.99, 'Muitíssimo forte', 'CRITICAL'],    // logo abaixo de 200
    [200.0,  'Extrema',          'CRITICAL'],    // igual a 200
    [250.0,  'Extrema',          'CRITICAL'],    // acima de 200
];
foreach ($rainCases as [$rate, $cat, $st]) {
    [$gotCat, $gotSt] = $mRain->invoke($riskEngine, $rate);
    assertEq($gotCat, $cat, "Rain category {$rate}");
    assertEq($gotSt, $st, "Rain state {$rate}");
}

// Caso explícito exigido: 10 mm/h deve ser "Moderada" pela escala interna INT-R01-CH001.
[$tenCat, $tenSt] = $mRain->invoke($riskEngine, 10.0);
assertEq($tenCat, 'Moderada', 'Rain 10 mm/h category is Moderada');
assertTrue($tenCat !== 'Crítica' && $tenCat !== 'CRITICAL', 'Rain 10 mm/h is never Crítica');
assertTrue($tenSt !== 'CRITICAL', 'Rain 10 mm/h state is not CRITICAL');

// O conteúdo do boletim traz recomendações à população com base nas leituras,
// sem repetir os dados brutos (estes são exibidos nos cards da interface).
// Usa o provedor em modo resumo automático (sem IA) — sem dependência de rede.
$aiProvider = new \AmbienteSeguro\AI\GeminiAIProvider('dummy_mock_key');
$bulletin = $aiProvider->generateBulletin([
    'risk_level' => 'ATTENTION',
    'details'    => [
        'overall_state' => 'ATTENTION',
        'dimensions'    => [
            'rain' => ['state' => 'ATTENTION', 'category' => 'Moderada', 'rate_mm_h' => 10.0],
        ],
    ],
], []);
$bulletinText = mb_strtolower((string)($bulletin['content'] ?? ''), 'UTF-8');
assertTrue(str_contains($bulletinText, 'chuva'), 'New bulletin brings a rain recommendation');
assertTrue(str_contains($bulletinText, 'recomendações à população'), 'New bulletin includes recommendation heading');
assertTrue(!str_contains($bulletinText, '10 mm/h'), 'New bulletin does not repeat raw rain rate in content');
assertTrue(!str_contains(mb_strtoupper((string)($bulletin['title'] ?? ''), 'UTF-8'), '[SIMULADO]'), 'New bulletin title does not include SIMULADO prefix');

$mRiver = $ref->getMethod('classifyRiverPct');
$mRiver->setAccessible(true);
assertEq($mRiver->invoke($riskEngine, 0.0), 'NORMAL', 'River 0%');
assertEq($mRiver->invoke($riskEngine, 49.9), 'NORMAL', 'River 49.9%');
assertEq($mRiver->invoke($riskEngine, 50.0), 'OBSERVATION', 'River 50%');
assertEq($mRiver->invoke($riskEngine, 70.0), 'ATTENTION', 'River 70%');
assertEq($mRiver->invoke($riskEngine, 85.0), 'ALERT', 'River 85%');
assertEq($mRiver->invoke($riskEngine, 100.0), 'CRITICAL', 'River 100%');

$mSoil = $ref->getMethod('classifySoilVwc');
$mSoil->setAccessible(true);
assertEq($mSoil->invoke($riskEngine, 14.9), 'NORMAL', 'Soil <15%');
assertEq($mSoil->invoke($riskEngine, 15.0), 'OBSERVATION', 'Soil 15%');
assertEq($mSoil->invoke($riskEngine, 30.0), 'ATTENTION', 'Soil 30%');
assertEq($mSoil->invoke($riskEngine, 45.0), 'ALERT', 'Soil 45%');
assertEq($mSoil->invoke($riskEngine, 55.0), 'CRITICAL', 'Soil 55%');

$mSmoke = $ref->getMethod('classifySmoke');
$mSmoke->setAccessible(true);
assertEq($mSmoke->invoke($riskEngine, 0), 'NORMAL', 'Smoke 0');
assertEq($mSmoke->invoke($riskEngine, 1), 'NORMAL', 'Smoke 1');
assertEq($mSmoke->invoke($riskEngine, 2), 'OBSERVATION', 'Smoke 2');
assertEq($mSmoke->invoke($riskEngine, 3), 'ATTENTION', 'Smoke 3');
assertEq($mSmoke->invoke($riskEngine, 4), 'ALERT', 'Smoke 4');
assertEq($mSmoke->invoke($riskEngine, 5), 'CRITICAL', 'Smoke 5');

// ------------------------------------------------------------------
// 2. IQAr Interpolação & Limites
// ------------------------------------------------------------------
$iqar = new IQArService($pdo);
$iqRef = new ReflectionClass($iqar);
$mInterp = $iqRef->getMethod('interpolateIndex');
$mInterp->setAccessible(true);

$mState = $iqRef->getMethod('indexToState');
$mState->setAccessible(true);

$r1 = $mInterp->invoke($iqar, 'pm10', 45.0);
assertEq($r1['index'], 40, 'IQAr PM10=45 -> 40');
assertEq($mState->invoke($iqar, $r1['index']), 'NORMAL', 'IQAr PM10=45 -> NORMAL');

$r2 = $mInterp->invoke($iqar, 'co', 10.0);
assertEq($r2['index'], 61, 'IQAr CO=10.0 -> 61');
assertEq($mState->invoke($iqar, $r2['index']), 'OBSERVATION', 'IQAr CO=10.0 -> OBSERVATION');

$r3 = $mInterp->invoke($iqar, 'pm25', 350.0);
assertEq($r3['index'], 400, 'IQAr PM2.5>300 -> 400');
assertTrue($r3['above'], 'IQAr PM2.5>300 -> above=true');

// ------------------------------------------------------------------
// 3. TelemetryService v1.0 Envelope & Validação
// ------------------------------------------------------------------
$telemetry = new TelemetryService($pdo);
$nowIso = gmdate('Y-m-d\TH:i:s\Z');

// simulation=false -> 422
[$code, $resp] = $telemetry->ingest([
    'schema_version' => '1.0',
    'measurement_id' => '11111111-1111-4111-8111-111111111111',
    'station_id' => 'STATION-01',
    'sensor_id' => 'SENSOR-RAIN-01',
    'sensor_type' => 'rain',
    'measured_at' => $nowIso,
    'sequence' => 1,
    'simulation' => false,
    'measurements' => ['rain_rate_mm_h' => 10.0],
], 'test', 1);
assertEq($code, 422, 'Telemetry rejects simulation=false');

// Valid rain envelope -> 201
[$code, $resp] = $telemetry->ingest([
    'schema_version' => '1.0',
    'measurement_id' => '22222222-2222-4222-8222-222222222222',
    'station_id' => 'STATION-01',
    'sensor_id' => 'SENSOR-RAIN-01',
    'sensor_type' => 'rain',
    'measured_at' => $nowIso,
    'sequence' => 1,
    'simulation' => true,
    'measurements' => ['rain_rate_mm_h' => 25.0],
], 'test', 1);
assertEq($code, 201, 'Telemetry accepts valid v1.0 envelope (' . ($resp['message'] ?? '') . ')');
assertEq($resp['quality_state'], 'VALID', 'Telemetry quality_state VALID');

// Duplicate measurement_id -> 200 duplicate_ignored
[$codeDup, $respDup] = $telemetry->ingest([
    'schema_version' => '1.0',
    'measurement_id' => '22222222-2222-4222-8222-222222222222',
    'station_id' => 'STATION-01',
    'sensor_id' => 'SENSOR-RAIN-01',
    'sensor_type' => 'rain',
    'measured_at' => $nowIso,
    'sequence' => 2,
    'simulation' => true,
    'measurements' => ['rain_rate_mm_h' => 25.0],
], 'test', 1);
assertEq($codeDup, 200, 'Telemetry deduplicates measurement_id');
assertEq($respDup['status'], 'duplicate_ignored', 'Telemetry duplicate status');

// Sequence regression -> SUSPECT
[$codeSus, $respSus] = $telemetry->ingest([
    'schema_version' => '1.0',
    'measurement_id' => '33333333-3333-4333-8333-333333333333',
    'station_id' => 'STATION-01',
    'sensor_id' => 'SENSOR-RAIN-01',
    'sensor_type' => 'rain',
    'measured_at' => $nowIso,
    'sequence' => 0,
    'simulation' => true,
    'measurements' => ['rain_rate_mm_h' => 5.0],
], 'test', 1);
assertEq($codeSus, 201, 'Telemetry ingests suspect');
assertEq($respSus['quality_state'], 'SUSPECT', 'Telemetry sequence regression -> SUSPECT');

// Out-of-range -> INVALID
[$codeInv, $respInv] = $telemetry->ingest([
    'schema_version' => '1.0',
    'measurement_id' => '44444444-4444-4444-8444-444444444444',
    'station_id' => 'STATION-01',
    'sensor_id' => 'SENSOR-RAIN-01',
    'sensor_type' => 'rain',
    'measured_at' => $nowIso,
    'sequence' => 5,
    'simulation' => true,
    'measurements' => ['rain_rate_mm_h' => 999.0],
], 'test', 1);
assertEq($codeInv, 201, 'Telemetry ingests invalid');
assertEq($respInv['quality_state'], 'INVALID', 'Telemetry out-of-range -> INVALID');

// ------------------------------------------------------------------
// 4. BulletinService: Email verified, Accept/Decline + Physical Delete
// ------------------------------------------------------------------
$mockAi = new class implements AIProviderInterface {
    public function generateBulletin(array $assessment, array $ragChunks): array {
        return ['title' => 'Boletim Teste', 'content' => 'Conteúdo simulado', 'source' => 'mock'];
    }
};
$bulletinSvc = new BulletinService($pdo, $mockAi);

// Create an assessment owned by user 1
$pdo->exec("INSERT INTO risk_assessments (id, station_id, owner_id, score_final, risk_level, details_json)
    VALUES (100, 'STATION-01', 1, NULL, 'ALERT', '{\"overall_state\":\"ALERT\"}')");

// Unverified user 2 blocked -> 403
[$bCode, $bResp] = $bulletinSvc->generate(100, 2);
assertEq($bCode, 403, 'Bulletin blocks unverified email');

// Verified user 1 generates -> 201
[$bCode1, $bResp1] = $bulletinSvc->generate(100, 1);
assertEq($bCode1, 201, 'Bulletin generated for verified owner');
$bid = (int)$bResp1['bulletin']['id'];

// User 2 cannot decline user 1's bulletin -> 403
[$dCodeFail, $_] = $bulletinSvc->decline($bid, 2);
assertEq($dCodeFail, 403, 'Owner isolation on decline');

// User 1 declines -> physically deletes bulletin + assessment + telemetry
[$dCodeOk, $dRespOk] = $bulletinSvc->decline($bid, 1);
assertEq($dCodeOk, 200, 'Decline succeeds');
assertEq($dRespOk['status'], 'declined_and_deleted', 'Decline deletes physically');
assertEq((int)$pdo->query("SELECT COUNT(*) FROM bulletins WHERE id = {$bid}")->fetchColumn(), 0, 'Bulletin deleted');
assertEq((int)$pdo->query("SELECT COUNT(*) FROM risk_assessments WHERE id = 100")->fetchColumn(), 0, 'Assessment deleted');

echo "\nResultado: {$passed} asserções passaram, {$failed} falharam.\n";
exit($failed > 0 ? 1 : 0);
