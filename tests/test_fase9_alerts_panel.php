<?php
declare(strict_types=1);

/**
 * Fase 9 — Painel e Alertas.
 *
 * Verifica que o Painel ("resumo do último boletim aprovado") só muda a partir
 * da execução do boletim APROVADO do usuário autenticado:
 *   - não muda após a geração de rascunho (nem ao enviar nova execução);
 *   - não muda após a recusa;
 *   - muda após o aceite;
 *   - nunca mostra dados de outro usuário;
 *   - exibe apenas um resumo (não o texto completo do alerta).
 *
 * Executa em banco ISOLADO (`*_test`) e servidor PHP embutido em porta exclusiva.
 */

require_once __DIR__ . '/bootstrap.php';

$pdo = initIsolatedTestDb();

echo "====================================================\n";
echo "   TESTES - PAINEL E ALERTAS (FASE 9)\n";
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

$testPort = 18091;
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

/** Envia uma execução e gera um rascunho de boletim. Retorna [bulletin_id, status_gen]. */
function prepareDraft(string $runId, string $cookie, string $csrf): array {
    [, $sendResp] = httpReq('POST', '/api/v1/simulator/send', [
        'run_id'    => $runId,
        'envelopes' => buildSensorBatch($runId),
    ], ['X-CSRF-Token: ' . $csrf], $cookie);
    $assessmentId = (int)($sendResp['assessment']['id'] ?? 0);
    [$sGen, $genResp] = httpReq('POST', '/api/v1/bulletins/generate', ['assessment_id' => $assessmentId], ['X-CSRF-Token: ' . $csrf], $cookie);
    return [(int)($genResp['bulletin']['id'] ?? 0), $sGen];
}

