<?php
declare(strict_types=1);

/**
 * Fase RAG — Corpus experimental + fluxo completo do simulador (MySQL real).
 *
 * Prova, com execução real:
 *  - importação idempotente do corpus (corpus_chunks.jsonl) preservando metadados;
 *  - a recuperação RAG retorna SOMENTE chunks aprovados do corpus e registra
 *    quais foram usados no boletim;
 *  - o envio do simulador dispara a análise automaticamente (envio -> geração);
 *  - sem provedor de IA configurado, o boletim é marcado como resumo automático
 *    (nunca como geração por IA);
 *  - 10 mm/h aparece como "Moderada" (escala interna do chunk INT-R01-CH001);
 *  - variável sem regra (temperatura/umidade) não recebe classificação inventada;
 *  - entrada sem suporte documental não gera fonte inventada.
 *
 * Usa um banco ISOLADO próprio (`ambiente_seguro_test_rag`) e servidor PHP embutido
 * em porta exclusiva. NUNCA toca banco legado/produção.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../database/CorpusImporter.php';
require_once __DIR__ . '/../src/Services/RAGService.php';

use AmbienteSeguro\Config\Database;
use AmbienteSeguro\Database\CorpusImporter;
use AmbienteSeguro\Services\RAGService;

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

/** Banco de teste ISOLADO do corpus (separado de `ambiente_seguro_test`). */
$dbName = 'ambiente_seguro_test_rag';

echo "====================================================\n";
echo "   TESTES - CORPUS + RAG + FLUXO DO SIMULADOR\n";
echo "   Banco Isolado: {$dbName}\n";
echo "====================================================\n\n";

// ---------------------------------------------------------------------------
// Preparação do banco isolado (schema + migrations + seed + usuários de teste)
// ---------------------------------------------------------------------------
putenv("DB_NAME={$dbName}");
$_ENV['DB_NAME'] = $dbName;
Database::loadEnv();

$serverPdo = Database::getConnection('');
$serverPdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo = Database::getConnection($dbName);

