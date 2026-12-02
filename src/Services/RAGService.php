<?php
declare(strict_types=1);

namespace AmbienteSeguro\Services;

use AmbienteSeguro\Config\Database;
use PDO;

class RAGService {
    private PDO $pdo;
    private float $minScore;

    private const STOPWORDS = [
        'de', 'da', 'do', 'das', 'dos', 'em', 'na', 'no', 'nas', 'nos',
        'para', 'por', 'com', 'sem', 'uma', 'uns', 'umas', 'que', 'como',
        'sobre', 'entre', 'para', 'esta', 'este', 'esse', 'essa', 'isso',
    ];

    public function __construct(?PDO $pdo = null, ?float $minScore = null) {
        $this->pdo = $pdo ?? Database::getConnection();
        $envMin = getenv('RAG_MIN_SCORE');
        $this->minScore = $minScore ?? ($envMin !== false && is_numeric($envMin) ? (float)$envMin : 0.15);
    }

    /**
     * Busca somente chunks aprovados com rastreabilidade completa e relevância mínima.
     * Chunks com status draft_for_human_review, pending ou excluded nunca são retornados.
     *
     * @param string $query Termos de busca derivados dos dados da execução
     * @param int    $limit Máximo de trechos
     * @return array
     */
    public function search(string $query, int $limit = 5): array {
        $query = trim($query);
        if ($query === '' || $limit <= 0) {
            return [];
        }

        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return $this->searchSqlite($query, $limit);
        }

        $stmt = $this->pdo->prepare("
            SELECT dc.id,
                   dc.chunk_code,
                   dc.source_id,
                   dc.title,
                   COALESCE(ds.issuer, '') AS issuer,
                   dc.section,
                   dc.printed_page,
                   dc.content,
                   COALESCE(ds.source_url, '') AS source_url,
                   COALESCE(ds.jurisdiction, '') AS jurisdiction,
                   COALESCE(ds.version, '') AS version,
                   dc.citation,
                   MATCH(dc.title, dc.section, dc.content) AGAINST(:q1 IN NATURAL LANGUAGE MODE) AS score
            FROM document_chunks dc
            LEFT JOIN document_sources ds ON dc.source_id = ds.id
            WHERE dc.status = 'approved'
              AND (dc.source_id IS NULL OR ds.status = 'approved')
              AND MATCH(dc.title, dc.section, dc.content) AGAINST(:q2 IN NATURAL LANGUAGE MODE)
            HAVING score >= :min_score
            ORDER BY score DESC
            LIMIT :lim
        ");

        $stmt->bindValue(':q1', $query, PDO::PARAM_STR);
        $stmt->bindValue(':q2', $query, PDO::PARAM_STR);
        $stmt->bindValue(':min_score', $this->minScore);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Busca lexical em SQLite para testes: exige correspondência real de termos
     * e respeita status='approved' e minScore (sem retornar linhas arbitrárias).
     */
    private function searchSqlite(string $query, int $limit): array {
        $tokens = $this->tokenize($query);
        if (empty($tokens)) {
            return [];
        }

        $stmt = $this->pdo->query("
            SELECT dc.id,
                   dc.chunk_code,
                   dc.source_id,
                   dc.title,
                   COALESCE(ds.issuer, '') AS issuer,
                   dc.section,
                   dc.printed_page,
                   dc.content,
                   COALESCE(ds.source_url, '') AS source_url,
                   COALESCE(ds.jurisdiction, '') AS jurisdiction,
                   COALESCE(ds.version, '') AS version,
                   dc.citation
            FROM document_chunks dc
            LEFT JOIN document_sources ds ON dc.source_id = ds.id
            WHERE dc.status = 'approved'
              AND (dc.source_id IS NULL OR ds.status = 'approved')
        ");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $scored = [];
        $totalTokens = count($tokens);
        foreach ($rows as $row) {
            $haystack = $this->normalizeText(
                ($row['title'] ?? '') . ' ' . ($row['section'] ?? '') . ' ' . ($row['content'] ?? '')
            );
            $hits = 0;
            foreach ($tokens as $tok) {
                if (mb_strpos($haystack, $tok, 0, 'UTF-8') !== false) {
                    $hits++;
                }
            }
            if ($hits === 0) {
                continue;
            }
            $score = $hits / $totalTokens;
            if ($score >= $this->minScore) {
                $row['score'] = round($score, 4);
                $scored[] = $row;
            }
        }

        usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);
        return array_slice($scored, 0, $limit);
    }

    private function normalizeText(string $text): string {
        $lower = mb_strtolower($text, 'UTF-8');
        $map = [
            'á'=>'a','à'=>'a','ã'=>'a','â'=>'a','ä'=>'a',
            'é'=>'e','è'=>'e','ê'=>'e','ë'=>'e',
            'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i',
            'ó'=>'o','ò'=>'o','õ'=>'o','ô'=>'o','ö'=>'o',
            'ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u',
            'ç'=>'c',
        ];
        return strtr($lower, $map);
    }

    private function tokenize(string $text): array {
        $lower = $this->normalizeText($text);
        $parts = preg_split('/[^\p{L}\p{N}_]+/u', $lower, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $tokens = [];
        foreach ($parts as $p) {
            if (mb_strlen($p, 'UTF-8') < 3) {
                continue;
            }
            if (in_array($p, self::STOPWORDS, true)) {
                continue;
            }
            $tokens[$p] = true;
        }
        return array_keys($tokens);
    }
}
