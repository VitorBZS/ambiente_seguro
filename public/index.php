<?php
declare(strict_types=1);
// Buffer all output so PHP warnings never corrupt JSON responses
ob_start();

// Suprime poluição de avisos em respostas JSON
ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/../src/Config/Database.php';
require_once __DIR__ . '/../src/Services/AuditService.php';
require_once __DIR__ . '/../src/Services/IQArService.php';
require_once __DIR__ . '/../src/Services/RiskEngine.php';
require_once __DIR__ . '/../src/Services/TelemetryService.php';
require_once __DIR__ . '/../src/Services/RAGService.php';
require_once __DIR__ . '/../src/AI/AIProviderInterface.php';
require_once __DIR__ . '/../src/AI/GeminiAIProvider.php';
require_once __DIR__ . '/../src/Services/BulletinService.php';
require_once __DIR__ . '/../src/Services/RateLimiter.php';
require_once __DIR__ . '/../src/Services/WeatherService.php';
require_once __DIR__ . '/../src/Auth/AuthService.php';

use AmbienteSeguro\Config\Database;
use AmbienteSeguro\Services\IQArService;
use AmbienteSeguro\Services\TelemetryService;
use AmbienteSeguro\Services\BulletinService;
use AmbienteSeguro\Services\RateLimiter;
use AmbienteSeguro\Services\WeatherService;
use AmbienteSeguro\Auth\AuthService;

Database::loadEnv();

function getMaxBodyBytes(): int {
    $envVal = (int)(getenv('MAX_REQUEST_BODY_BYTES') ?: 65536);
    return $envVal > 0 ? $envVal : 65536;
}

function getHeaderValue(string $headerName): string {
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $headerName));
    if (!empty($_SERVER[$serverKey])) {
        return (string)$_SERVER[$serverKey];
    }
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strcasecmp($k, $headerName) === 0) {
                return (string)$v;
            }
        }
    }
    return '';
}