foreach (['schema.sql', 'migrate_v2.sql', 'migrate_v3.sql', 'migrate_v4.sql', 'migrate_v5.sql', 'migrate_v6.sql', 'migrate_v7.sql', 'seed.sql'] as $file) {
    $pdo->exec((string)file_get_contents(__DIR__ . '/../database/' . $file));
}
$pdo->exec("ALTER TABLE `users`
    ADD COLUMN IF NOT EXISTS `email` VARCHAR(254) NOT NULL DEFAULT '' AFTER `username`,
    ADD COLUMN IF NOT EXISTS `email_verified` TINYINT(1) NOT NULL DEFAULT 0 AFTER `email`,
    ADD COLUMN IF NOT EXISTS `email_verification_token` VARCHAR(64) NULL,
    ADD COLUMN IF NOT EXISTS `email_verification_expires` DATETIME NULL,
    ADD COLUMN IF NOT EXISTS `password_reset_token` VARCHAR(64) NULL,
    ADD COLUMN IF NOT EXISTS `password_reset_expires` DATETIME NULL");

clearTestVolatileData($pdo);

$testPassHash = password_hash('TestPass#2026!', PASSWORD_BCRYPT);
$uStmt = $pdo->prepare("INSERT INTO users (username, email, email_verified, password_hash, role, is_active)
    VALUES (:u, :e, 1, :h, :r, 1)");
$uStmt->execute([':u' => 'rag_responsible', ':e' => 'responsible@test.local', ':h' => $testPassHash, ':r' => 'responsible']);
$uStmt->execute([':u' => 'rag_viewer', ':e' => 'viewer@test.local', ':h' => $testPassHash, ':r' => 'viewer']);

$ownerId = (int)$pdo->query("SELECT id FROM users WHERE email = 'viewer@test.local'")->fetchColumn();
$otherId = (int)$pdo->query("SELECT id FROM users WHERE email = 'responsible@test.local'")->fetchColumn();

$corpusPath = __DIR__ . '/../database/corpus_chunks.jsonl';

// ---------------------------------------------------------------------------
// 1. Importação idempotente do corpus preservando metadados
// ---------------------------------------------------------------------------
$importer = new CorpusImporter($pdo);
assertTest('1a. Schema comporta os metadados do corpus (v7 aplicada)', $importer->missingChunkColumns() === []);

$stats1 = $importer->import($corpusPath);
assertTest('1b. Corpus validado e importado (25 chunks, 11 fontes)', $stats1['chunks'] === 25 && $stats1['sources'] === 11,
    'chunks=' . $stats1['chunks'] . ' sources=' . $stats1['sources']);

$stats2 = $importer->import($corpusPath); // reexecução: não cria duplicatas
assertTest('1c. Reimportação é idempotente (sem duplicatas)', $stats2['chunk_rows'] === $stats1['chunk_rows'] && $stats2['source_rows'] === $stats1['source_rows'],
    "rows1={$stats1['chunk_rows']} rows2={$stats2['chunk_rows']}");

$approvedCount = (int)$pdo->query("SELECT COUNT(*) FROM document_chunks WHERE status = 'approved'")->fetchColumn();
$distinctCodes = (int)$pdo->query("SELECT COUNT(DISTINCT chunk_code) FROM document_chunks WHERE status = 'approved'")->fetchColumn();
assertTest('1d. Todos os chunks do corpus estão aprovados e com código único', $approvedCount === 25 && $distinctCodes === 25,
    "approved={$approvedCount} distinct={$distinctCodes}");

// 1e. Metadados com página impressa são preservados (D01-CH001 declara "página impressa 5").
$metaPage = $pdo->query("SELECT dc.printed_page, dc.citation, dc.experimental_status,
        dc.external_rights_status, ds.jurisdiction, ds.source_url
    FROM document_chunks dc LEFT JOIN document_sources ds ON dc.source_id = ds.id
    WHERE dc.chunk_code = 'D01-CH001' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
assertTest('1e. Metadados com página impressa preservados (página, referência, direitos, jurisdição, URL)',
    $metaPage !== false
    && (int)$metaPage['printed_page'] === 5
    && !empty($metaPage['citation'])
    && $metaPage['experimental_status'] === 'owner_approved_experimental'
    && !empty($metaPage['external_rights_status'])
    && !empty($metaPage['jurisdiction'])
    && !empty($metaPage['source_url']),
    json_encode($metaPage));

// 1f. Chunk com "página/seção não aplicável" NÃO inventa página, mas mantém os demais metadados.
$metaNoPage = $pdo->query("SELECT dc.printed_page, dc.section, dc.citation, dc.experimental_status,
        dc.external_rights_status, dc.external_rights_evidence, ds.jurisdiction
    FROM document_chunks dc LEFT JOIN document_sources ds ON dc.source_id = ds.id
    WHERE dc.chunk_code = 'INT-R01-CH001' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
assertTest('1f. Chunk sem página aplicável mantém metadados sem inventar página',
    $metaNoPage !== false
    && $metaNoPage['printed_page'] === null
    && !empty($metaNoPage['section'])
    && !empty($metaNoPage['citation'])
    && $metaNoPage['experimental_status'] === 'owner_approved_experimental'
    && !empty($metaNoPage['external_rights_status'])
    && !empty($metaNoPage['external_rights_evidence'])
    && !empty($metaNoPage['jurisdiction']),
    json_encode($metaNoPage));

$importedCodes = $pdo->query("SELECT chunk_code FROM document_chunks WHERE status = 'approved'")->fetchAll(PDO::FETCH_COLUMN);
$importedSet = array_flip(array_map('strval', $importedCodes));

// ---------------------------------------------------------------------------
// 2. Recuperação RAG: só trechos aprovados do corpus; sem invenção
// ---------------------------------------------------------------------------
$rag = new RAGService($pdo);
$query = 'alerta boletim defesa_civil preparacao chuva precipitacao pluviometro solo umidade';
$hits = $rag->search($query, 5);
assertTest('2a. RAG recupera trechos pertinentes do corpus aprovado', count($hits) > 0, 'hits=' . count($hits));

$onlyCorpus = true;
$allApproved = true;
foreach ($hits as $h) {
    if (!isset($importedSet[(string)($h['chunk_code'] ?? '')])) {
        $onlyCorpus = false;
    }
    if (empty($h['chunk_code']) || empty($h['title'])) {
        $allApproved = false;
    }
}
assertTest('2b. Todo trecho recuperado pertence ao corpus importado (nenhuma fonte inventada)', $onlyCorpus);
assertTest('2c. Trechos recuperados têm código e título rastreáveis', $allApproved);

$noHits = $rag->search('assunto_totalmente_inexistente_zzzqwv', 5);
assertTest('2d. Sem suporte documental, a recuperação é vazia (não inventa fonte)', $noHits === []);

// ---------------------------------------------------------------------------
// 3. Interface: fluxo automático e ausência de termos técnicos/controles removidos
// ---------------------------------------------------------------------------
$appJs = (string)file_get_contents(__DIR__ . '/../public/simulator/app.js');
$simHtml = (string)file_get_contents(__DIR__ . '/../public/simulator/index.html');

assertTest('3a. app.js chama a geração automaticamente após o envio (sem botão extra)',
    str_contains($appJs, 'await generateDraft()'));
assertTest('3b. Estados do simulador: Validando dados / Consultando materiais / Gerando boletim',
    str_contains($simHtml, 'Validando dados') && str_contains($simHtml, 'Consultando materiais') && str_contains($simHtml, 'Gerando boletim'));
$hasTechnical = preg_match('/station_example|rain_mmh|MQTT|broker|sensor_id|measurement_id/i', $simHtml) === 1;
assertTest('3c. Interface visível não expõe termos técnicos internos', !$hasTechnical);
$hasRemovedControls = preg_match('/cen[áa]rio|sequ[êe]ncia de sess[ãa]o/i', $simHtml) === 1;
assertTest('3d. Interface não exibe controles de cenário/sessão removidos', !$hasRemovedControls);

// ---------------------------------------------------------------------------
// 4. Fluxo HTTP de ponta a ponta (envio -> RAG -> geração -> revisão)
// ---------------------------------------------------------------------------
$testPort = 18082;
$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$env = getTestEnv(['DB_NAME' => $dbName]);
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

function buildSensorBatch(string $runId, float $rain): array {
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
        $make('rain',          'SENSOR-RAIN-01',          ['rain_rate_mm_h' => $rain], 1),
        $make('temp_humidity', 'SENSOR-TEMP_HUMIDITY-01', ['temperature_c' => 24.0, 'relative_humidity_pct' => 70.0], 2),
        $make('air_quality',   'SENSOR-AIR_QUALITY-01',   ['pm10_ug_m3' => 40.0, 'pm25_ug_m3' => 20.0, 'o3_ug_m3' => 60.0, 'co_ppm' => 3.0, 'no2_ug_m3' => 60.0, 'so2_ug_m3' => 15.0], 3),
        $make('smoke',         'SENSOR-SMOKE-01',         ['ringelmann_grade' => 1], 4),
        $make('river_level',   'SENSOR-RIVER_LEVEL-01',   ['level_cm' => 80.0], 5),
        $make('soil_moisture', 'SENSOR-SOIL_MOISTURE-01', ['vwc_pct' => 25.0], 6),
        $make('wind',          'SENSOR-WIND-01',          ['wind_speed_m_s' => 4.0, 'wind_direction_deg' => 120.0, 'wind_gust_m_s' => 8.0], 7),
    ];
}

try {
    [$ownerCookie, $ownerCsrf, $loginStatus] = login('viewer@test.local', 'TestPass#2026!');
    assertTest('4a. Login do usuário de teste', $loginStatus === 200, 'status=' . $loginStatus);

    $runId = 'run-' . bin2hex(random_bytes(8));
    [$sSend, $sendResp] = httpReq('POST', '/api/v1/simulator/send', [
        'run_id'    => $runId,
        'envelopes' => buildSensorBatch($runId, 10.0),
    ], ['X-CSRF-Token: ' . $ownerCsrf], $ownerCookie);
    $assessmentId = (int)($sendResp['assessment']['id'] ?? 0);
    assertTest('4b. Envio manual do simulador aceito (201)', $sSend === 201 && $assessmentId > 0,
        'status=' . $sSend . ' err=' . ($sendResp['error'] ?? '-'));

    // O envio dispara automaticamente a análise: a geração ocorre logo após o envio.
    [$sGen, $genResp] = httpReq('POST', '/api/v1/bulletins/generate', ['assessment_id' => $assessmentId], ['X-CSRF-Token: ' . $ownerCsrf], $ownerCookie);
    $bulletin = $genResp['bulletin'] ?? [];
    assertTest('4c. Geração automática do boletim após o envio (201)', $sGen === 201 && !empty($bulletin['id']), 'status=' . $sGen);

    // RAG executado e registrado: citações somente do corpus importado.
    $citations = is_array($bulletin['citations'] ?? null) ? $bulletin['citations'] : [];
    assertTest('4d. Boletim registra os trechos RAG utilizados', count($citations) > 0, 'citations=' . count($citations));
    $allFromCorpus = true;
    foreach ($citations as $c) {
        if (!isset($importedSet[(string)($c['chunk_code'] ?? '')])) {
            $allFromCorpus = false;
        }
    }
    assertTest('4e. Fontes do boletim existem no corpus recuperado (nada inventado)', $allFromCorpus);

    $content = (string)($bulletin['content'] ?? '');
    assertTest('4f. 10 mm/h aparece como "Moderada" pela escala interna de chuva',
        str_contains($content, '10 mm/h') && str_contains($content, 'Moderada'), mb_substr($content, 0, 160));
    assertTest('4g. Variável sem regra (temperatura/umidade) recebe "sem classificação definida"',
        str_contains(mb_strtolower($content, 'UTF-8'), 'sem classificação definida'));
    assertTest('4h. Com suporte documental, o boletim NÃO afirma ausência de fontes',
        !str_contains($content, 'Sem suporte documental aprovado encontrado'));

    // Sem provedor configurado, a origem é resumo automático — nunca "IA".
    assertTest('4i. Sem provedor, a origem é resumo automático (não IA)',
        ($bulletin['source'] ?? '') === 'fallback' && ($bulletin['generated_by_ai'] ?? true) === false,
        'source=' . ($bulletin['source'] ?? '-'));

    $bulletinId = (int)($bulletin['id'] ?? 0);

    // -----------------------------------------------------------------------
    // 5. Aceitar publica alerta só para o autor e atualiza o painel
    // -----------------------------------------------------------------------
    [$sAccept, $acceptResp] = httpReq('POST', '/api/v1/bulletins/accept', ['bulletin_id' => $bulletinId, 'expected_version' => 1], ['X-CSRF-Token: ' . $ownerCsrf], $ownerCookie);
    assertTest('5a. Aceite do boletim pelo autor (200)', $sAccept === 200, 'status=' . $sAccept);

    [, $ownerAlerts] = httpReq('GET', '/api/v1/alerts', null, [], $ownerCookie);
    $ownerHas = is_array($ownerAlerts) && count(array_filter($ownerAlerts, fn($a) => (int)($a['id'] ?? 0) === $bulletinId)) === 1;
    assertTest('5b. Autor vê o próprio alerta na aba Alertas', $ownerHas);

    [$otherCookie] = login('responsible@test.local', 'TestPass#2026!');
    [, $otherAlerts] = httpReq('GET', '/api/v1/alerts', null, [], $otherCookie);
    $otherMatching = is_array($otherAlerts) ? count(array_filter($otherAlerts, fn($a) => (int)($a['id'] ?? 0) === $bulletinId)) : -1;
    assertTest('5c. Outro usuário NÃO vê o alerta (isolamento)', $otherMatching === 0, 'matching=' . $otherMatching);

    [, $summary] = httpReq('GET', '/api/v1/dashboard/approved-summary', null, [], $ownerCookie);
    assertTest('5d. Painel passa a exibir o boletim aprovado', ($summary['has_approved'] ?? false) === true && (int)($summary['bulletin_id'] ?? 0) === $bulletinId);

    $expTs = strtotime((string)($acceptResp['bulletin']['expires_at'] ?? ''));
    $hoursAhead = $expTs ? ($expTs - time()) / 3600 : 0;
    assertTest('5e. Alerta expira ~24h após a criação', $hoursAhead > 23.0 && $hoursAhead <= 24.5, 'expires=' . ($acceptResp['bulletin']['expires_at'] ?? '-'));

    // -----------------------------------------------------------------------
    // 6. Recusar exclui o boletim e os dados da execução, sem alterar o painel
    // -----------------------------------------------------------------------
    $runId2 = 'run-' . bin2hex(random_bytes(8));
    [$sSend2, $sendResp2] = httpReq('POST', '/api/v1/simulator/send', [
        'run_id'    => $runId2,
        'envelopes' => buildSensorBatch($runId2, 2.0),
    ], ['X-CSRF-Token: ' . $ownerCsrf], $ownerCookie);
    $assessmentId2 = (int)($sendResp2['assessment']['id'] ?? 0);
    [$sGen2, $genResp2] = httpReq('POST', '/api/v1/bulletins/generate', ['assessment_id' => $assessmentId2], ['X-CSRF-Token: ' . $ownerCsrf], $ownerCookie);
    $bulletinId2 = (int)($genResp2['bulletin']['id'] ?? 0);
    assertTest('6a. Segunda execução enviada e rascunho gerado', $sSend2 === 201 && $sGen2 === 201 && $bulletinId2 > 0);

    [$sDecline] = httpReq('POST', '/api/v1/bulletins/decline', ['bulletin_id' => $bulletinId2], ['X-CSRF-Token: ' . $ownerCsrf], $ownerCookie);
    assertTest('6b. Recusa do rascunho (200)', $sDecline === 200, 'status=' . $sDecline);

    $chkT = $pdo->prepare("SELECT COUNT(*) FROM telemetry WHERE run_id = :r AND owner_id = :u");
    $chkT->execute([':r' => $runId2, ':u' => $ownerId]);
    $chkA = $pdo->prepare("SELECT COUNT(*) FROM risk_assessments WHERE id = :id");
    $chkA->execute([':id' => $assessmentId2]);
    $chkB = $pdo->prepare("SELECT COUNT(*) FROM bulletins WHERE id = :id");
    $chkB->execute([':id' => $bulletinId2]);
    assertTest('6c. Recusa apaga boletim, avaliação e telemetria da execução',
        (int)$chkT->fetchColumn() === 0 && (int)$chkA->fetchColumn() === 0 && (int)$chkB->fetchColumn() === 0);

    [, $summary2] = httpReq('GET', '/api/v1/dashboard/approved-summary', null, [], $ownerCookie);
    assertTest('6d. Painel permanece com o boletim aprovado anterior (recusa não altera o painel)',
        ($summary2['has_approved'] ?? false) === true && (int)($summary2['bulletin_id'] ?? 0) === $bulletinId);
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
