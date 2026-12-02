<?php
declare(strict_types=1);

/**
 * Fase 8 — Fluxo do simulador: menu, REST sem MQTT, RAG → IA → revisão → aceite/recusa,
 * isolamento por usuário e expiração de 24h.
 *
 * Executa em banco ISOLADO (`*_test`) e servidor PHP embutido em porta exclusiva.
 * Nunca toca banco legado/produção.
 */

require_once __DIR__ . '/bootstrap.php';

$pdo = initIsolatedTestDb();

echo "====================================================\n";
echo "   TESTES - FLUXO DO SIMULADOR (FASE 8)\n";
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

function uuidv4(): string {
    $data = random_bytes(16);
    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

function buildSensorBatch(string $runId): array {
    $ts = gmdate('Y-m-d\TH:i:s\Z');
    $make = static function (string $sensorType, string $sensorId, array $measurements, int $seq) use ($runId, $ts): array {
        return [
            'schema_version' => '1.0',
            'run_id'         => $runId,
            'measurement_id' => uuidv4(),
            'station_id'     => 'STATION-01',
            'sensor_id'      => $sensorId,
            'sensor_type'    => $sensorType,
            'measured_at'    => $ts,
            'sequence'       => $seq,
            'simulation'     => true,
            'measurements'   => $measurements,
        ];
    };
    return [
        $make('rain',          'SENSOR-RAIN-01',          ['rain_rate_mm_h' => 2.0], 1),
        $make('temp_humidity', 'SENSOR-TEMP_HUMIDITY-01', ['temperature_c' => 24.0, 'relative_humidity_pct' => 70.0], 2),
        $make('air_quality',   'SENSOR-AIR_QUALITY-01',   ['pm10_ug_m3' => 40.0, 'pm25_ug_m3' => 20.0, 'o3_ug_m3' => 60.0, 'co_ppm' => 3.0, 'no2_ug_m3' => 60.0, 'so2_ug_m3' => 15.0], 3),
        $make('smoke',         'SENSOR-SMOKE-01',         ['ringelmann_grade' => 1], 4),
        $make('river_level',   'SENSOR-RIVER_LEVEL-01',   ['level_cm' => 120.0], 5),
        $make('soil_moisture', 'SENSOR-SOIL_MOISTURE-01', ['vwc_pct' => 25.0], 6),
        $make('wind',          'SENSOR-WIND-01',          ['wind_speed_m_s' => 4.0, 'wind_direction_deg' => 120.0, 'wind_gust_m_s' => 8.0], 7),
    ];
}

$ownerId = (int)$pdo->query("SELECT id FROM users WHERE email = 'viewer@test.local'")->fetchColumn();
$otherId = (int)$pdo->query("SELECT id FROM users WHERE email = 'responsible@test.local'")->fetchColumn();

$testPort = 18081;
$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
// SIMULATOR_ENABLED=false propositalmente: a funcionalidade não deve depender do flag.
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
            'method'          => $method,
            'header'          => implode("\r\n", $hdrs),
            'content'         => $body !== null ? json_encode($body) : null,
            'ignore_errors'   => true,
            'follow_location' => 0,
        ]
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    $status = 0;
    $rawHeaders = $http_response_header ?? [];
    foreach ($rawHeaders as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) {
            $status = (int)$m[1];
        }
        if (preg_match('#^Set-Cookie:\s*([^;\r\n]+)#i', $h, $m)) {
            $cookieHeader = $m[1];
        }
    }
    $decoded = json_decode((string)$raw, true);
    return [$status, is_array($decoded) ? $decoded : ['raw' => (string)$raw]];
}

function login(string $email, string $password): array {
    $cookie = null;
    [, $csrfResp] = httpReq('GET', '/api/v1/auth/csrf', null, [], $cookie);
    $csrf = $csrfResp['csrf_token'] ?? '';
    [$status, $resp] = httpReq('POST', '/api/v1/auth/login', [
        'email'      => $email,
        'password'   => $password,
        'csrf_token' => $csrf,
    ], ['X-CSRF-Token: ' . $csrf], $cookie);
    return [$cookie, $resp['csrf_token'] ?? $csrf, $status];
}