try {
    // ---------------------------------------------------------------------
    // Login do usuário proprietário (viewer) e de um segundo usuário.
    // ---------------------------------------------------------------------
    [$ownerCookie, $ownerCsrf, $sLoginOwner] = login('viewer@test.local', 'TestPass#2026!');
    assertTest('1a. Login do proprietário (viewer) bem-sucedido', $sLoginOwner === 200, 'status=' . $sLoginOwner);

    [$otherCookie, $otherCsrf, $sLoginOther] = login('responsible@test.local', 'TestPass#2026!');
    assertTest('1b. Login do outro usuário (responsible) bem-sucedido', $sLoginOther === 200, 'status=' . $sLoginOther);

    // ---------------------------------------------------------------------
    // Estado inicial: nenhum boletim aprovado.
    // ---------------------------------------------------------------------
    [$sSum0, $sum0] = httpReq('GET', '/api/v1/dashboard/approved-summary', null, [], $ownerCookie);
    assertTest('2a. Resumo do Painel acessível (200)', $sSum0 === 200, 'status=' . $sSum0);
    assertTest('2b. Sem boletim aprovado → estado vazio claro (has_approved=false)', ($sum0['has_approved'] ?? null) === false);

    [, $alerts0] = httpReq('GET', '/api/v1/alerts', null, [], $ownerCookie);
    assertTest('2c. Sem boletim aprovado → nenhum alerta ativo', is_array($alerts0) && count($alerts0) === 0);

    // ---------------------------------------------------------------------
    // Geração de rascunho NÃO deve mudar o Painel nem criar alerta.
    // ---------------------------------------------------------------------
    $runId1 = 'run-' . bin2hex(random_bytes(8));
    [$bulletinId1, $sGen1] = prepareDraft($runId1, $ownerCookie, $ownerCsrf);
    assertTest('3a. Rascunho 1 gerado (201)', $sGen1 === 201 && $bulletinId1 > 0, 'status=' . $sGen1);

    [, $sumAfterGen] = httpReq('GET', '/api/v1/dashboard/approved-summary', null, [], $ownerCookie);
    assertTest('3b. Geração NÃO muda o Painel (ainda has_approved=false)', ($sumAfterGen['has_approved'] ?? null) === false);

    [, $alertsAfterGen] = httpReq('GET', '/api/v1/alerts', null, [], $ownerCookie);
    assertTest('3c. Rascunho não aceito NÃO aparece em Alertas', is_array($alertsAfterGen) && count($alertsAfterGen) === 0);

    // ---------------------------------------------------------------------
    // Aceite: o Painel muda e passa a usar a execução do boletim aprovado.
    // ---------------------------------------------------------------------
    [$sAccept, $acceptResp] = httpReq('POST', '/api/v1/bulletins/accept', ['bulletin_id' => $bulletinId1, 'expected_version' => 1], ['X-CSRF-Token: ' . $ownerCsrf], $ownerCookie);
    assertTest('4a. Aceite do rascunho 1 (200)', $sAccept === 200, 'status=' . $sAccept);

    [$sSum1, $sum1] = httpReq('GET', '/api/v1/dashboard/approved-summary', null, [], $ownerCookie);
    assertTest('4b. Após o aceite o Painel muda (has_approved=true)', $sSum1 === 200 && ($sum1['has_approved'] ?? null) === true);
    assertTest('4c. Painel usa o boletim aprovado correto', (int)($sum1['bulletin_id'] ?? 0) === $bulletinId1, 'id=' . ($sum1['bulletin_id'] ?? '-'));

    $dims = $sum1['dimensions'] ?? null;
    assertTest('4d. Resumo aprovado expõe as variáveis da execução', is_array($dims) && isset($dims['rain']['state'], $dims['river']['state'], $dims['soil']['state']));
    assertTest('4e. Chuva aprovada reflete o valor enviado (2,0 mm/h)', isset($dims['rain']['rate_mm_h']) && (float)$dims['rain']['rate_mm_h'] === 2.0);
    assertTest('4f. Temperatura aprovada reflete o valor enviado (24,0 °C)', isset($dims['temp_humidity']['temperature_c']) && (float)$dims['temp_humidity']['temperature_c'] === 24.0);
    assertTest('4g. Umidade do ar aprovada reflete o valor enviado (70 %)', isset($dims['temp_humidity']['rh_pct']) && (float)$dims['temp_humidity']['rh_pct'] === 70.0);

    $validStates = ['NORMAL', 'OBSERVATION', 'ATTENTION', 'ALERT', 'CRITICAL', 'INDETERMINATE'];
    assertTest('4h. Gravidade geral é um estado válido', in_array((string)($sum1['overall_state'] ?? ''), $validStates, true), 'state=' . ($sum1['overall_state'] ?? '-'));

    // Só um resumo: o texto completo do alerta permanece apenas na aba Alertas.
    assertTest('4i. Painel NÃO expõe o texto completo do alerta', !array_key_exists('content', $sum1));

    // Origem honesta: com IA não configurada, não se apresenta como gerado por IA.
    assertTest('4j. Origem honesta: geração sem IA real marcada como fallback', ($sum1['generation_source'] ?? null) !== 'ai');
    assertTest('4k. Origem honesta: sem fontes aprovadas não há apoio documental', ($sum1['has_rag_support'] ?? null) === false);

    [, $alerts1] = httpReq('GET', '/api/v1/alerts', null, [], $ownerCookie);
    $ownerHasAlert = is_array($alerts1) && count(array_filter($alerts1, fn($a) => (int)($a['id'] ?? 0) === $bulletinId1)) === 1;
    assertTest('4l. Alerta aprovado aparece em Alertas para o criador', $ownerHasAlert);

    // ---------------------------------------------------------------------
    // Nova geração (rascunho) NÃO deve mexer no Painel já aprovado.
    // ---------------------------------------------------------------------
    $runId2 = 'run-' . bin2hex(random_bytes(8));
    [$bulletinId2, $sGen2] = prepareDraft($runId2, $ownerCookie, $ownerCsrf);
    assertTest('5a. Rascunho 2 gerado (201)', $sGen2 === 201 && $bulletinId2 > 0, 'status=' . $sGen2);

    [, $sumAfterGen2] = httpReq('GET', '/api/v1/dashboard/approved-summary', null, [], $ownerCookie);
    assertTest('5b. Nova geração NÃO muda o Painel (ainda o boletim 1)', (int)($sumAfterGen2['bulletin_id'] ?? 0) === $bulletinId1, 'id=' . ($sumAfterGen2['bulletin_id'] ?? '-'));

    // ---------------------------------------------------------------------
    // Recusa NÃO deve mexer no Painel nem nos alertas já aprovados.
    // ---------------------------------------------------------------------
    [$sDecline] = httpReq('POST', '/api/v1/bulletins/decline', ['bulletin_id' => $bulletinId2], ['X-CSRF-Token: ' . $ownerCsrf], $ownerCookie);
    assertTest('6a. Recusa do rascunho 2 (200)', $sDecline === 200, 'status=' . $sDecline);

    [, $sumAfterDecline] = httpReq('GET', '/api/v1/dashboard/approved-summary', null, [], $ownerCookie);
    assertTest('6b. Recusa NÃO muda o Painel (ainda o boletim 1)', (int)($sumAfterDecline['bulletin_id'] ?? 0) === $bulletinId1, 'id=' . ($sumAfterDecline['bulletin_id'] ?? '-'));

    [, $alertsAfterDecline] = httpReq('GET', '/api/v1/alerts', null, [], $ownerCookie);
    $stillHasAlert = is_array($alertsAfterDecline) && count($alertsAfterDecline) === 1 && (int)($alertsAfterDecline[0]['id'] ?? 0) === $bulletinId1;
    assertTest('6c. Recusa não remove o alerta já aprovado anterior', $stillHasAlert);

    // ---------------------------------------------------------------------
    // Isolamento: o Painel nunca mostra dados de outro usuário.
    // ---------------------------------------------------------------------
    [$sSumOther, $sumOther] = httpReq('GET', '/api/v1/dashboard/approved-summary', null, [], $otherCookie);
    assertTest('7a. Outro usuário NÃO vê resumo aprovado alheio (has_approved=false)', $sSumOther === 200 && ($sumOther['has_approved'] ?? null) === false);

    [, $alertsOther] = httpReq('GET', '/api/v1/alerts', null, [], $otherCookie);
    $otherMatching = is_array($alertsOther)
        ? count(array_filter($alertsOther, fn($a) => (int)($a['id'] ?? 0) === $bulletinId1))
        : -1;
    assertTest('7b. Outro usuário NÃO vê o alerta do proprietário', $otherMatching === 0, 'matching=' . $otherMatching);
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
