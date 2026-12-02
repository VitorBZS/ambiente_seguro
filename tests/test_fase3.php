<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../src/Services/AuditService.php';
require_once __DIR__ . '/../src/Services/RiskEngine.php';
require_once __DIR__ . '/../src/Services/TelemetryService.php';
require_once __DIR__ . '/../src/Auth/AuthService.php';

use AmbienteSeguro\Services\TelemetryService;
use AmbienteSeguro\Auth\AuthService;

$pdo = initIsolatedTestDb();

echo "====================================================\n";
echo "   EXECUÇÃO DE TESTES UNITÁRIOS E DE FRONTEIRA (FASE 3)\n";
echo "   Banco Isolado: " . getenv('DB_NAME') . "\n";
echo "====================================================\n\n";

$passCount = 0;
$failCount = 0;

function assertTest(string $desc, bool $condition, string $detail = ''): void {
    global $passCount, $failCount;
    if ($condition) {
        echo " [PASS] {$desc}\n";
        $passCount++;
    } else {
        echo " [FAIL] {$desc} " . ($detail ? "({$detail})" : "") . "\n";
        $failCount++;
    }
}

$telemetryService = new TelemetryService($pdo);
$now = new DateTimeImmutable();

// TESTE 1: Timestamp no Futuro (+ 2 horas) -> deve rejeitar com 422
$futureTime = $now->modify('+2 hours')->format(DateTimeInterface::ATOM);
[$status1, $resp1] = $telemetryService->ingest([
    'station_id' => 'STATION-RIVER-01',
    'sensor_id' => 'RAIN-01',
    'measurement' => 'rain_mm',
    'value' => 10.0,
    'unit' => 'mm',
    'quality' => 1.0,
    'timestamp' => $futureTime,
]);
assertTest('1. Rejeita timestamp futuro com 422', $status1 === 422 && ($resp1['error'] ?? '') === 'future_timestamp_rejected');

// TESTE 2: Timestamp com atraso > 24h -> aceita com 201 e is_late = true
$lateTime = $now->modify('-25 hours')->format(DateTimeInterface::ATOM);
[$status2, $resp2] = $telemetryService->ingest([
    'station_id' => 'STATION-RIVER-01',
    'sensor_id' => 'RAIN-01',
    'measurement' => 'rain_mm',
    'value' => 5.0,
    'unit' => 'mm',
    'quality' => 1.0,
    'timestamp' => $lateTime,
]);
assertTest('2. Aceita leitura com atraso > 24h marcando is_late=true', $status2 === 201 && $resp2['is_late'] === true);

// TESTE 2b: Validações de sensor -> estação, medição, unidade e qualidade
[$sMismatchSt, $rMismatchSt] = $telemetryService->ingest([
    'station_id' => 'STATION-HILL-01',
    'sensor_id' => 'RAIN-01',
    'measurement' => 'rain_mm',
    'value' => 5.0,
    'unit' => 'mm',
    'quality' => 1.0,
    'timestamp' => $now->modify('-6 minutes')->format(DateTimeInterface::ATOM),
]);
assertTest('2b. Rejeita sensor que não pertence à estação informada com 422', $sMismatchSt === 422 && ($rMismatchSt['error'] ?? '') === 'sensor_station_mismatch');

[$sMismatchUnit, $rMismatchUnit] = $telemetryService->ingest([
    'station_id' => 'STATION-RIVER-01',
    'sensor_id' => 'RAIN-01',
    'measurement' => 'rain_mm',
    'value' => 5.0,
    'unit' => 'cm',
    'quality' => 1.0,
    'timestamp' => $now->modify('-6 minutes')->format(DateTimeInterface::ATOM),
]);
assertTest('2c. Rejeita unidade incompatível com o sensor com 422', $sMismatchUnit === 422 && ($rMismatchUnit['error'] ?? '') === 'sensor_unit_mismatch');

[$sEmptyUnit, $rEmptyUnit] = $telemetryService->ingest([
    'station_id' => 'STATION-RIVER-01',
    'sensor_id' => 'RAIN-01',
    'measurement' => 'rain_mm',
    'value' => 5.0,
    'unit' => '',
    'quality' => 1.0,
    'timestamp' => $now->modify('-6 minutes')->format(DateTimeInterface::ATOM),
]);
assertTest('2d. Rejeita unit vazio com 400', $sEmptyUnit === 400 && ($rEmptyUnit['error'] ?? '') === 'invalid_structure');

[$sBadQuality, $rBadQuality] = $telemetryService->ingest([
    'station_id' => 'STATION-RIVER-01',
    'sensor_id' => 'RAIN-01',
    'measurement' => 'rain_mm',
    'value' => 5.0,
    'unit' => 'mm',
    'quality' => 1.5,
    'timestamp' => $now->modify('-6 minutes')->format(DateTimeInterface::ATOM),
]);
assertTest('2e. Rejeita quality fora de [0, 1] com 422', $sBadQuality === 422 && ($rBadQuality['error'] ?? '') === 'quality_out_of_range');

