<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../src/Services/AuditService.php';
require_once __DIR__ . '/../src/Services/RiskEngine.php';

$pdo = initIsolatedTestDb();

echo "====================================================\n";
echo "   EXECUÇÃO DE TESTES - DASHBOARD & SEGURANÇA HTTP (FASE 6)\n";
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

$now = new DateTimeImmutable();

// STATION-RIVER-01: leitura recente há 2 minutos (online <= 5m) do proprietário autenticado
$ownerId  = (int)$pdo->query("SELECT id FROM users WHERE email = 'responsible@test.local'")->fetchColumn();
$tsRecent = $now->modify('-2 minutes')->format('Y-m-d H:i:s.v');
$pdo->prepare("
    INSERT INTO telemetry (station_id, sensor_id, measurement, value, unit, quality_effective, is_late, owner_id, timestamp)
    VALUES ('STATION-RIVER-01', 'RAIN-01', 'rain_rate_mm_h', 5.0, 'mm/h', 1.0, 0, :uid, :ts)
")->execute([':uid' => $ownerId, ':ts' => $tsRecent]);

// STATION-HILL-01: leitura antiga há 10 minutos (offline > 5m)
$tsOld = $now->modify('-10 minutes')->format('Y-m-d H:i:s.v');
$pdo->prepare("
    INSERT INTO telemetry (station_id, sensor_id, measurement, value, unit, quality_effective, is_late, timestamp)
    VALUES ('STATION-HILL-01', 'SOIL-01', 'soil_moisture_pct', 45.0, '%', 1.0, 0, :ts)
")->execute([':ts' => $tsOld]);

// Inicia servidor PHP embutido temporário em porta exclusiva de teste com banco isolado
$testPort = 18080;
$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$env = getTestEnv(['SIMULATOR_ENABLED' => 'false']);
$cmd = "\"" . PHP_BINARY . "\" -S 127.0.0.1:{$testPort} -t public public/index.php";
$serverProc = proc_open($cmd, $descriptors, $pipes, __DIR__ . '/..', $env);
usleep(700000);

function httpReq(string $method, string $path, ?array $body = null, array $headers = [], ?string &$cookieHeader = null): array {
    global $testPort;
    $url = "http://127.0.0.1:{$testPort}{$path}";
    $hdrs = $headers;
    if ($body !== null) {
        $hdrs[] = 'Content-Type: application/json';
    }
    if ($cookieHeader) {
        $hdrs[] = 'Cookie: ' . $cookieHeader;
    }

    $ctx = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $hdrs),
            'content' => $body !== null ? json_encode($body) : null,
            'ignore_errors' => true,
            'follow_location' => 0,
        ]
    ]);

    $raw = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) {
            $status = (int)$m[1];
        }
        if (preg_match('#^Set-Cookie:\s*([^;\r\n]+)#i', $h, $m)) {
            $cookieHeader = $m[1];
        }
    }
    return [$status, json_decode((string)$raw, true) ?: ['raw' => $raw]];
}