function jsonOut(int $code, mixed $data): never {
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function readJsonInput(): ?array {
    static $cached = false;
    static $parsed = null;
    if ($cached) {
        return $parsed;
    }
    $cached = true;
    $maxBytes = getMaxBodyBytes();

    $contentLength = isset($_SERVER['CONTENT_LENGTH']) ? (int)$_SERVER['CONTENT_LENGTH'] : 0;
    if ($contentLength > $maxBytes) {
        jsonOut(413, ['error' => 'payload_too_large', 'message' => 'Tamanho da requisição excede o limite permitido.']);
    }

    $rawInput = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if ($rawInput === '' || $rawInput === false) {
        $rawInput = file_get_contents('php://stdin', false, null, 0, $maxBytes + 1);
    }
    if ($rawInput === '' || $rawInput === false) {
        $parsed = null;
        return null;
    }
    if (strlen($rawInput) > $maxBytes) {
        jsonOut(413, ['error' => 'payload_too_large', 'message' => 'Tamanho da requisição excede o limite permitido.']);
    }

    $decoded = json_decode($rawInput, true);
    $parsed = is_array($decoded) ? $decoded : null;
    return $parsed;
}

function extractCsrfToken(?array $body): ?string {
    $headerToken = getHeaderValue('X-CSRF-Token');
    if ($headerToken !== '') {
        return $headerToken;
    }
    if (is_array($body) && isset($body['csrf_token']) && is_string($body['csrf_token'])) {
        return $body['csrf_token'];
    }
    if (isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
        return $_POST['csrf_token'];
    }
    return null;
}

function applySecurityHeaders(): void {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    header(
        "Content-Security-Policy: default-src 'self'; " .
        "script-src 'self' 'unsafe-inline' https://unpkg.com; " .
        "style-src 'self' 'unsafe-inline' https://unpkg.com; " .
        "img-src 'self' data: https://*.tile.openstreetmap.org; " .
        "connect-src 'self' ws://127.0.0.1:* wss://127.0.0.1:*; " .
        "frame-ancestors 'none'; base-uri 'self'; form-action 'self'"
    );
    if (AuthService::isHttpsRequest()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

function handleCors(string $method): void {
    $origin = getHeaderValue('Origin');
    if ($origin === '') {
        return;
    }

    $allowedRaw = trim((string)(getenv('CORS_ALLOWED_ORIGINS') ?: ''));
    $allowed = $allowedRaw !== '' ? array_filter(array_map('trim', explode(',', $allowedRaw))) : [];

    // Permite mesma origem explícita ou origens listadas em CORS_ALLOWED_ORIGINS (nunca '*')
    $isAllowed = in_array($origin, $allowed, true);
    if ($isAllowed) {
        header("Access-Control-Allow-Origin: {$origin}");
        header('Vary: Origin');
        header('Access-Control-Allow-Credentials: true');
        header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');
        header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
    }

    if ($method === 'OPTIONS') {
        if ($isAllowed) {
            while (ob_get_level() > 0) ob_end_clean();
            http_response_code(204);
            exit;
        }
        jsonOut(403, ['error' => 'cors_forbidden', 'message' => 'Origem não autorizada']);
    }
}

// Handler global para exceções não tratadas (sem vazar detalhes internos)
set_exception_handler(function (Throwable $e) {
    error_log('[API Unhandled Exception] ' . $e->getMessage());
    jsonOut(500, [
        'error'   => 'internal_server_error',
        'message' => 'Ocorreu um erro interno no processamento da solicitação.'
    ]);
});

// Normaliza URI e método
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri    = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$uri    = preg_replace('#^/+(Ambiente\s*Seguro/public)?#i', '', $uri);
if (!str_starts_with($uri, '/')) {
    $uri = '/' . $uri;
}

applySecurityHeaders();
handleCors($method);

$auth = new AuthService();

// Controle de acesso para páginas e arquivos estáticos protegidos
$isApiRequest = str_starts_with($uri, '/api/');
if (!$isApiRequest) {
    $currentUser = $auth->getCurrentUser();

    if ($uri === '/' || $uri === '' || $uri === '/index.html' || $uri === '/index.php') {
        if (!$currentUser) {
            while (ob_get_level() > 0) ob_end_clean();
            header('Location: /login.html');
            exit;
        }
        // Serve a SPA diretamente, inclusive sob o servidor embutido do PHP.
        // NÃO devolver `return false` aqui: o servidor embutido resolveria "/"
        // para o índice do diretório (index.php) e reexecutaria este script na
        // mesma requisição, causando "Cannot redeclare getMaxBodyBytes()".
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: text/html; charset=utf-8');
        readfile(__DIR__ . '/index.html');
        exit;
    }

    if ($uri === '/login.html') {
        if ($currentUser) {
            while (ob_get_level() > 0) ob_end_clean();
            header('Location: /index.html');
            exit;
        }
        if (php_sapi_name() === 'cli-server') {
            while (ob_get_level() > 0) ob_end_clean();
            return false;
        }
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: text/html; charset=utf-8');
        readfile(__DIR__ . '/login.html');
        exit;
    }

    if ($uri === '/landing' || $uri === '/landing.html') {
        if (php_sapi_name() === 'cli-server' && $uri === '/landing.html') {
            while (ob_get_level() > 0) ob_end_clean();
            return false;
        }
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: text/html; charset=utf-8');
        readfile(__DIR__ . '/landing.html');
        exit;
    }

    if ($uri === '/simulator' || str_starts_with($uri, '/simulator/')) {
        if (!$currentUser) {
            while (ob_get_level() > 0) ob_end_clean();
            header('Location: /login.html');
            exit;
        }
        $simFile = ($uri === '/simulator' || $uri === '/simulator/') ? __DIR__ . '/simulator/index.html' : __DIR__ . $uri;
        $realSimDir = realpath(__DIR__ . '/simulator');
        $realSimFile = realpath($simFile);
        if (!$realSimDir || !$realSimFile || !str_starts_with($realSimFile, $realSimDir) || !is_file($realSimFile)) {
            jsonOut(404, ['error' => 'not_found']);
        }
        if (php_sapi_name() === 'cli-server' && $uri !== '/simulator' && $uri !== '/simulator/') {
            while (ob_get_level() > 0) ob_end_clean();
            return false;
        }
        $ext = pathinfo($realSimFile, PATHINFO_EXTENSION);
        $mime = match ($ext) {
            'css' => 'text/css; charset=utf-8',
            'js' => 'application/javascript; charset=utf-8',
            default => 'text/html; charset=utf-8',
        };
        while (ob_get_level() > 0) ob_end_clean();
        header("Content-Type: {$mime}");
        readfile($realSimFile);
        exit;
    }

    if (php_sapi_name() === 'cli-server') {
        $filePath = __DIR__ . $uri;
        if (is_file($filePath)) {
            while (ob_get_level() > 0) ob_end_clean();
            return false;
        }
    }
}

// =========================================================================
// ROUTER DA API (/api/v1/*)
// =========================================================================

// 1. Ingestão de telemetria v1.0 (interna via X-Internal-Secret OU autenticada via sessão + simulação)
if ($uri === '/api/v1/telemetry' && $method === 'POST') {
    $secretHeader = getHeaderValue('X-Internal-Secret');
    if ($secretHeader !== '') {
        $expectedSecret = getenv('INTERNAL_API_SECRET');
        if (!$expectedSecret || !hash_equals($expectedSecret, $secretHeader)) {
            jsonOut(401, ['error' => 'unauthorized', 'message' => 'X-Internal-Secret inválido']);
        }
        $payload = readJsonInput();
        if (!is_array($payload)) {
            jsonOut(400, ['error' => 'invalid_json', 'message' => 'Corpo da requisição deve ser um JSON válido']);
        }
        $trustedOwnerId = isset($payload['owner_id']) && is_numeric($payload['owner_id']) ? (int)$payload['owner_id'] : 0;
        $service = new TelemetryService();
        [$statusCode, $response] = $service->ingest($payload, 'internal_api_caller', $trustedOwnerId);
        jsonOut($statusCode, $response);
    }

    $err = $auth->requireRole(['viewer', 'responsible']);
    if ($err) jsonOut($err[0], $err[1]);
    $user = $auth->getCurrentUser();

    $payload = readJsonInput();
    $csrfErr = $auth->requireCsrf(extractCsrfToken($payload));
    if ($csrfErr) jsonOut($csrfErr[0], $csrfErr[1]);
    if (!is_array($payload)) {
        jsonOut(400, ['error' => 'invalid_json', 'message' => 'Corpo da requisição deve ser um JSON válido']);
    }

    $rateLimiter = new RateLimiter();
    if (!$rateLimiter->allow('telemetry_user', (string)$user['id'], 60, 60) ||
        !$rateLimiter->allow('telemetry_ip', AuthService::getClientIp(), 120, 60)) {
        jsonOut(429, ['error' => 'too_many_requests', 'message' => 'Limite de envio de telemetria excedido. Aguarde 1 minuto.']);
    }

    $service = new TelemetryService();
    [$statusCode, $response] = $service->ingest($payload, 'simulator_user:' . $user['id'], (int)$user['id']);
    jsonOut($statusCode, $response);
}

// 2. Autenticação
if ($uri === '/api/v1/auth/csrf' && $method === 'GET') {
    jsonOut(200, ['csrf_token' => $auth->getOrCreateCsrfToken()]);
}

if ($uri === '/api/v1/auth/login' && $method === 'POST') {
    $data      = readJsonInput() ?? $_POST;
    // Login é feito por e-mail (o `username` interno nunca é aceito como credencial).
    $email     = trim((string)($data['email'] ?? ''));
    $password  = (string)($data['password'] ?? '');
    $csrfToken = extractCsrfToken($data);
    [$status, $resp] = $auth->login($email, $password, $csrfToken);
    jsonOut($status, $resp);
}

if ($uri === '/api/v1/auth/me' && $method === 'GET') {
    $user = $auth->getCurrentUser();
    if (!$user) {
        jsonOut(401, ['authenticated' => false]);
    }
    jsonOut(200, ['authenticated' => true, 'user' => $user]);
}

if ($uri === '/api/v1/auth/logout' && $method === 'POST') {
    $err = $auth->requireRole(['viewer', 'responsible']);
    if ($err) jsonOut($err[0], $err[1]);
    $data = readJsonInput() ?? $_POST;
    $csrfErr = $auth->requireCsrf(extractCsrfToken($data));
    if ($csrfErr) jsonOut($csrfErr[0], $csrfErr[1]);
    [$status, $resp] = $auth->logout();
    jsonOut($status, $resp);
}

// 3. Simulador (e-mail verificado + CSRF + rate limit + suporte a lote com run_id)
if ($uri === '/api/v1/simulator/send' && $method === 'POST') {
    $err = $auth->requireRole(['viewer', 'responsible']);
    if ($err) jsonOut($err[0], $err[1]);
    $payload = readJsonInput();
    $csrfErr = $auth->requireCsrf(extractCsrfToken($payload));
    if ($csrfErr) jsonOut($csrfErr[0], $csrfErr[1]);
    if (!is_array($payload)) {
        jsonOut(400, ['error' => 'invalid_json', 'message' => 'Corpo JSON inválido']);
    }
    $user = $auth->getCurrentUser();

    $rateLimiter = new RateLimiter();
    if (!$rateLimiter->allow('sim_user', (string)$user['id'], 60, 60) ||
        !$rateLimiter->allow('sim_ip', AuthService::getClientIp(), 120, 60)) {
        jsonOut(429, ['error' => 'too_many_requests', 'message' => 'Limite de requisições do simulador excedido. Aguarde 1 minuto.']);
    }

    $service = new TelemetryService();
    if (isset($payload['envelopes']) && is_array($payload['envelopes'])) {
        $runId = trim((string)($payload['run_id'] ?? ''));
        [$statusCode, $response] = $service->ingestBatch($payload['envelopes'], 'simulator_user:' . $user['id'], (int)$user['id'], $runId);
        jsonOut($statusCode, $response);
    }

    [$statusCode, $response] = $service->ingest($payload, 'simulator_user:' . $user['id'], (int)$user['id']);
    jsonOut($statusCode, $response);
}

// 4. Rotas de leitura autenticadas (sempre isoladas por owner_id)
if ($uri === '/api/v1/iqar' && $method === 'GET') {
    $err = $auth->requireRole(['viewer', 'responsible']);
    if ($err) jsonOut($err[0], $err[1]);

    $user      = $auth->getCurrentUser();
    $ownerId   = (int)$user['id'];
    $stationId = trim((string)($_GET['station_id'] ?? 'STATION-01'));
    if ($stationId === '') {
        jsonOut(400, ['error' => 'validation_error', 'message' => 'station_id é obrigatório']);
    }

    $iqarService = new IQArService();
    jsonOut(200, $iqarService->calculate($ownerId, $stationId));
}

if ($uri === '/api/v1/risk/latest' && $method === 'GET') {
    $err = $auth->requireRole(['viewer', 'responsible']);
    if ($err) jsonOut($err[0], $err[1]);

    $user      = $auth->getCurrentUser();
    $pdo       = Database::getConnection();
    $stationId = trim((string)($_GET['station_id'] ?? 'STATION-01'));
    $stmt      = $pdo->prepare("SELECT * FROM risk_assessments WHERE station_id = :sid AND owner_id = :uid ORDER BY id DESC LIMIT 1");
    $stmt->execute([':sid' => $stationId, ':uid' => (int)$user['id']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) jsonOut(404, ['error' => 'no_assessment_found']);
    $row['details'] = json_decode($row['details_json'], true);
    unset($row['details_json']);
    jsonOut(200, $row);
}

$bulletinService = new BulletinService();

if ($uri === '/api/v1/bulletins' && $method === 'GET') {
    $err = $auth->requireRole(['viewer', 'responsible']);
    if ($err) jsonOut($err[0], $err[1]);

    $user = $auth->getCurrentUser();
    $pdo  = Database::getConnection();
    $stmt = $pdo->prepare("
        SELECT b.*,
               ra.risk_level, ra.score_final, ra.details_json,
               s.name as station_name, s.id as station_id
        FROM bulletins b
        LEFT JOIN risk_assessments ra ON b.assessment_id = ra.id AND ra.owner_id = b.owner_id
        LEFT JOIN stations s ON ra.station_id = s.id
        WHERE b.owner_id = :uid
        ORDER BY b.id DESC LIMIT 50
    ");
    $stmt->execute([':uid' => (int)$user['id']]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['citations'] = !empty($r['citations_json']) ? (json_decode((string)$r['citations_json'], true) ?: []) : [];
    }
    jsonOut(200, $rows);
}

if ($uri === '/api/v1/alerts' && $method === 'GET') {
    $err = $auth->requireRole(['viewer', 'responsible']);
    if ($err) jsonOut($err[0], $err[1]);

    $user = $auth->getCurrentUser();
    $pdo  = Database::getConnection();
    $stmt = $pdo->prepare("
        SELECT b.*,
               ra.risk_level, ra.score_final, ra.details_json,
               s.name as station_name, s.id as station_id
        FROM bulletins b
        LEFT JOIN risk_assessments ra ON b.assessment_id = ra.id AND ra.owner_id = b.owner_id
        LEFT JOIN stations s ON ra.station_id = s.id
        WHERE b.status = 'ACCEPTED'
          AND b.expires_at > NOW()
          AND b.owner_id = :uid
        ORDER BY b.id DESC LIMIT 50
    ");
    $stmt->execute([':uid' => (int)$user['id']]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['citations'] = !empty($r['citations_json']) ? (json_decode((string)$r['citations_json'], true) ?: []) : [];
    }
    jsonOut(200, $rows);
}

if (preg_match('#^/api/v1/alerts/(\d+)$#', $uri, $matches) && $method === 'GET') {
    $err = $auth->requireRole(['viewer', 'responsible']);
    if ($err) jsonOut($err[0], $err[1]);

    $alertId = (int)$matches[1];
    $user    = $auth->getCurrentUser();
    $pdo     = Database::getConnection();
    $stmt    = $pdo->prepare("
        SELECT b.*,
               ra.risk_level, ra.score_final, ra.details_json,
               s.name as station_name, s.id as station_id
        FROM bulletins b
        LEFT JOIN risk_assessments ra ON b.assessment_id = ra.id AND ra.owner_id = b.owner_id
        LEFT JOIN stations s ON ra.station_id = s.id
        WHERE b.id = :id
          AND b.status = 'ACCEPTED'
          AND b.expires_at > NOW()
          AND b.owner_id = :uid
        LIMIT 1
    ");
    $stmt->execute([':id' => $alertId, ':uid' => (int)$user['id']]);
    $alert = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$alert) {
        jsonOut(404, ['error' => 'alert_not_found', 'message' => 'Alerta não encontrado ou expirado.']);
    }
    $alert['citations'] = !empty($alert['citations_json']) ? (json_decode((string)$alert['citations_json'], true) ?: []) : [];
    jsonOut(200, $alert);
}

if (preg_match('#^/api/v1/alerts/(\d+)$#', $uri, $matches) && $method === 'DELETE') {
    $err = $auth->requireRole(['viewer', 'responsible']);
    if ($err) jsonOut($err[0], $err[1]);
    $data = readJsonInput() ?? $_POST;
    $csrfErr = $auth->requireCsrf(extractCsrfToken($data));
    if ($csrfErr) jsonOut($csrfErr[0], $csrfErr[1]);

    $alertId = (int)$matches[1];
    $user    = $auth->getCurrentUser();
    [$status, $resp] = $bulletinService->deleteAlert($alertId, (int)$user['id']);
    jsonOut($status, $resp);
}

if ($uri === '/api/v1/dashboard/approved-summary' && $method === 'GET') {
    $err = $auth->requireRole(['viewer', 'responsible']);
    if ($err) jsonOut($err[0], $err[1]);

    $user    = $auth->getCurrentUser();
    $ownerId = (int)$user['id'];
    $pdo     = Database::getConnection();

    // Resumo derivado SOMENTE da execução vinculada ao boletim APROVADO do usuário
    // autenticado. Rascunhos (GENERATED) e recusados (apagados) nunca entram aqui.
    $stmt = $pdo->prepare("
        SELECT b.id, b.title, b.created_at, b.expires_at, b.generation_source,
               b.citations_json,
               ra.risk_level, ra.details_json,
               s.name as station_name
        FROM bulletins b
        LEFT JOIN risk_assessments ra ON b.assessment_id = ra.id AND ra.owner_id = b.owner_id
        LEFT JOIN stations s ON ra.station_id = s.id
        WHERE b.status = 'ACCEPTED'
          AND b.owner_id = :uid
        ORDER BY b.id DESC
        LIMIT 1
    ");
    $stmt->execute([':uid' => $ownerId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        jsonOut(200, ['has_approved' => false]);
    }

    $details   = !empty($row['details_json']) ? (json_decode((string)$row['details_json'], true) ?: null) : null;
    $citations = !empty($row['citations_json']) ? (json_decode((string)$row['citations_json'], true) ?: []) : [];
    $overall   = (is_array($details) && !empty($details['overall_state']))
        ? $details['overall_state']
        : ($row['risk_level'] ?? 'INDETERMINATE');

    jsonOut(200, [
        'has_approved'      => true,
        'bulletin_id'       => (int)$row['id'],
        'title'             => $row['title'],
        'overall_state'     => $overall,
        'station_name'      => $row['station_name'],
        'approved_at'       => $row['created_at'],
        'expires_at'        => $row['expires_at'],
        'generation_source' => $row['generation_source'],
        'has_rag_support'   => count($citations) > 0,
        'dimensions'        => is_array($details) ? ($details['dimensions'] ?? null) : null,
    ]);
}

if ($uri === '/api/v1/weather/current' && $method === 'GET') {
    $err = $auth->requireRole(['viewer', 'responsible']);
    if ($err) jsonOut($err[0], $err[1]);

    // Previsão meteorológica REAL (fonte externa verificável), obtida no backend.
    // Totalmente separada dos dados simulados do Painel. Nunca usa IA/RAG nem
    // as leituras do simulador como substituto da previsão.
    $weather = new WeatherService();
    jsonOut(200, $weather->getWeather());
}

if ($uri === '/api/v1/dashboard/overview' && $method === 'GET') {
    $err = $auth->requireRole(['viewer', 'responsible']);
    if ($err) jsonOut($err[0], $err[1]);

    $user       = $auth->getCurrentUser();
    $ownerId    = (int)$user['id'];
    $pdo        = Database::getConnection();
    $now        = new DateTimeImmutable();
    $fiveMinAgo = $now->modify('-5 minutes')->format('Y-m-d H:i:s');

    $stationsQuery = $pdo->prepare("
        SELECT s.id, s.name, s.device_uid, s.sector_id, s.latitude, s.longitude,
               sec.name as sector_name,
               MAX(t.timestamp) as last_telemetry,
               CASE
                   WHEN MAX(t.timestamp) >= :fiveMinAgo THEN 'online'
                   ELSE 'offline'
               END as physical_status
        FROM stations s
        JOIN sectors sec ON s.sector_id = sec.id
        LEFT JOIN telemetry t ON s.id = t.station_id AND t.owner_id = :uid
        GROUP BY s.id, s.name, s.device_uid, s.sector_id, s.latitude, s.longitude, sec.name
    ");
    $stationsQuery->execute([':fiveMinAgo' => $fiveMinAgo, ':uid' => $ownerId]);
    $stations = $stationsQuery->fetchAll(PDO::FETCH_ASSOC);

    $readingsQuery = $pdo->prepare("
        SELECT t1.station_id, t1.sensor_id, t1.measurement, t1.value, t1.unit, t1.quality_effective, t1.quality_state, t1.timestamp, t1.received_at, t1.run_id
        FROM telemetry t1
        INNER JOIN (
            SELECT sensor_id, measurement, MAX(timestamp) as max_ts
            FROM telemetry
            WHERE owner_id = :uid1
            GROUP BY sensor_id, measurement
        ) t2 ON t1.sensor_id = t2.sensor_id AND t1.measurement = t2.measurement AND t1.timestamp = t2.max_ts
        WHERE t1.owner_id = :uid2
    ");
    $readingsQuery->execute([':uid1' => $ownerId, ':uid2' => $ownerId]);
    $latestReadings = $readingsQuery->fetchAll(PDO::FETCH_ASSOC);

    $riskQuery  = $pdo->prepare("SELECT * FROM risk_assessments WHERE owner_id = :uid ORDER BY id DESC LIMIT 1");
    $riskQuery->execute([':uid' => $ownerId]);
    $latestRisk = $riskQuery->fetch(PDO::FETCH_ASSOC);
    if ($latestRisk) {
        $latestRisk['details'] = json_decode($latestRisk['details_json'], true);
        unset($latestRisk['details_json']);
    }

    jsonOut(200, [
        'city'            => ['id' => 'MATAO-SP', 'name' => 'Matão-SP', 'state' => 'SP'],
        'stations'        => $stations,
        'latest_readings' => $latestReadings,
        'latest_risk'     => $latestRisk,
        'server_time'     => $now->format(DateTimeInterface::ATOM)
    ]);
}

if ($uri === '/api/v1/occurrences' && $method === 'GET') {
    $err = $auth->requireRole(['viewer', 'responsible']);
    if ($err) jsonOut($err[0], $err[1]);

    $user = $auth->getCurrentUser();
    $pdo  = Database::getConnection();
    $stmt = $pdo->prepare("
        SELECT o.*, u.username as creator_name, s.name as station_name
        FROM occurrences o
        JOIN users u ON o.created_by = u.id
        JOIN stations s ON o.station_id = s.id
        WHERE o.created_by = :uid
        ORDER BY o.id DESC LIMIT 50
    ");
    $stmt->execute([':uid' => (int)$user['id']]);
    jsonOut(200, $stmt->fetchAll(PDO::FETCH_ASSOC));
}

if ($uri === '/api/v1/audit/latest' && $method === 'GET') {
    $err = $auth->requireRole(['viewer', 'responsible']);
    if ($err) jsonOut($err[0], $err[1]);

    $user = $auth->getCurrentUser();
    $pdo  = Database::getConnection();
    $stmt = $pdo->prepare("SELECT * FROM audit_logs WHERE actor_id = :uid ORDER BY id DESC LIMIT 50");
    $stmt->execute([':uid' => (string)$user['id']]);
    jsonOut(200, $stmt->fetchAll(PDO::FETCH_ASSOC));
}

// 5. Rotas de mutação (usuário autenticado + CSRF obrigatório)
if ($uri === '/api/v1/bulletins/generate' && $method === 'POST') {
    $err = $auth->requireRole(['viewer', 'responsible']);
    if ($err) jsonOut($err[0], $err[1]);
    $data = readJsonInput() ?? $_POST;
    $csrfErr = $auth->requireCsrf(extractCsrfToken($data));
    if ($csrfErr) jsonOut($csrfErr[0], $csrfErr[1]);

    $user         = $auth->getCurrentUser();
    $assessmentId = (int)($data['assessment_id'] ?? 0);
    // A geração exige a avaliação da execução atual: nunca faz fallback para a
    // "última avaliação" do usuário, o que poderia combinar execuções diferentes.
    if ($assessmentId <= 0) {
        jsonOut(400, ['error' => 'assessment_required', 'message' => 'assessment_id da execução atual é obrigatório.']);
    }
    [$status, $resp] = $bulletinService->generate($assessmentId, (int)$user['id']);
    jsonOut($status, $resp);
}

if ($uri === '/api/v1/bulletins/accept' && $method === 'POST') {
    $err = $auth->requireRole(['viewer', 'responsible']);
    if ($err) jsonOut($err[0], $err[1]);
    $data = readJsonInput() ?? $_POST;
    $csrfErr = $auth->requireCsrf(extractCsrfToken($data));
    if ($csrfErr) jsonOut($csrfErr[0], $csrfErr[1]);

    $user            = $auth->getCurrentUser();
    $bulletinId      = (int)($data['bulletin_id'] ?? 0);
    $expectedVersion = (int)($data['expected_version'] ?? 1);
    [$status, $resp] = $bulletinService->accept($bulletinId, (int)$user['id'], $expectedVersion);
    jsonOut($status, $resp);
}

if ($uri === '/api/v1/bulletins/decline' && $method === 'POST') {
    $err = $auth->requireRole(['viewer', 'responsible']);
    if ($err) jsonOut($err[0], $err[1]);
    $data = readJsonInput() ?? $_POST;
    $csrfErr = $auth->requireCsrf(extractCsrfToken($data));
    if ($csrfErr) jsonOut($csrfErr[0], $csrfErr[1]);

    $user       = $auth->getCurrentUser();
    $bulletinId = (int)($data['bulletin_id'] ?? 0);
    [$status, $resp] = $bulletinService->decline($bulletinId, (int)$user['id']);
    jsonOut($status, $resp);
}

if (in_array($uri, ['/api/v1/bulletins/submit', '/api/v1/bulletins/approve', '/api/v1/bulletins/reject', '/api/v1/bulletins/publish'], true) && $method === 'POST') {
    jsonOut(410, ['error' => 'gone', 'message' => 'Fluxo legado removido. Use /api/v1/bulletins/accept ou /api/v1/bulletins/decline.']);
}

if ($uri === '/api/v1/occurrences' && $method === 'POST') {
    $err = $auth->requireRole('responsible');
    if ($err) jsonOut($err[0], $err[1]);
    $data = readJsonInput() ?? $_POST;
    $csrfErr = $auth->requireCsrf(extractCsrfToken($data));
    if ($csrfErr) jsonOut($csrfErr[0], $csrfErr[1]);

    $user         = $auth->getCurrentUser();
    $title        = trim((string)($data['title'] ?? ''));
    $desc         = trim((string)($data['description'] ?? ''));
    $stationId    = trim((string)($data['station_id'] ?? ''));
    $assessmentId = !empty($data['assessment_id']) ? (int)$data['assessment_id'] : null;

    if ($title === '' || $desc === '' || $stationId === '') {
        jsonOut(400, ['error' => 'validation_error', 'message' => 'Campos obrigatórios: title, description, station_id']);
    }

    $pdo = Database::getConnection();
    if ($assessmentId !== null) {
        $chk = $pdo->prepare("SELECT id FROM risk_assessments WHERE id = :aid AND owner_id = :uid LIMIT 1");
        $chk->execute([':aid' => $assessmentId, ':uid' => (int)$user['id']]);
        if (!$chk->fetch(PDO::FETCH_ASSOC)) {
            jsonOut(403, ['error' => 'forbidden', 'message' => 'Avaliação de risco não pertence ao usuário autenticado.']);
        }
    }

    $insert = $pdo->prepare("
        INSERT INTO occurrences (title, description, station_id, assessment_id, created_by)
        VALUES (:title, :desc, :sid, :aid, :uid)
    ");
    $insert->execute([':title' => $title, ':desc' => $desc, ':sid' => $stationId, ':aid' => $assessmentId, ':uid' => (int)$user['id']]);
    $occId = (int)$pdo->lastInsertId();

    \AmbienteSeguro\Services\AuditService::log(
        actorType: 'user', actorId: (string)$user['id'],
        action: 'occurrence_created', entityType: 'occurrence', entityId: (string)$occId,
        before: null, after: ['title' => $title, 'station_id' => $stationId, 'assessment_id' => $assessmentId],
        pdo: $pdo
    );
    jsonOut(201, ['status' => 'created', 'occurrence_id' => $occId]);
}

// 6. Rotas públicas de autenticação ampliada (registro, verificação, reset)
if ($uri === '/api/v1/auth/register' && $method === 'POST') {
    $data      = readJsonInput() ?? $_POST;
    $email     = trim((string)($data['email'] ?? ''));
    $password  = (string)($data['password'] ?? '');
    $csrfToken = extractCsrfToken($data);
    [$status, $resp] = $auth->register($email, $password, $csrfToken);
    jsonOut($status, $resp);
}

if ($uri === '/api/v1/auth/verify-email' && $method === 'GET') {
    $token = trim((string)($_GET['token'] ?? ''));
    if ($token === '') {
        jsonOut(400, ['error' => 'missing_token', 'message' => 'Parâmetro token obrigatório']);
    }
    [$status, $resp] = $auth->verifyEmail($token);
    jsonOut($status, $resp);
}

if ($uri === '/api/v1/auth/request-password-reset' && $method === 'POST') {
    $data  = readJsonInput() ?? $_POST;
    $email = trim((string)($data['email'] ?? ''));
    [$status, $resp] = $auth->requestPasswordReset($email);
    jsonOut($status, $resp);
}

if ($uri === '/api/v1/auth/reset-password' && $method === 'POST') {
    $data        = readJsonInput() ?? $_POST;
    $token       = trim((string)($data['token'] ?? ''));
    $newPassword = (string)($data['new_password'] ?? '');
    $csrfToken   = extractCsrfToken($data);
    [$status, $resp] = $auth->resetPassword($token, $newPassword, $csrfToken);
    jsonOut($status, $resp);
}

// 404
jsonOut(404, ['error' => 'not_found', 'uri' => $uri]);
