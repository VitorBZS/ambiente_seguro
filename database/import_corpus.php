<?php
declare(strict_types=1);

/**
 * CLI de importação do corpus experimental (RAG) — Ambiente Seguro
 *
 * Uso (desenvolvimento):
 *   $env:DB_NAME = "ambiente_seguro_dev_v2"
 *   D:\XAMPP\php\php.exe database/import_corpus.php
 *   D:\XAMPP\php\php.exe database/import_corpus.php --validate-only
 *   D:\XAMPP\php\php.exe database/import_corpus.php caminho/para/corpus.jsonl
 *
 * Segurança:
 *  - Exige DB_NAME explícito (não usa fallback silencioso para o banco legado).
 *  - Valida TODAS as linhas do JSONL antes de gravar (transação única).
 *  - Idempotente: reexecutar não cria duplicatas (chaves únicas + upsert).
 *  - Não apaga nem substitui dados existentes (sem DROP/TRUNCATE).
 *  - Nunca imprime conteúdo de chunks nem segredos.
 */

require_once __DIR__ . '/../src/Config/Database.php';
require_once __DIR__ . '/CorpusImporter.php';

use AmbienteSeguro\Config\Database;
use AmbienteSeguro\Database\CorpusImporter;

Database::loadEnv();

$defaultCorpus = __DIR__ . '/corpus_chunks.jsonl';
$args          = $argv ?? [];
$validateOnly  = in_array('--validate-only', $args, true);
$path          = $defaultCorpus;
foreach (array_slice($args, 1) as $arg) {
    if ($arg === '--validate-only' || str_starts_with($arg, '--')) {
        continue;
    }
    $path = $arg;
    break;
}

echo "=== Ambiente Seguro — Importação do corpus (RAG) ===\n";
echo "Corpus: {$path}\n";
echo 'Modo: ' . ($validateOnly ? "somente validação\n" : "importação\n");

try {
    if ($validateOnly) {
        // Validação sem banco: apenas lê e checa o JSONL.
        $importer = new CorpusImporter(new PDO('sqlite::memory:'));
        $chunks   = $importer->loadAndValidate($path);
        $sources  = [];
        foreach ($chunks as $c) {
            $sources[(string)$c['source_id']] = true;
        }
        echo '[OK] ' . count($chunks) . " chunks válidos, " . count($sources) . " fontes distintas.\n";
        echo "=== Validação concluída (nada foi gravado). ===\n";
        exit(0);
    }

    $dbName = trim((string)(getenv('DB_NAME') ?: ''));
    if ($dbName === '') {
        fwrite(STDERR, "[ABORTADO] DB_NAME não definido no ambiente/.env.\n");
        fwrite(STDERR, "Defina explicitamente o banco de destino antes de importar, por exemplo:\n");
        fwrite(STDERR, "  \$env:DB_NAME = \"ambiente_seguro_dev_v2\"\n");
        fwrite(STDERR, "  D:\\XAMPP\\php\\php.exe database/import_corpus.php\n");
        fwrite(STDERR, "Nunca aponte DB_NAME para o banco legado \"ambiente_seguro\".\n");
        exit(1);
    }
    if (!preg_match('/^[A-Za-z0-9_]+$/', $dbName)) {
        fwrite(STDERR, "[ABORTADO] DB_NAME inválido (use apenas letras, números e _).\n");
        exit(1);
    }

    echo "Banco alvo: `{$dbName}`\n";

    $pdo      = Database::getConnection($dbName);
    $importer = new CorpusImporter($pdo);

    $missing = $importer->missingChunkColumns();
    if ($missing !== []) {
        fwrite(STDERR, "[ABORTADO] Schema desatualizado. Colunas ausentes em document_chunks: " . implode(', ', $missing) . "\n");
        fwrite(STDERR, "Rode as migrations primeiro:\n  \$env:DB_NAME = \"{$dbName}\"\n  D:\\XAMPP\\php\\php.exe database/migrate.php\n");
        exit(1);
    }

    $stats = $importer->import($path);

    echo "[OK] Chunks no corpus: {$stats['chunks']}\n";
    echo "[OK] Fontes no corpus: {$stats['sources']}\n";
    echo "[OK] Total de linhas em document_chunks: {$stats['chunk_rows']}\n";
    echo "[OK] Total de linhas em document_sources: {$stats['source_rows']}\n";
    echo "=== Importação concluída. Reexecutar é seguro (sem duplicatas). ===\n";
} catch (Throwable $e) {
    fwrite(STDERR, "[ERRO] " . $e->getMessage() . "\n");
    exit(1);
}