// TESTE 3: Idempotência exata: primeiro 201, segundo 200 duplicate_ignored
$uniqueTs = $now->modify('-5 minutes')->format(DateTimeInterface::ATOM);
$payloadNormalRain = [
    'station_id' => 'STATION-RIVER-01',
    'sensor_id' => 'RAIN-01',
    'measurement' => 'rain_mm',
    'value' => 2.0,
    'unit' => 'mm',
    'quality' => 1.0,
    'timestamp' => $uniqueTs,
];
[$status3a, $resp3a] = $telemetryService->ingest($payloadNormalRain);
[$status3b, $resp3b] = $telemetryService->ingest($payloadNormalRain);

assertTest('3a. Primeira leitura persistida com 201', $status3a === 201, "status={$status3a} " . json_encode($resp3a));
assertTest('3b. Duplicata exata ignorada com 200 duplicate_ignored', $status3b === 200 && ($resp3b['status'] ?? '') === 'duplicate_ignored');

// TESTE 4: Dimensão ausente
$assessment = $resp3a['assessment'] ?? [];
assertTest('4. Dimensões essenciais ausentes resultam em risk_level=unknown e score_final=null',
    ($assessment['risk_level'] ?? '') === 'unknown' && is_null($assessment['score_final']));

// TESTE 5: Sensor com quality_effective < 0.5
$badQualityTs = $now->modify('-4 minutes')->format(DateTimeInterface::ATOM);
[$status5, $resp5] = $telemetryService->ingest([
    'station_id' => 'STATION-RIVER-01',
    'sensor_id' => 'WATER-LEVEL-01',
    'measurement' => 'water_level_pct',
    'value' => 50.0,
    'unit' => '%',
    'quality' => 0.4,
    'timestamp' => $badQualityTs,
]);
assertTest('5. Leitura com quality < 0.5 é persistida mas classificada em missing_or_unreliable e mantém unknown',
    $status5 === 201 && ($resp5['assessment']['risk_level'] ?? '') === 'unknown' && in_array('water_level', $resp5['assessment']['missing_or_unreliable'] ?? []));

// TESTE 6: Cenário A - Normal
$telemetryService->ingest([
    'station_id' => 'STATION-RIVER-01',
    'sensor_id' => 'WATER-LEVEL-01',
    'measurement' => 'water_level_pct',
    'value' => 20.0,
    'unit' => '%',
    'quality' => 1.0,
    'timestamp' => $now->modify('-3 minutes')->format(DateTimeInterface::ATOM),
]);
[$status6, $resp6] = $telemetryService->ingest([
    'station_id' => 'STATION-HILL-01',
    'sensor_id' => 'SOIL-01',
    'measurement' => 'soil_moisture_pct',
    'value' => 30.0,
    'unit' => '%',
    'quality' => 1.0,
    'timestamp' => $now->modify('-2 minutes')->format(DateTimeInterface::ATOM),
]);
assertTest('6. Cenário A (Normal): score_final = 0 e risk_level = normal',
    ($resp6['assessment']['risk_level'] ?? '') === 'normal' && ($resp6['assessment']['score_final'] ?? -1) === 0);

// TESTE 7: Cenário B - Atenção
$telemetryService->ingest([
    'station_id' => 'STATION-RIVER-01',
    'sensor_id' => 'RAIN-01',
    'measurement' => 'rain_mm',
    'value' => 16.0,
    'unit' => 'mm',
    'quality' => 1.0,
    'timestamp' => $now->modify('-1 minute')->format(DateTimeInterface::ATOM),
]);
[$status7, $resp7] = $telemetryService->ingest([
    'station_id' => 'STATION-RIVER-01',
    'sensor_id' => 'WATER-LEVEL-01',
    'measurement' => 'water_level_pct',
    'value' => 65.0,
    'unit' => '%',
    'quality' => 1.0,
    'timestamp' => $now->modify('-40 seconds')->format(DateTimeInterface::ATOM),
]);
assertTest('7. Cenário B (Atenção): score_final = 30 e risk_level = attention',
    ($resp7['assessment']['risk_level'] ?? '') === 'attention' && ($resp7['assessment']['score_final'] ?? -1) === 30,
    json_encode($resp7['assessment'] ?? []));