try {
    // ---------------------------------------------------------------------
    // Critério 2/3: rota protegida por autenticação; página servida sem depender do flag.
    // ---------------------------------------------------------------------
    $anonCookie = null;
    [$sSimAnon] = httpReq('GET', '/simulator/index.html', null, [], $anonCookie);
    assertTest('2a. /simulator/index.html redireciona visitante anônimo (302)', $sSimAnon === 302, 'status=' . $sSimAnon);

    [$sSendAnon] = httpReq('POST', '/api/v1/simulator/send', ['station_id' => 'STATION-01'], [], $anonCookie);
    assertTest('2b. POST /api/v1/simulator/send exige autenticação (401)', $sSendAnon === 401, 'status=' . $sSendAnon);

    // Login de um usuário NÃO administrativo (role=viewer) para provar ausência de gate por papel.
    [$ownerCookie, $ownerCsrf, $sLoginOwner] = login('viewer@test.local', 'TestPass#2026!');
    assertTest('2c. Login como viewer (não-admin) bem-sucedido', $sLoginOwner === 200, 'status=' . $sLoginOwner);

    [$sSimPage, $simPage] = httpReq('GET', '/simulator/index.html', null, [], $ownerCookie);
    $simHtml = (string)($simPage['raw'] ?? '');
    assertTest('3a. Página do simulador abre com viewer mesmo com MQTT desligado (200)', $sSimPage === 200, 'status=' . $sSimPage);
    assertTest('11. Existe aviso inicial único (modal-notice) e NÃO há banner fixo "DEMO"', str_contains($simHtml, 'modal-notice') && !str_contains($simHtml, 'DADOS FICTÍCIOS'));

    // Critério 1/12: menu principal com Simulador visível em /index.html
    [, $dashPage] = httpReq('GET', '/index.html', null, [], $ownerCookie);
    $dashHtml = (string)($dashPage['raw'] ?? '');
    assertTest('1a. /index.html contém o item de menu Simulador visível', str_contains($dashHtml, 'id="link-simulator"') && str_contains($dashHtml, '>Simulador</a>'));
    assertTest('12. Menu principal inclui Painel, Simulador, Boletins e Alertas', str_contains($dashHtml, '>Painel<') && str_contains($dashHtml, '>Simulador<') && str_contains($dashHtml, '>Boletins<') && str_contains($dashHtml, '>Alertas<'));

    [, $meResp] = httpReq('GET', '/api/v1/auth/me', null, [], $ownerCookie);
    assertTest('2d. /auth/me não expõe simulator_enabled', !array_key_exists('simulator_enabled', $meResp['user'] ?? []));

    // ---------------------------------------------------------------------
    // Critério 4: envio REST dos 7 tipos de sensores.
    // ---------------------------------------------------------------------
    $runId = 'run-' . bin2hex(random_bytes(8));
    [$sSend, $sendResp] = httpReq('POST', '/api/v1/simulator/send', [
        'run_id'    => $runId,
        'envelopes' => buildSensorBatch($runId),
    ], ['X-CSRF-Token: ' . $ownerCsrf], $ownerCookie);
    $assessmentId = (int)($sendResp['assessment']['id'] ?? 0);
    assertTest('4a. Envio REST de 7 sensores aceito (201)', $sSend === 201, 'status=' . $sSend . ' err=' . ($sendResp['error'] ?? '-'));
    assertTest('4b. Envelope gerou avaliação de risco com id', $assessmentId > 0, 'assessment_id=' . $assessmentId);
    assertTest('4c. run_id retornado corresponde ao enviado', ($sendResp['run_id'] ?? '') === $runId);

    // Critério 6: dados pertencem ao mesmo usuário/execução.
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM telemetry WHERE run_id = :r AND owner_id = :u");
    $stmt->execute([':r' => $runId, ':u' => $ownerId]);
    $rowsOwned = (int)$stmt->fetchColumn();
    $stmt2 = $pdo->prepare("SELECT COUNT(*) FROM telemetry WHERE run_id = :r AND owner_id <> :u");
    $stmt2->execute([':r' => $runId, ':u' => $ownerId]);
    $rowsForeign = (int)$stmt2->fetchColumn();
    assertTest('6. Telemetria da execução pertence ao mesmo usuário', $rowsOwned > 0 && $rowsForeign === 0, "own={$rowsOwned} foreign={$rowsForeign}");

    // ---------------------------------------------------------------------
    // Critério 5/8: geração usa RAG antes da IA; sem corpus aprovado não inventa fontes.
    // ---------------------------------------------------------------------
    [$sGen, $genResp] = httpReq('POST', '/api/v1/bulletins/generate', ['assessment_id' => $assessmentId], ['X-CSRF-Token: ' . $ownerCsrf], $ownerCookie);
    $bulletin   = $genResp['bulletin'] ?? [];
    $bulletinId = (int)($bulletin['id'] ?? 0);
    assertTest('5a. Geração de rascunho bem-sucedida (201)', $sGen === 201 && $bulletinId > 0, 'status=' . $sGen);
    assertTest('5b. Rascunho expõe lista de citações (RAG executado)', is_array($bulletin['citations'] ?? null));
    assertTest('5c. Rascunho vinculado à mesma avaliação', (int)($bulletin['assessment_id'] ?? 0) === $assessmentId);
    assertTest('8a. Sem corpus aprovado, citações vazias (não inventa fontes)', ($bulletin['citations'] ?? []) === []);
    assertTest('8b. Texto sem suporte documental é identificado como tal', str_contains(mb_strtolower((string)($bulletin['content'] ?? ''), 'UTF-8'), 'sem suporte documental'));

    // Critério 7: outro usuário não pode aceitar/recusar/gerar sobre dados alheios.
    [$otherCookie, $otherCsrf] = login('responsible@test.local', 'TestPass#2026!');
    [$sOtherGen] = httpReq('POST', '/api/v1/bulletins/generate', ['assessment_id' => $assessmentId], ['X-CSRF-Token: ' . $otherCsrf], $otherCookie);
    assertTest('7a. Outro usuário não gera rascunho sobre avaliação alheia (403)', $sOtherGen === 403, 'status=' . $sOtherGen);

    [$sOtherAccept] = httpReq('POST', '/api/v1/bulletins/accept', ['bulletin_id' => $bulletinId, 'expected_version' => 1], ['X-CSRF-Token: ' . $otherCsrf], $otherCookie);
    assertTest('7b. Outro usuário não aceita boletim alheio (403)', $sOtherAccept === 403, 'status=' . $sOtherAccept);

    [$sOtherDecline] = httpReq('POST', '/api/v1/bulletins/decline', ['bulletin_id' => $bulletinId], ['X-CSRF-Token: ' . $otherCsrf], $otherCookie);
    assertTest('7c. Outro usuário não recusa boletim alheio (403)', $sOtherDecline === 403, 'status=' . $sOtherDecline);

    // ---------------------------------------------------------------------
    // Critério 9/10: aceite cria alerta visível só ao criador, com expiração ~24h.
    // ---------------------------------------------------------------------
    [$sAccept, $acceptResp] = httpReq('POST', '/api/v1/bulletins/accept', ['bulletin_id' => $bulletinId, 'expected_version' => 1], ['X-CSRF-Token: ' . $ownerCsrf], $ownerCookie);
    assertTest('9a. Aceite do rascunho pelo criador (200)', $sAccept === 200, 'status=' . $sAccept);

    $expiresAt = $acceptResp['bulletin']['expires_at'] ?? '';
    $expiresTs = $expiresAt ? strtotime((string)$expiresAt) : 0;
    $hoursAhead = $expiresTs ? ($expiresTs - time()) / 3600 : 0;
    assertTest('10a. Alerta aceito possui expires_at ~24h', $expiresTs > 0 && $hoursAhead > 23.0 && $hoursAhead <= 24.5, 'expires=' . $expiresAt);

    [, $ownerAlerts] = httpReq('GET', '/api/v1/alerts', null, [], $ownerCookie);
    $ownerHas = is_array($ownerAlerts) && count(array_filter($ownerAlerts, fn($a) => (int)($a['id'] ?? 0) === $bulletinId)) === 1;
    assertTest('10b. Criador vê o próprio alerta aceito', $ownerHas);

    [, $otherAlerts] = httpReq('GET', '/api/v1/alerts', null, [], $otherCookie);
    $otherMatching = is_array($otherAlerts)
        ? count(array_filter($otherAlerts, fn($a) => (int)($a['id'] ?? 0) === $bulletinId))
        : -1;
    assertTest('10c. Outro usuário NÃO vê o alerta do criador', $otherMatching === 0, 'matching=' . $otherMatching);

    // ---------------------------------------------------------------------
    // Critério 9 (recusa): apaga boletim + avaliação + telemetria da execução pelo run_id.
    // ---------------------------------------------------------------------
    $runId2 = 'run-' . bin2hex(random_bytes(8));
    [$sSend2, $sendResp2] = httpReq('POST', '/api/v1/simulator/send', [
        'run_id'    => $runId2,
        'envelopes' => buildSensorBatch($runId2),
    ], ['X-CSRF-Token: ' . $ownerCsrf], $ownerCookie);
    $assessmentId2 = (int)($sendResp2['assessment']['id'] ?? 0);
    assertTest('9b. Segunda execução enviada (201)', $sSend2 === 201 && $assessmentId2 > 0, 'status=' . $sSend2 . ' err=' . ($sendResp2['error'] ?? '-'));
    // §1.7: execuções distintas não podem colidir nem reaproveitar a avaliação anterior.
    assertTest('9b2. Execuções distintas geram avaliações distintas', $assessmentId2 > 0 && $assessmentId2 !== $assessmentId, "id1={$assessmentId} id2={$assessmentId2}");
    $stmtRun2 = $pdo->prepare("SELECT COUNT(*) FROM telemetry WHERE run_id = :r AND owner_id = :u");
    $stmtRun2->execute([':r' => $runId2, ':u' => $ownerId]);
    assertTest('9b3. Telemetria da segunda execução foi persistida sem colisão', (int)$stmtRun2->fetchColumn() > 0);

    [$sGen2, $genResp2] = httpReq('POST', '/api/v1/bulletins/generate', ['assessment_id' => $assessmentId2], ['X-CSRF-Token: ' . $ownerCsrf], $ownerCookie);
    $bulletinId2 = (int)($genResp2['bulletin']['id'] ?? 0);
    assertTest('9c. Segundo rascunho gerado (201)', $sGen2 === 201 && $bulletinId2 > 0, 'status=' . $sGen2);

    [$sDecline, $declineResp] = httpReq('POST', '/api/v1/bulletins/decline', ['bulletin_id' => $bulletinId2], ['X-CSRF-Token: ' . $ownerCsrf], $ownerCookie);
    assertTest('9d. Recusa do rascunho pelo criador (200)', $sDecline === 200, 'status=' . $sDecline);

    $chk = $pdo->prepare("SELECT COUNT(*) FROM telemetry WHERE run_id = :r AND owner_id = :u");
    $chk->execute([':r' => $runId2, ':u' => $ownerId]);
    $telemetryLeft = (int)$chk->fetchColumn();

    $chkA = $pdo->prepare("SELECT COUNT(*) FROM risk_assessments WHERE id = :id");
    $chkA->execute([':id' => $assessmentId2]);
    $assessmentLeft = (int)$chkA->fetchColumn();

    $chkB = $pdo->prepare("SELECT COUNT(*) FROM bulletins WHERE id = :id");
    $chkB->execute([':id' => $bulletinId2]);
    $bulletinLeft = (int)$chkB->fetchColumn();

    assertTest('9e. Recusa apaga a telemetria SOMENTE da execução recusada (run_id)', $telemetryLeft === 0, 'left=' . $telemetryLeft);
    assertTest('9f. Recusa apaga a avaliação da execução', $assessmentLeft === 0, 'left=' . $assessmentLeft);
    assertTest('9g. Recusa apaga o boletim', $bulletinLeft === 0, 'left=' . $bulletinLeft);

    // A primeira execução (aceita) permanece intacta.
    $chkOk = $pdo->prepare("SELECT COUNT(*) FROM telemetry WHERE run_id = :r AND owner_id = :u");
    $chkOk->execute([':r' => $runId, ':u' => $ownerId]);
    assertTest('9h. Execução aceita anterior permanece intacta', (int)$chkOk->fetchColumn() > 0);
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
