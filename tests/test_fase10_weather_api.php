<?php
declare(strict_types=1);

/**
 * Fase 10 — Endpoint da previsão do tempo REAL (backend).
 *
 * Verifica de ponta a ponta que:
 *   - o endpoint exige autenticação;
 *   - quando a previsão está desativada, o backend reporta indisponibilidade
 *     SEM inventar valores (não usa o simulador como previsão);
 *   - quando a fonte externa falha, o backend reporta indisponibilidade de
 *     forma clara, mantendo a identificação da fonte, sem inventar números.
 *
 * Executa em banco ISOLADO (`*_test`) com servidor PHP embutido. A fonte real
 * NÃO é chamada: usamos uma URL inalcançável e a desativação por configuração.
 */

require_once __DIR__ . '/bootstrap.php';

$pdo = initIsolatedTestDb();

echo "====================================================\n";
echo "   TESTES - API DE PREVISÃO DO TEMPO (FASE 10)\n";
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

function startServer(int $port, array $overrides): array {
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $env = getTestEnv($overrides);
    $cmd = "\"" . PHP_BINARY . "\" -S 127.0.0.1:{$port} -t public public/index.php";
    $proc = proc_open($cmd, $descriptors, $pipes, __DIR__ . '/..', $env);
    usleep(700000);
    return [$proc, $pipes];
}

function stopServer($proc): void {
    if (is_resource($proc)) {
        proc_terminate($proc);
        proc_close($proc);
    }
}

function httpReq(int $port, string $method, string $path, ?array $body = null, array $headers = [], ?string &$cookieHeader = null): array {
    $url = "http://127.0.0.1:{$port}{$path}";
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
    foreach (($http_response_header ?? []) as $h) {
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

function login(int $port, string $email, string $password): array {
    $cookie = null;
    [, $csrfResp] = httpReq($port, 'GET', '/api/v1/auth/csrf', null, [], $cookie);
    $csrf = $csrfResp['csrf_token'] ?? '';
    [$status, $resp] = httpReq($port, 'POST', '/api/v1/auth/login', [
        'email'      => $email,
        'password'   => $password,
        'csrf_token' => $csrf,
    ], ['X-CSRF-Token: ' . $csrf], $cookie);
    return [$cookie, $resp['csrf_token'] ?? $csrf, $status];
}

// ---------------------------------------------------------------------------
// Cenário A — previsão DESATIVADA na configuração.
// ---------------------------------------------------------------------------
$portA = 18095;
[$procA, ] = startServer($portA, ['WEATHER_ENABLED' => 'false']);
try {
    // Sem autenticação → 401 (o Painel é protegido).
    [$sNoAuth] = httpReq($portA, 'GET', '/api/v1/weather/current');
    assertTest('A1. Endpoint exige autenticação (401 sem sessão)', $sNoAuth === 401, 'status=' . $sNoAuth);

    [$cookie, $csrf, $sLogin] = login($portA, 'viewer@test.local', 'TestPass#2026!');
    assertTest('A2. Login bem-sucedido', $sLogin === 200, 'status=' . $sLogin);

    [$s, $w] = httpReq($portA, 'GET', '/api/v1/weather/current', null, [], $cookie);
    assertTest('A3. Desativada → 200 com available=false', $s === 200 && ($w['available'] ?? true) === false, 'status=' . $s);
    assertTest('A4. Desativada → motivo "disabled"', ($w['reason'] ?? '') === 'disabled');
    assertTest('A5. Desativada → sem valores inventados (current nulo)', array_key_exists('current', $w) && $w['current'] === null);
    assertTest('A6. Desativada → sem previsão horária/diária', ($w['hourly'] ?? null) === [] && ($w['daily'] ?? null) === []);
} finally {
    stopServer($procA);
}

// ---------------------------------------------------------------------------
// Cenário B — fonte externa INALCANÇÁVEL (erro do provedor).
// ---------------------------------------------------------------------------
$portB = 18096;
[$procB, ] = startServer($portB, [
    'WEATHER_ENABLED'         => 'true',
    'WEATHER_BASE_URL'        => 'http://127.0.0.1:1/v1/forecast',
    'WEATHER_TIMEOUT_SECONDS' => '3',
]);
try {
    [$cookieB, $csrfB, $sLoginB] = login($portB, 'viewer@test.local', 'TestPass#2026!');
    assertTest('B1. Login bem-sucedido', $sLoginB === 200, 'status=' . $sLoginB);

    [$s, $w] = httpReq($portB, 'GET', '/api/v1/weather/current', null, [], $cookieB);
    assertTest('B2. Fonte fora do ar → 200 com available=false', $s === 200 && ($w['available'] ?? true) === false, 'status=' . $s);
    assertTest('B3. Fonte fora do ar → motivo "provider_unavailable"', ($w['reason'] ?? '') === 'provider_unavailable');
    assertTest('B4. Fonte fora do ar → current nulo (nada inventado)', array_key_exists('current', $w) && $w['current'] === null);
    assertTest('B5. Fonte identificada mesmo em falha (Open-Meteo)', ($w['source']['name'] ?? '') === 'Open-Meteo');
    assertTest('B6. Mensagem clara de indisponibilidade', !empty($w['message']));
    assertTest('B7. Localização Matão-SP informada', ($w['location']['name'] ?? '') === 'Matão-SP');
    assertTest('B8. Fuso America/Sao_Paulo informado', ($w['location']['timezone'] ?? '') === 'America/Sao_Paulo');
} finally {
    stopServer($procB);
}

echo "\n----------------------------------------------------\n";
echo "RESULTADO: {$passCount} passaram, {$failCount} falharam.\n";
echo "----------------------------------------------------\n";

if ($failCount > 0) {
    exit(1);
}
