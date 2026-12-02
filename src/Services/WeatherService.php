<?php
declare(strict_types=1);

namespace AmbienteSeguro\Services;

use AmbienteSeguro\Config\Database;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Previsão meteorológica REAL para o Painel do Ambiente Seguro.
 *
 * Fonte: Open-Meteo (https://open-meteo.com/), API pública documentada, sem
 * chave de API, com dados sob licença CC BY 4.0. A atribuição exigida é
 * exposta ao frontend em `source.attribution`.
 *
 * Garantias:
 *  - SOMENTE previsão real da fonte externa. NUNCA usa dados do simulador,
 *    NUNCA usa IA/RAG para calcular ou inventar valores.
 *  - As chamadas HTTP acontecem exclusivamente no backend; nenhuma chave
 *    sensível vai para o navegador (as chaves, quando houver, vêm de env).
 *  - Timeout e cache com validade documentada; se a fonte falhar e houver
 *    cache dentro da janela de tolerância, devolve o cache marcado como
 *    `stale` (desatualizado). Sem cache, devolve `available=false`.
 *
 * Parâmetros de configuração (variáveis de ambiente):
 *  - WEATHER_ENABLED              (default: true)
 *  - WEATHER_PROVIDER             (default: open-meteo)
 *  - WEATHER_BASE_URL             (default: https://api.open-meteo.com/v1/forecast)
 *  - WEATHER_API_KEY              (default: vazio — Open-Meteo não exige chave)
 *  - WEATHER_LATITUDE             (default: -21.6033 — Matão-SP)
 *  - WEATHER_LONGITUDE            (default: -48.3658 — Matão-SP)
 *  - WEATHER_LOCATION_NAME        (default: Matão-SP)
 *  - WEATHER_TIMEZONE             (default: America/Sao_Paulo)
 *  - WEATHER_TIMEOUT_SECONDS      (default: 8)
 *  - WEATHER_CACHE_TTL_MINUTES    (default: 10)  — validade do cache "fresco"
 *  - WEATHER_STALE_MAX_MINUTES    (default: 180) — tolerância máxima ao servir cache velho
 */
final class WeatherService
{
    private const SOURCE = [
        'id'          => 'open-meteo',
        'name'        => 'Open-Meteo',
        'url'         => 'https://open-meteo.com/',
        'attribution' => 'Dados meteorológicos fornecidos por Open-Meteo.com (licença Creative Commons CC BY 4.0).',
    ];

    private const ALERTS_NOTE =
        'A fonte de previsão utilizada (Open-Meteo) não fornece avisos meteorológicos oficiais. '
        . 'Avisos oficiais de terceiros só apareceriam aqui se uma fonte verificável que os forneça estiver conectada.';

    /** Códigos WMO → descrição em português simples. */
    private const WMO_MAP = [
        0  => 'Céu limpo',
        1  => 'Predominantemente limpo',
        2  => 'Parcialmente nublado',
        3  => 'Nublado',
        45 => 'Névoa',
        48 => 'Névoa com geada',
        51 => 'Garoa leve',
        53 => 'Garoa moderada',
        55 => 'Garoa intensa',
        56 => 'Garoa congelante leve',
        57 => 'Garoa congelante intensa',
        61 => 'Chuva leve',
        63 => 'Chuva moderada',
        65 => 'Chuva forte',
        66 => 'Chuva congelante leve',
        67 => 'Chuva congelante forte',
        71 => 'Neve leve',
        73 => 'Neve moderada',
        75 => 'Neve forte',
        77 => 'Grãos de neve',
        80 => 'Pancadas de chuva leves',
        81 => 'Pancadas de chuva moderadas',
        82 => 'Pancadas de chuva violentas',
        85 => 'Pancadas de neve leves',
        86 => 'Pancadas de neve fortes',
        95 => 'Tempestade',
        96 => 'Tempestade com granizo leve',
        99 => 'Tempestade com granizo forte',
    ];

    private PDO $pdo;
    private ?object $fetcher;
    private array $config;
    private DateTimeZone $tz;

    /**
     * @param callable|null $httpFetcher Assinatura: fn(string $url): array{ok:bool,status:int,body:string,error:string}
     *                                    Injetável para testes; por padrão usa cURL.
     */
    public function __construct(?PDO $pdo = null, ?callable $httpFetcher = null, ?array $config = null)
    {
        $this->pdo = $pdo ?? Database::getConnection();

        $env = [
            'enabled'        => $this->envBool('WEATHER_ENABLED', true),
            'provider'       => (string)(getenv('WEATHER_PROVIDER') ?: 'open-meteo'),
            'base_url'       => (string)(getenv('WEATHER_BASE_URL') ?: 'https://api.open-meteo.com/v1/forecast'),
            'api_key'        => (string)(getenv('WEATHER_API_KEY') ?: ''),
            'latitude'       => $this->envFloat('WEATHER_LATITUDE', -21.6033),
            'longitude'      => $this->envFloat('WEATHER_LONGITUDE', -48.3658),
            'location_name'  => (string)(getenv('WEATHER_LOCATION_NAME') ?: 'Matão-SP'),
            'timezone'       => (string)(getenv('WEATHER_TIMEZONE') ?: 'America/Sao_Paulo'),
            'timeout'        => $this->envInt('WEATHER_TIMEOUT_SECONDS', 8, 2, 30),
            'cache_ttl'      => $this->envInt('WEATHER_CACHE_TTL_MINUTES', 10, 1, 1440),
            'stale_max'      => $this->envInt('WEATHER_STALE_MAX_MINUTES', 180, 1, 10080),
            'forecast_days'  => 7,
        ];
        $this->config = $config !== null ? array_merge($env, $config) : $env;

        try {
            $this->tz = new DateTimeZone((string)$this->config['timezone']);
        } catch (Throwable $e) {
            $this->tz = new DateTimeZone('America/Sao_Paulo');
        }

        $this->fetcher = $httpFetcher !== null ? (object)['fn' => $httpFetcher] : null;
    }

    /**
     * Retorna a previsão normalizada para o Painel.
     *
     * @return array<string,mixed>
     */
    public function getWeather(): array
    {
        $location = [
            'name'      => (string)$this->config['location_name'],
            'latitude'  => (float)$this->config['latitude'],
            'longitude' => (float)$this->config['longitude'],
            'timezone'  => (string)$this->config['timezone'],
        ];

        if (empty($this->config['enabled'])) {
            return $this->unavailable('disabled',
                'A previsão do tempo real está desativada na configuração do servidor.', $location);
        }

        $cacheKey = $this->cacheKey();
        $cached   = $this->readCache($cacheKey);
        $now      = time();

        // Cache "fresco": dentro da validade (TTL documentado).
        if ($cached !== null && $now < $cached['expires_ts']) {
            $payload = $cached['payload'];
            $payload['stale'] = false;
            return $payload;
        }

        // Tenta buscar na fonte externa.
        $fresh = $this->fetchAndNormalize($location, $cacheKey);
        if ($fresh !== null) {
            $this->writeCache($cacheKey, $fresh);
            return $fresh;
        }

        // Falha na fonte: serve cache anterior dentro da tolerância, marcado como desatualizado.
        if ($cached !== null && ($now - $cached['fetched_ts']) <= (int)$this->config['stale_max'] * 60) {
            $payload = $cached['payload'];
            $payload['stale']  = true;
            $payload['reason'] = 'stale';
            $payload['message'] =
                'A fonte de previsão está indisponível no momento. Estes dados são os mais recentes '
                . 'disponíveis e podem estar desatualizados.';
            return $payload;
        }

        return $this->unavailable('provider_unavailable',
            'Não foi possível obter a previsão do tempo real agora. Nenhum valor é exibido para não '
            . 'apresentar dados inventados.', $location);
    }

    /**
     * @param array<string,mixed> $location
     * @return array<string,mixed>|null
     */
    private function fetchAndNormalize(array $location, string $cacheKey): ?array
    {
        $url = $this->buildUrl();
        $result = $this->httpGet($url);

        if (!$result['ok']) {
            error_log('[WeatherService] Falha na fonte externa: ' . $result['error'] . ' (HTTP ' . $result['status'] . ')');
            return null;
        }

        $raw = json_decode($result['body'], true);
        if (!is_array($raw) || !isset($raw['current']) && !isset($raw['hourly']) && !isset($raw['daily'])) {
            error_log('[WeatherService] Resposta da fonte em formato inesperado.');
            return null;
        }

        return $this->normalize($raw, $location);
    }

    /**
     * Normaliza a resposta bruta da fonte em um payload estável para o cliente.
     *
     * @param array<string,mixed> $raw
     * @param array<string,mixed> $location
     * @return array<string,mixed>
     */
    private function normalize(array $raw, array $location): array
    {
        $fetchedAt = new DateTimeImmutable('now', $this->tz);
        $expiresAt = $fetchedAt->modify('+' . (int)$this->config['cache_ttl'] . ' minutes');

        $cur       = is_array($raw['current'] ?? null) ? $raw['current'] : [];
        $hourlyRaw = is_array($raw['hourly'] ?? null) ? $raw['hourly'] : [];
        $dailyRaw  = is_array($raw['daily'] ?? null) ? $raw['daily'] : [];

        $observedAt = $cur['time'] ?? null;

        $hourly = $this->buildHourly($hourlyRaw, is_string($observedAt) ? $observedAt : null);

        // Probabilidade de chuva atual: usa a hora corrente da previsão horária
        // (a resposta `current` do Open-Meteo não traz probabilidade diretamente).
        $currentPrecipProb = $hourly[0]['precipitation_probability_pct'] ?? null;

        $current = [
            'temperature_c'                  => $this->num($cur['temperature_2m'] ?? null),
            'humidity_pct'                   => $this->num($cur['relative_humidity_2m'] ?? null),
            'wind_speed_kmh'                 => $this->num($cur['wind_speed_10m'] ?? null),
            'precipitation_probability_pct'  => $currentPrecipProb,
            'precipitation_mm'               => $this->num($cur['precipitation'] ?? null),
            'weather_code'                   => $cur['weather_code'] ?? null,
            'condition'                      => $this->condition((int)($cur['weather_code'] ?? -1)),
        ];

        $daily = $this->buildDaily($dailyRaw);

        return [
            'available'    => true,
            'stale'        => false,
            'reason'       => null,
            'message'      => '',
            'source'       => self::SOURCE,
            'location'     => $location,
            'units'        => [
                'temperature' => '°C',
                'wind'        => 'km/h',
                'humidity'    => '%',
                'precipitation_probability' => '%',
                'precipitation' => 'mm',
            ],
            'timestamps'   => [
                'observed_at'        => $observedAt,
                'forecast_issued_at' => null, // a fonte não informa o horário de emissão da previsão
                'last_updated'       => $fetchedAt->format('c'),
                'last_updated_local' => $fetchedAt->format('d/m/Y H:i'),
                'expires_at'         => $expiresAt->format('c'),
            ],
            'current'      => $current,
            'hourly'       => $hourly,
            'daily'        => $daily,
            'alerts'       => [],
            'alerts_note'  => self::ALERTS_NOTE,
        ];
    }

    /**
     * @param array<string,mixed> $hourlyRaw
     * @return array<int,array<string,mixed>>
     */
    private function buildHourly(array $hourlyRaw, ?string $observedAt): array
    {
        $times = is_array($hourlyRaw['time'] ?? null) ? $hourlyRaw['time'] : [];
        $temps = is_array($hourlyRaw['temperature_2m'] ?? null) ? $hourlyRaw['temperature_2m'] : [];
        $probs = is_array($hourlyRaw['precipitation_probability'] ?? null) ? $hourlyRaw['precipitation_probability'] : [];
        $codes = is_array($hourlyRaw['weather_code'] ?? null) ? $hourlyRaw['weather_code'] : [];

        // Inicia na hora corrente (a primeira hora >= horário de observação).
        $start = 0;
        if ($observedAt !== null) {
            foreach ($times as $i => $t) {
                if (is_string($t) && $t >= $observedAt) { $start = $i; break; }
                $start = $i + 1;
            }
        }

        $out = [];
        $limit = min(count($times), $start + 24);
        for ($i = $start; $i < $limit; $i++) {
            $code = isset($codes[$i]) ? (int)$codes[$i] : null;
            $out[] = [
                'time'                           => $times[$i] ?? null,
                'temperature_c'                  => $this->num($temps[$i] ?? null),
                'precipitation_probability_pct'  => $this->num($probs[$i] ?? null),
                'weather_code'                   => $code,
                'condition'                      => $code === null ? null : $this->condition($code),
            ];
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $dailyRaw
     * @return array<int,array<string,mixed>>
     */
    private function buildDaily(array $dailyRaw): array
    {
        $dates = is_array($dailyRaw['time'] ?? null) ? $dailyRaw['time'] : [];
        $maxs  = is_array($dailyRaw['temperature_2m_max'] ?? null) ? $dailyRaw['temperature_2m_max'] : [];
        $mins  = is_array($dailyRaw['temperature_2m_min'] ?? null) ? $dailyRaw['temperature_2m_min'] : [];
        $probs = is_array($dailyRaw['precipitation_probability_max'] ?? null) ? $dailyRaw['precipitation_probability_max'] : [];
        $codes = is_array($dailyRaw['weather_code'] ?? null) ? $dailyRaw['weather_code'] : [];

        $out = [];
        foreach ($dates as $i => $date) {
            $code = isset($codes[$i]) ? (int)$codes[$i] : null;
            $out[] = [
                'date'                           => $date,
                'temp_min_c'                     => $this->num($mins[$i] ?? null),
                'temp_max_c'                     => $this->num($maxs[$i] ?? null),
                'precipitation_probability_pct'  => $this->num($probs[$i] ?? null),
                'weather_code'                   => $code,
                'condition'                      => $code === null ? null : $this->condition($code),
            ];
        }
        return $out;
    }

    private function condition(int $code): string
    {
        return self::WMO_MAP[$code] ?? 'Condição não informada';
    }

    private function buildUrl(): string
    {
        $params = [
            'latitude'        => (string)$this->config['latitude'],
            'longitude'       => (string)$this->config['longitude'],
            'timezone'        => (string)$this->config['timezone'],
            'temperature_unit' => 'celsius',
            'wind_speed_unit' => 'kmh',
            'precipitation_unit' => 'mm',
            'forecast_days'   => (string)(int)$this->config['forecast_days'],
            'current'         => 'temperature_2m,relative_humidity_2m,weather_code,wind_speed_10m,precipitation',
            'hourly'          => 'temperature_2m,precipitation_probability,weather_code',
            'daily'           => 'weather_code,temperature_2m_max,temperature_2m_min,precipitation_probability_max',
        ];
        $base = (string)$this->config['base_url'];
        $sep  = str_contains($base, '?') ? '&' : '?';
        return $base . $sep . http_build_query($params);
    }

    /**
     * @return array{ok:bool,status:int,body:string,error:string}
     */
    private function httpGet(string $url): array
    {
        if ($this->fetcher !== null) {
            $fn = $this->fetcher->fn;
            $r  = $fn($url);
            return is_array($r) ? $r + ['ok' => false, 'status' => 0, 'body' => '', 'error' => ''] : ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'fetcher_invalido'];
        }

        $ch = curl_init($url);
        $headers = ['Accept: application/json'];
        if (!empty($this->config['api_key'])) {
            // Chave (quando o provedor exigir) vem SOMENTE de variável de ambiente.
            $headers[] = 'Authorization: Bearer ' . (string)$this->config['api_key'];
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => (int)$this->config['timeout'],
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $body  = curl_exec($ch);
        $code  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = (string)curl_error($ch);
        curl_close($ch);

        if ($error !== '') {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => $error];
        }
        if ($code !== 200 || !is_string($body) || $body === '') {
            return ['ok' => false, 'status' => $code, 'body' => is_string($body) ? $body : '', 'error' => "http_{$code}"];
        }
        return ['ok' => true, 'status' => 200, 'body' => $body, 'error' => ''];
    }

    /**
     * @param array<string,mixed> $location
     * @return array<string,mixed>
     */
    private function unavailable(string $reason, string $message, array $location): array
    {
        return [
            'available'    => false,
            'stale'        => false,
            'reason'       => $reason,
            'message'      => $message,
            'source'       => self::SOURCE,
            'location'     => $location,
            'units'        => [
                'temperature' => '°C',
                'wind'        => 'km/h',
                'humidity'    => '%',
                'precipitation_probability' => '%',
                'precipitation' => 'mm',
            ],
            'timestamps'   => [
                'observed_at'        => null,
                'forecast_issued_at' => null,
                'last_updated'       => null,
                'last_updated_local' => null,
                'expires_at'         => null,
            ],
            'current'      => null,
            'hourly'       => [],
            'daily'        => [],
            'alerts'       => [],
            'alerts_note'  => self::ALERTS_NOTE,
        ];
    }

    private function cacheKey(): string
    {
        return hash('sha256', implode('|', [
            (string)$this->config['provider'],
            (string)$this->config['latitude'],
            (string)$this->config['longitude'],
            (string)$this->config['timezone'],
            (string)(int)$this->config['forecast_days'],
        ]));
    }

    /** @return array{payload:array<string,mixed>,fetched_ts:int,expires_ts:int}|null */
    private function readCache(string $cacheKey): ?array
    {
        if (!$this->tableExists('weather_cache')) {
            return null;
        }
        try {
            $stmt = $this->pdo->prepare(
                "SELECT payload_json, fetched_at, expires_at FROM weather_cache WHERE cache_key = :k LIMIT 1"
            );
            $stmt->execute([':k' => $cacheKey]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }
            $payload = json_decode((string)$row['payload_json'], true);
            if (!is_array($payload)) {
                return null;
            }
            $fetchedTs = (int)strtotime((string)$row['fetched_at']);
            $expiresTs = (int)strtotime((string)$row['expires_at']);
            return ['payload' => $payload, 'fetched_ts' => $fetchedTs, 'expires_ts' => $expiresTs];
        } catch (Throwable $e) {
            error_log('[WeatherService] Falha ao ler cache: ' . $e->getMessage());
            return null;
        }
    }

    /** @param array<string,mixed> $payload */
    private function writeCache(string $cacheKey, array $payload): void
    {
        if (!$this->tableExists('weather_cache')) {
            return;
        }
        try {
            $now       = new DateTimeImmutable('now', $this->tz);
            $expiresAt = $now->modify('+' . (int)$this->config['cache_ttl'] . ' minutes');
            $stmt = $this->pdo->prepare("
                INSERT INTO weather_cache (cache_key, provider, location_key, payload_json, fetched_at, expires_at)
                VALUES (:k, :p, :l, :j, :f, :e)
                ON DUPLICATE KEY UPDATE
                    payload_json = VALUES(payload_json),
                    provider     = VALUES(provider),
                    location_key = VALUES(location_key),
                    fetched_at   = VALUES(fetched_at),
                    expires_at   = VALUES(expires_at)
            ");
            $stmt->execute([
                ':k' => $cacheKey,
                ':p' => (string)$this->config['provider'],
                ':l' => (string)$this->config['location_name'],
                ':j' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                ':f' => $now->format('Y-m-d H:i:s'),
                ':e' => $expiresAt->format('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            error_log('[WeatherService] Falha ao gravar cache: ' . $e->getMessage());
        }
    }

    private function tableExists(string $table): bool
    {
        try {
            $stmt = $this->pdo->prepare("
                SELECT COUNT(*) FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND TABLE_TYPE = 'BASE TABLE'
            ");
            $stmt->execute([':t' => $table]);
            return (int)$stmt->fetchColumn() > 0;
        } catch (Throwable $e) {
            return false;
        }
    }

    private function num(mixed $v): ?float
    {
        return is_numeric($v) ? (float)$v : null;
    }

    private function envBool(string $key, bool $default): bool
    {
        $v = getenv($key);
        if ($v === false || $v === '') {
            return $default;
        }
        return in_array(strtolower((string)$v), ['1', 'true', 'yes', 'on'], true);
    }

    private function envInt(string $key, int $default, int $min, int $max): int
    {
        $v = getenv($key);
        $n = ($v === false || !is_numeric($v)) ? $default : (int)$v;
        return max($min, min($max, $n));
    }

    private function envFloat(string $key, float $default): float
    {
        $v = getenv($key);
        return ($v === false || !is_numeric($v)) ? $default : (float)$v;
    }
}
