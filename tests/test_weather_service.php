<?php
declare(strict_types=1);

/**
 * Testes do WeatherService (previsão meteorológica REAL — fonte externa).
 *
 * Usa respostas SIMULADAS da API (fetcher injetado) para cobrir:
 *   - resposta normal da fonte (temperatura, condição, chuva, umidade, vento,
 *     previsão horária e diária, atribuição da fonte);
 *   - erro do provedor (indisponível) sem cache → nada é exibido/inventado;
 *   - dados desatualizados (cache servido como "stale");
 *   - ausência de previsão na resposta;
 *   - cache "fresco" evitando nova chamada à fonte;
 *   - previsão desativada por configuração.
 *
 * Executa em banco ISOLADO (`*_test`). Não faz chamadas de rede reais.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../src/Services/WeatherService.php';

use AmbienteSeguro\Services\WeatherService;

$pdo = initIsolatedTestDb();

echo "====================================================\n";
echo "   TESTES - WEATHER SERVICE (PREVISÃO REAL)\n";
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

function resetWeatherCache(PDO $pdo): void {
    $pdo->exec("DELETE FROM weather_cache");
}

/**
 * Constrói um payload Open-Meteo simulado.
 * @param bool $withForecast quando false, omite hourly/daily (ausência de previsão).
 */
function sampleWeatherPayload(bool $withForecast = true): string {
    $start = strtotime('2026-12-02 14:00:00');
    $hours = []; $temps = []; $probs = []; $codes = [];
    for ($i = 0; $i < 48; $i++) {
        $hours[] = date('Y-m-d\TH:i', $start + $i * 3600);
        $temps[] = 20 + ($i % 10);
        $probs[] = ($i * 7) % 100;
        $codes[] = 2;
    }
    $days = []; $dmax = []; $dmin = []; $dprob = []; $dcode = [];
    for ($d = 0; $d < 7; $d++) {
        $days[]  = date('Y-m-d', $start + $d * 86400);
        $dmax[]  = 30 + $d;
        $dmin[]  = 18 + $d;
        $dprob[] = 10 + $d * 5;
        $dcode[] = 3;
    }

    $payload = [
        'latitude'  => -21.6,
        'longitude' => -48.36,
        'timezone'  => 'America/Sao_Paulo',
        'current'   => [
            'time'                 => '2026-12-02T14:00',
            'temperature_2m'       => 24.5,
            'relative_humidity_2m' => 70,
            'weather_code'         => 2,
            'wind_speed_10m'       => 12.3,
            'precipitation'        => 0.0,
        ],
        'current_units' => [
            'temperature_2m'       => '°C',
            'relative_humidity_2m' => '%',
            'wind_speed_10m'       => 'km/h',
        ],
    ];

    if ($withForecast) {
        $payload['hourly'] = [
            'time'                      => $hours,
            'temperature_2m'            => $temps,
            'precipitation_probability' => $probs,
            'weather_code'              => $codes,
        ];
        $payload['daily'] = [
            'time'                           => $days,
            'weather_code'                   => $dcode,
            'temperature_2m_max'             => $dmax,
            'temperature_2m_min'             => $dmin,
            'precipitation_probability_max'  => $dprob,
        ];
    }

    return json_encode($payload, JSON_UNESCAPED_UNICODE);
}

/** Fetcher de sucesso que conta chamadas. */
function okFetcher(string $body, int &$calls): callable {
    return function (string $url) use ($body, &$calls): array {
        $calls++;
        return ['ok' => true, 'status' => 200, 'body' => $body, 'error' => ''];
    };
}

/** Fetcher que simula falha do provedor. */
function failFetcher(int &$calls): callable {
    return function (string $url) use (&$calls): array {
        $calls++;
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'timeout'];
    };
}