// TESTE 8: Cenário C - Crítico + Agravante
$tsCrit = $now->modify('-10 seconds')->format(DateTimeInterface::ATOM);
$telemetryService->ingest([
    'station_id' => 'STATION-RIVER-01',
    'sensor_id' => 'RAIN-01',
    'measurement' => 'rain_mm',
    'value' => 35.0,
    'unit' => 'mm',
    'quality' => 1.0,
    'timestamp' => $tsCrit,
]);
$telemetryService->ingest([
    'station_id' => 'STATION-RIVER-01',
    'sensor_id' => 'WATER-LEVEL-01',
    'measurement' => 'water_level_pct',
    'value' => 85.0,
    'unit' => '%',
    'quality' => 1.0,
    'timestamp' => $tsCrit,
]);
[$status8, $resp8] = $telemetryService->ingest([
    'station_id' => 'STATION-HILL-01',
    'sensor_id' => 'SOIL-01',
    'measurement' => 'soil_moisture_pct',
    'value' => 90.0,
    'unit' => '%',
    'quality' => 1.0,
    'timestamp' => $tsCrit,
]);
assertTest('8. Cenário C (Crítico + Agravante): score_final = 100 e risk_level = critical',
    ($resp8['assessment']['risk_level'] ?? '') === 'critical' && ($resp8['assessment']['score_final'] ?? -1) === 100,
    json_encode($resp8['assessment'] ?? []));

// TESTE 9: Auth & RBAC (viewer + responsible)
$auth = new AuthService($pdo);
$csrf = $auth->getOrCreateCsrfToken();

[$sLoginNoCsrf] = $auth->login('responsible@test.local', 'TestPass#2026!', null);
assertTest('9a. Login sem token CSRF rejeitado com 403', $sLoginNoCsrf === 403);

[$sLoginErr] = $auth->login('responsible@test.local', 'senha_errada', $csrf);
assertTest('9b. Login rejeita senha inválida com 401', $sLoginErr === 401);

[$sLoginOk, $rLoginOk] = $auth->login('responsible@test.local', 'TestPass#2026!', $csrf);
assertTest('9c. Login por e-mail bem-sucedido retorna 200 e papel responsible', $sLoginOk === 200 && $rLoginOk['user']['role'] === 'responsible');

assertTest('9d. RBAC permite responsible em rota de escrita', $auth->requireRole('responsible') === null);
assertTest('9e. RBAC permite responsible em rota de leitura', $auth->requireRole(['viewer', 'responsible']) === null);

[$sLogout] = $auth->logout();
assertTest('9f. Logout encerra sessão com 200', $sLogout === 200 && $auth->getCurrentUser() === null);

// TESTE 10: Validação de X-Internal-Secret via CLI Simulation (em ambiente_seguro_test)
function simulateRequest(string $method, string $uri, ?string $secretHeader, array $body): array {
    $script = __DIR__ . '/../public/index.php';
    $overrides = [
        'REQUEST_METHOD' => $method,
        'REQUEST_URI' => $uri,
        'REMOTE_ADDR' => '127.0.0.1',
    ];
    if ($secretHeader !== null) {
        $overrides['HTTP_X_INTERNAL_SECRET'] = $secretHeader;
    }
    $env = getTestEnv($overrides);
    $descriptors = [0 => ["pipe", "r"], 1 => ["pipe", "w"], 2 => ["pipe", "w"]];
    $proc = proc_open("\"" . PHP_BINARY . "\" \"{$script}\"", $descriptors, $pipes, __DIR__ . '/..', $env);
    fwrite($pipes[0], json_encode($body));
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);

    return json_decode($output, true) ?: ['raw' => $output];
}

$secWrong = simulateRequest('POST', '/api/v1/telemetry', 'segredo_invalido', ['station_id' => 'STATION-RIVER-01']);
assertTest('10a. Endpoint HTTP rejeita X-Internal-Secret incorreto', ($secWrong['error'] ?? '') === 'unauthorized');

$secNone = simulateRequest('POST', '/api/v1/telemetry', null, ['station_id' => 'STATION-RIVER-01']);
assertTest('10b. Endpoint HTTP rejeita requisição sem X-Internal-Secret', ($secNone['error'] ?? '') === 'unauthorized');

$internalSecret = getenv('INTERNAL_API_SECRET') ?: 'sec_demo_matao_2026_ambienteseguro_key';
$secValid = simulateRequest('POST', '/api/v1/telemetry', $internalSecret, [
    'station_id' => 'STATION-RIVER-01',
    'sensor_id' => 'RAIN-01',
    'measurement' => 'rain_mm',
    'value' => 1.5,
    'unit' => 'mm',
    'quality' => 1.0,
    'timestamp' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM)
]);
assertTest('10c. Endpoint HTTP aceita requisição com X-Internal-Secret válido', ($secValid['status'] ?? '') === 'created', json_encode($secValid));

echo "\n----------------------------------------------------\n";
echo "RESULTADO: {$passCount} passaram, {$failCount} falharam.\n";
echo "----------------------------------------------------\n";

if ($failCount > 0) {
    exit(1);
}
