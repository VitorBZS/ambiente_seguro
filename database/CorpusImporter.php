<?php
declare(strict_types=1);

namespace AmbienteSeguro\Database;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Importador idempotente do corpus experimental (corpus_chunks.jsonl) para as
 * tabelas `document_sources` e `document_chunks` do RAG.
 *
 * Garantias:
 *  - Valida cada linha (JSON válido, campos obrigatórios, IDs únicos) ANTES de gravar.
 *  - Executa em transação única: nada é gravado se houver qualquer linha inválida.
 *  - Reexecutável: usa chaves únicas (`document_sources.id`, `document_chunks.chunk_code`)
 *    com ON DUPLICATE KEY UPDATE, portanto NÃO cria duplicatas ao rodar novamente.
 *  - Preserva todos os metadados do corpus (chunk_id, source_id, título, instituição,
 *    jurisdição, referência, URL, estado experimental, direitos externos, etc.).
 *  - Os chunks são gravados com status 'approved' (o responsável aprovou o corpus para
 *    uso experimental) e a fonte correspondente também como 'approved'. O estado
 *    experimental original é preservado em `document_chunks.experimental_status`.
 *
 * Somente MySQL/MariaDB (usa ON DUPLICATE KEY UPDATE e índices únicos do schema real).
 */
final class CorpusImporter
{
    private const REQUIRED_FIELDS = ['chunk_id', 'source_id', 'title', 'organization', 'section_or_page', 'content'];