function makeWeather(PDO $pdo, callable $fetcher, array $overrides = []): WeatherService {
    $config = array_merge([
        'enabled'       => true,
        'provider'      => 'open-meteo',
        'base_url'      => 'https://api.open-meteo.example/v1/forecast',
        'latitude'      => -21.6033,
        'longitude'     => -48.3658,
        'location_name' => 'Matão-SP',
        'timezone'      => 'America/Sao_Paulo',
        'cache_ttl'     => 10,
        'stale_max'     => 180,
    ], $overrides);
    return new WeatherService($pdo, $fetcher, $config);
}

// ---------------------------------------------------------------------------
// 1. Resposta normal da fonte (dados simulados da API).
// ---------------------------------------------------------------------------
resetWeatherCache($pdo);
$calls = 0;
$svc = makeWeather($pdo, okFetcher(sampleWeatherPayload(true), $calls));
$w = $svc->getWeather();

assertTest('1a. Fonte disponível → available=true', $w['available'] === true);
assertTest('1b. Temperatura atual da fonte (24,5 °C)', (float)($w['current']['temperature_c'] ?? -1) === 24.5);
assertTest('1c. Condição do tempo derivada do código do tempo', ($w['current']['condition'] ?? '') === 'Parcialmente nublado');
assertTest('1d. Umidade do ar da fonte (70 %)', (float)($w['current']['humidity_pct'] ?? -1) === 70.0);
assertTest('1e. Vento da fonte (12,3 km/h)', (float)($w['current']['wind_speed_kmh'] ?? -1) === 12.3);
assertTest('1f. Probabilidade de chuva atual presente', $w['current']['precipitation_probability_pct'] !== null);
assertTest('1g. Previsão horária com 24 entradas', is_array($w['hourly']) && count($w['hourly']) === 24, 'n=' . count($w['hourly']));
assertTest('1h. Previsão diária presente (7 dias)', is_array($w['daily']) && count($w['daily']) === 7, 'n=' . count($w['daily']));
assertTest('1i. Nome da fonte informado (Open-Meteo)', ($w['source']['name'] ?? '') === 'Open-Meteo');
assertTest('1j. Atribuição exigida registrada', str_contains((string)($w['source']['attribution'] ?? ''), 'Open-Meteo'));
assertTest('1k. Horário de observação presente', !empty($w['timestamps']['observed_at']));
assertTest('1l. Última atualização presente', !empty($w['timestamps']['last_updated']));
assertTest('1m. Emissão da previsão não fornecida pela fonte → null',
    array_key_exists('forecast_issued_at', $w['timestamps']) && $w['timestamps']['forecast_issued_at'] === null);
assertTest('1n. Avisos oficiais separados e com nota da fonte', $w['alerts'] === [] && !empty($w['alerts_note']));

// ---------------------------------------------------------------------------
// 2. Cache "fresco" evita nova chamada à fonte.
// ---------------------------------------------------------------------------
$callsBefore = $calls;
$w2 = $svc->getWeather();
assertTest('2a. Segunda leitura usa cache (não chama a fonte)', $calls === $callsBefore, "calls={$calls}");
assertTest('2b. Cache fresco mantém available=true e stale=false', $w2['available'] === true && $w2['stale'] === false);

// ---------------------------------------------------------------------------
// 3. Erro do provedor sem cache → nada inventado.
// ---------------------------------------------------------------------------
resetWeatherCache($pdo);
$failCalls = 0;
$svcFail = makeWeather($pdo, failFetcher($failCalls));
$wf = $svcFail->getWeather();
assertTest('3a. Erro do provedor → available=false', $wf['available'] === false);
assertTest('3b. Erro do provedor → current nulo (não inventa valores)', $wf['current'] === null);
assertTest('3c. Erro do provedor → sem previsão horária/diária', $wf['hourly'] === [] && $wf['daily'] === []);
assertTest('3d. Motivo do erro informado', ($wf['reason'] ?? '') === 'provider_unavailable');
assertTest('3e. Mensagem clara para o usuário', !empty($wf['message']));
assertTest('3f. Fonte ainda identificada mesmo em falha', ($wf['source']['name'] ?? '') === 'Open-Meteo');