try {
    // 1. Rotas protegidas sem login devem retornar 401/302
    $cookie = null;
    [$sOverviewAnon] = httpReq('GET', '/api/v1/dashboard/overview', null, [], $cookie);
    assertTest('1a. GET /api/v1/dashboard/overview bloqueado sem login (401)', $sOverviewAnon === 401);

    [$sBulletinsAnon] = httpReq('GET', '/api/v1/bulletins', null, [], $cookie);
    assertTest('1b. GET /api/v1/bulletins bloqueado sem login (401)', $sBulletinsAnon === 401);

    [$sAuditAnon] = httpReq('GET', '/api/v1/audit/latest', null, [], $cookie);
    assertTest('1c. GET /api/v1/audit/latest bloqueado sem login (401)', $sAuditAnon === 401);

    [$sOccAnon] = httpReq('GET', '/api/v1/occurrences', null, [], $cookie);
    assertTest('1d. GET /api/v1/occurrences bloqueado sem login (401)', $sOccAnon === 401);

    [$sIndexAnon] = httpReq('GET', '/index.html', null, [], $cookie);
    assertTest('1e. GET /index.html redireciona sem sessão (302)', $sIndexAnon === 302);

    // 2. Autenticação com CSRF obrigatório
    [, $csrfResp] = httpReq('GET', '/api/v1/auth/csrf', null, [], $cookie);
    $csrf = $csrfResp['csrf_token'] ?? '';
    assertTest('2a. Obtém CSRF token', strlen($csrf) === 64);

    // Login é feito por e-mail; o `username` interno nunca é aceito como credencial.
    [$sLogin, $loginResp] = httpReq('POST', '/api/v1/auth/login', [
        'email' => 'responsible@test.local',
        'password' => 'TestPass#2026!',
        'csrf_token' => $csrf
    ], ['X-CSRF-Token: ' . $csrf], $cookie);
    assertTest('2b. Login HTTP bem-sucedido (200)', $sLogin === 200 && ($loginResp['status'] ?? '') === 'authenticated');
    $authCsrf = $loginResp['csrf_token'] ?? '';

    // 3. Simulador não depende mais de SIMULATOR_ENABLED para liberar a rota de usuário.
    //    Antes retornava 403 (simulator_disabled); agora a rota processa a requisição
    //    autenticada (responde com erro de validação, nunca com bloqueio por flag).
    [$sSimOff, $simOffResp] = httpReq('POST', '/api/v1/simulator/send', ['station_id' => 'STATION-RIVER-01'], ['X-CSRF-Token: ' . $authCsrf], $cookie);
    assertTest(
        '3. Simulador não é bloqueado por SIMULATOR_ENABLED (sem erro simulator_disabled)',
        ($simOffResp['error'] ?? '') !== 'simulator_disabled',
        'status=' . $sSimOff . ' error=' . ($simOffResp['error'] ?? '-')
    );

    // 3b. GET /api/v1/auth/me não expõe mais o flag interno simulator_enabled
    [, $meResp] = httpReq('GET', '/api/v1/auth/me', null, [], $cookie);
    assertTest('3b. /auth/me não expõe simulator_enabled', !array_key_exists('simulator_enabled', $meResp['user'] ?? []));

    // 4. Overview autenticado
    [$sOv, $overview] = httpReq('GET', '/api/v1/dashboard/overview', null, [], $cookie);
    assertTest('4a. Overview autenticado retorna 200 e cidade', $sOv === 200 && ($overview['city']['id'] ?? '') === 'MATAO-SP');

    $riverStation = null;
    $hillStation = null;
    foreach ($overview['stations'] ?? [] as $st) {
        if ($st['id'] === 'STATION-RIVER-01') $riverStation = $st;
        if ($st['id'] === 'STATION-HILL-01') $hillStation = $st;
    }
    assertTest('4b. STATION-RIVER-01 está ONLINE por recência <= 5m', ($riverStation['physical_status'] ?? '') === 'online');
    assertTest('4c. STATION-HILL-01 está OFFLINE por telemetria > 5m', ($hillStation['physical_status'] ?? '') === 'offline');

    // 5. Ocorrência sem CSRF deve falhar com 403; com CSRF deve criar com 201
    [$sOccNoCsrf] = httpReq('POST', '/api/v1/occurrences', [
        'title' => 'Sem CSRF',
        'description' => 'Teste',
        'station_id' => 'STATION-RIVER-01'
    ], [], $cookie);
    assertTest('5a. POST /api/v1/occurrences sem CSRF bloqueado com 403', $sOccNoCsrf === 403);

    [$sOccOk, $occResp] = httpReq('POST', '/api/v1/occurrences', [
        'title' => 'Alagamento preventivo',
        'description' => 'Monitoramento presencial na ponte',
        'station_id' => 'STATION-RIVER-01'
    ], ['X-CSRF-Token: ' . $authCsrf], $cookie);
    assertTest('5b. POST /api/v1/occurrences com CSRF cria ocorrência (201)', $sOccOk === 201 && !empty($occResp['occurrence_id']));

    // 6. Trilha de Auditoria autenticada
    [$sAudit, $audits] = httpReq('GET', '/api/v1/audit/latest', null, [], $cookie);
    assertTest('6. Trilha de auditoria autenticada retorna registros', $sAudit === 200 && is_array($audits) && count($audits) > 0);
} finally {
    if (is_resource($serverProc)) {
        proc_terminate($serverProc);
        proc_close($serverProc);
    }
}

echo "\n----------------------------------------------------\n";
echo "RESULTADO: {$passCount} passaram, {$failCount} falharam.\n";
echo "----------------------------------------------------\n";

if ($failCount > 0) {
    exit(1);
}