    /** Colunas exigidas em document_chunks (garantidas pela migration v7). */
    public const REQUIRED_CHUNK_COLUMNS = [
        'chunk_code', 'source_id', 'title', 'section', 'printed_page', 'content',
        'citation', 'topics_json', 'status',
        'retrieved_at', 'content_basis', 'experimental_status',
        'external_rights_status', 'external_rights_evidence',
    ];

    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Verifica se o schema já comporta os metadados do corpus.
     * Retorna a lista de colunas ausentes em document_chunks.
     *
     * @return string[]
     */
    public function missingChunkColumns(): array
    {
        $stmt = $this->pdo->query("
            SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'document_chunks'
        ");
        $existing = $stmt ? array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)) : [];
        return array_values(array_diff(self::REQUIRED_CHUNK_COLUMNS, $existing));
    }

    /**
     * Lê e valida o arquivo JSONL. Lança RuntimeException se qualquer linha for inválida.
     *
     * @return array<int, array<string, mixed>>
     */
    public function loadAndValidate(string $path): array
    {
        if (!is_file($path)) {
            throw new RuntimeException("Arquivo de corpus não encontrado: {$path}");
        }
        $raw = file_get_contents($path);
        if ($raw === false || trim($raw) === '') {
            throw new RuntimeException("Arquivo de corpus vazio ou ilegível: {$path}");
        }

        $lines  = preg_split('/\r\n|\n|\r/', $raw) ?: [];
        $chunks = [];
        $seen   = [];
        $errors = [];
        $n      = 0;

        foreach ($lines as $line) {
            $n++;
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            $decoded = json_decode($trimmed, true);
            if (!is_array($decoded) || array_is_list($decoded)) {
                $errors[] = "Linha {$n}: JSON inválido ou não é um objeto.";
                continue;
            }
            $missing = [];
            foreach (self::REQUIRED_FIELDS as $field) {
                if (!isset($decoded[$field]) || $decoded[$field] === '') {
                    $missing[] = $field;
                }
            }
            if ($missing !== []) {
                $cid = isset($decoded['chunk_id']) ? (string)$decoded['chunk_id'] : '?';
                $errors[] = "Linha {$n} ({$cid}): campos obrigatórios ausentes: " . implode(', ', $missing);
                continue;
            }
            $cid = (string)$decoded['chunk_id'];
            if (isset($seen[$cid])) {
                $errors[] = "Linha {$n}: chunk_id duplicado: {$cid}";
                continue;
            }
            $seen[$cid] = true;

            // Limites do schema: título 200, section 255 (após v7). Não truncar em silêncio.
            if (mb_strlen((string)$decoded['title']) > 200) {
                $errors[] = "Linha {$n} ({$cid}): título excede 200 caracteres.";
            }
            if (mb_strlen((string)$decoded['section_or_page']) > 255) {
                $errors[] = "Linha {$n} ({$cid}): section_or_page excede 255 caracteres.";
            }
            if (!empty($decoded['source_id']) && mb_strlen((string)$decoded['source_id']) > 32) {
                $errors[] = "Linha {$n} ({$cid}): source_id excede 32 caracteres.";
            }

            $chunks[] = $decoded;
        }

        if ($errors !== []) {
            throw new RuntimeException("Corpus inválido:\n - " . implode("\n - ", $errors));
        }
        if ($chunks === []) {
            throw new RuntimeException('O corpus não contém nenhum chunk válido.');
        }

        return $chunks;
    }

    /**
     * Importa (ou reimporta) o corpus. Retorna estatísticas.
     *
     * @return array{chunks:int, sources:int, chunk_rows:int, source_rows:int}
     */
    public function import(string $path): array
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            throw new RuntimeException('A importação do corpus requer MySQL/MariaDB (schema real do RAG).');
        }

        $missing = $this->missingChunkColumns();
        if ($missing !== []) {
            throw new RuntimeException(
                'Schema desatualizado: execute as migrations antes de importar. Colunas ausentes em document_chunks: '
                . implode(', ', $missing) . '. Rode: php database/migrate.php'
            );
        }

        $chunks = $this->loadAndValidate($path);

        // Uma fonte por source_id (metadados de fonte são os mesmos no corpus).
        $sources = [];
        foreach ($chunks as $c) {
            $sid = (string)$c['source_id'];
            if (!isset($sources[$sid])) {
                $sources[$sid] = $c;
            }
        }

        $this->pdo->beginTransaction();
        try {
            $srcStmt = $this->pdo->prepare("
                INSERT INTO document_sources (id, title, issuer, jurisdiction, source_url, license_or_usage_terms, status)
                VALUES (:id, :title, :issuer, :jurisdiction, :url, :license, 'approved')
                ON DUPLICATE KEY UPDATE
                    title = VALUES(title),
                    issuer = VALUES(issuer),
                    jurisdiction = VALUES(jurisdiction),
                    source_url = VALUES(source_url),
                    license_or_usage_terms = VALUES(license_or_usage_terms),
                    status = 'approved'
            ");

            foreach ($sources as $sid => $c) {
                $srcStmt->execute([
                    ':id'         => $sid,
                    ':title'      => (string)$c['title'],
                    ':issuer'     => (string)$c['organization'],
                    ':jurisdiction' => (string)($c['jurisdiction'] ?? ''),
                    ':url'        => (string)($c['source_url'] ?? ''),
                    ':license'    => $this->encodeRights($c),
                ]);
            }

            $chunkStmt = $this->pdo->prepare("
                INSERT INTO document_chunks
                    (chunk_code, source_id, title, section, printed_page, content, citation, topics_json, status,
                     retrieved_at, content_basis, experimental_status, external_rights_status, external_rights_evidence)
                VALUES
                    (:code, :sid, :title, :section, :page, :content, :citation, :topics, 'approved',
                     :retrieved, :basis, :exp_status, :er_status, :er_evidence)
                ON DUPLICATE KEY UPDATE
                    source_id = VALUES(source_id),
                    title = VALUES(title),
                    section = VALUES(section),
                    printed_page = VALUES(printed_page),
                    content = VALUES(content),
                    citation = VALUES(citation),
                    topics_json = VALUES(topics_json),
                    status = 'approved',
                    retrieved_at = VALUES(retrieved_at),
                    content_basis = VALUES(content_basis),
                    experimental_status = VALUES(experimental_status),
                    external_rights_status = VALUES(external_rights_status),
                    external_rights_evidence = VALUES(external_rights_evidence)
            ");

            foreach ($chunks as $c) {
                $sectionOrPage = (string)$c['section_or_page'];
                $chunkStmt->execute([
                    ':code'        => (string)$c['chunk_id'],
                    ':sid'         => (string)$c['source_id'],
                    ':title'       => (string)$c['title'],
                    ':section'     => $sectionOrPage,
                    ':page'        => $this->extractPrintedPage($sectionOrPage),
                    ':content'     => (string)$c['content'],
                    ':citation'    => isset($c['reference']) ? (string)$c['reference'] : null,
                    ':topics'      => json_encode($c['topics'] ?? [], JSON_UNESCAPED_UNICODE),
                    ':retrieved'   => isset($c['retrieved_at']) ? (string)$c['retrieved_at'] : null,
                    ':basis'       => isset($c['content_basis']) ? (string)$c['content_basis'] : null,
                    ':exp_status'  => isset($c['experimental_status']) ? (string)$c['experimental_status'] : null,
                    ':er_status'   => isset($c['external_rights_status']) ? (string)$c['external_rights_status'] : null,
                    ':er_evidence' => $this->encodeEvidence($c['external_rights_evidence'] ?? null),
                ]);
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'chunks'       => count($chunks),
            'sources'      => count($sources),
            'chunk_rows'   => (int)$this->pdo->query('SELECT COUNT(*) FROM document_chunks')->fetchColumn(),
            'source_rows'  => (int)$this->pdo->query('SELECT COUNT(*) FROM document_sources')->fetchColumn(),
        ];
    }

    /** Extrai "página impressa N" de section_or_page; null quando não aplicável. */
    private function extractPrintedPage(string $sectionOrPage): ?int
    {
        if (preg_match('/p[áa]gina\s+impressa\s+(\d+)/iu', $sectionOrPage, $m) === 1) {
            return (int)$m[1];
        }
        return null;
    }

    /** Serializa o bloco de direitos externos (status + evidência) da fonte. */
    private function encodeRights(array $chunk): string
    {
        return (string)json_encode([
            'external_rights_status'   => $chunk['external_rights_status'] ?? null,
            'external_rights_evidence' => $chunk['external_rights_evidence'] ?? null,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Evidência pode ser string ou objeto no corpus — normaliza para texto/JSON. */
    private function encodeEvidence(mixed $evidence): ?string
    {
        if ($evidence === null) {
            return null;
        }
        if (is_string($evidence)) {
            return $evidence;
        }
        return (string)json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