// ---------------------------------------------------------------------------
// 4. Dados desatualizados (cache servido como "stale").
// ---------------------------------------------------------------------------
resetWeatherCache($pdo);
$seedCalls = 0;
$seedSvc = makeWeather($pdo, okFetcher(sampleWeatherPayload(true), $seedCalls));
$seedSvc->getWeather(); // grava o cache
// Envelhece o cache: busca há 60 min, expirado há 50 min (dentro da tolerância de 180 min).
$stmt = $pdo->prepare("UPDATE weather_cache SET fetched_at = :f, expires_at = :e");
$stmt->execute([
    ':f' => date('Y-m-d H:i:s', time() - 3600),
    ':e' => date('Y-m-d H:i:s', time() - 3000),
]);
$staleCalls = 0;
$staleSvc = makeWeather($pdo, failFetcher($staleCalls)); // fonte cai, mas há cache
$ws = $staleCalls >= 0 ? $staleSvc->getWeather() : null;
assertTest('4a. Fonte caiu mas há cache dentro da tolerância → available=true', ($ws['available'] ?? false) === true);
assertTest('4b. Dados marcados como desatualizados (stale=true)', ($ws['stale'] ?? false) === true);
assertTest('4c. Aviso claro de desatualização na mensagem', str_contains((string)($ws['message'] ?? ''), 'desatualiz'));
assertTest('4d. Valores do cache ainda presentes', (float)($ws['current']['temperature_c'] ?? -1) === 24.5);

// Cache muito antigo + fonte caída → indisponível (não serve dado velho demais).
resetWeatherCache($pdo);
$seedCalls2 = 0;
makeWeather($pdo, okFetcher(sampleWeatherPayload(true), $seedCalls2))->getWeather();
$stmt = $pdo->prepare("UPDATE weather_cache SET fetched_at = :f, expires_at = :e");
$stmt->execute([
    ':f' => date('Y-m-d H:i:s', time() - 400 * 60),
    ':e' => date('Y-m-d H:i:s', time() - 390 * 60),
]);
$oldSvc = makeWeather($pdo, failFetcher($staleCalls));
$wo = $oldSvc->getWeather();
assertTest('4e. Cache além da tolerância + fonte caída → available=false', ($wo['available'] ?? true) === false);

// ---------------------------------------------------------------------------
// 5. Ausência de previsão na resposta (só condições atuais).
// ---------------------------------------------------------------------------
resetWeatherCache($pdo);
$noFcCalls = 0;
$noFcSvc = makeWeather($pdo, okFetcher(sampleWeatherPayload(false), $noFcCalls));
$wn = $noFcSvc->getWeather();
assertTest('5a. Sem previsão na fonte → available=true (condições atuais existem)', ($wn['available'] ?? false) === true);
assertTest('5b. Sem previsão horária → lista vazia', ($wn['hourly'] ?? null) === []);
assertTest('5c. Sem previsão diária → lista vazia', ($wn['daily'] ?? null) === []);

// ---------------------------------------------------------------------------
// 6. Previsão desativada por configuração.
// ---------------------------------------------------------------------------
resetWeatherCache($pdo);
$disCalls = 0;
$disSvc = makeWeather($pdo, okFetcher(sampleWeatherPayload(true), $disCalls), ['enabled' => false]);
$wd = $disSvc->getWeather();
assertTest('6a. Desativada → available=false', ($wd['available'] ?? true) === false);
assertTest('6b. Desativada → motivo "disabled"', ($wd['reason'] ?? '') === 'disabled');
assertTest('6c. Desativada → nenhuma chamada à fonte', $disCalls === 0);

echo "\n----------------------------------------------------\n";
echo "RESULTADO: {$passCount} passaram, {$failCount} falharam.\n";
echo "----------------------------------------------------\n";

if ($failCount > 0) {
    exit(1);
}
