<?php
declare(strict_types=1);

namespace AmbienteSeguro\Services;

use AmbienteSeguro\Config\Database;
use PDO;
use DateTimeImmutable;
use DateTimeZone;

/**
 * IQAr — Índice de Qualidade do Ar didático v1.0
 *
 * Calcula o IQAr para uma estação de monitoramento conforme a tabela
 * CONAMA/CETESB adaptada para fins didáticos do projeto Ambiente Seguro.
 *
 * Janelas de referência:
 *   PM10, PM2.5, SO2 → média 24 h
 *   O3, CO           → máxima da média móvel de 8 h no dia calendário corrente
 *   NO2              → máxima média horária no dia calendário corrente
 *
 * Cobertura mínima: ≥ 75% das amostras esperadas (1 leitura/min → 1440/24 h)
 *                   E nenhuma lacuna contínua > 15 min.
 */
class IQArService
{
    private PDO $pdo;

    // -------------------------------------------------------------------------
    // Tabela IQAr v1.0
    // Cada faixa: [I_ini, I_fim, C_ini, C_fim]
    // -------------------------------------------------------------------------
    private const TABLE = [
        'pm10' => [
            [0,   40,  0.0,  45.0],
            [41,  80,  45.0, 100.0],
            [81,  120, 100.0,150.0],
            [121, 200, 150.0,250.0],
            [201, 400, 250.0,600.0],
        ],
        'pm25' => [
            [0,   40,  0.0,  15.0],
            [41,  80,  15.0, 50.0],
            [81,  120, 50.0, 75.0],
            [121, 200, 75.0, 125.0],
            [201, 400, 125.0,300.0],
        ],
        'o3' => [
            [0,   40,  0.0,  100.0],
            [41,  80,  100.0,130.0],
            [81,  120, 130.0,160.0],
            [121, 200, 160.0,200.0],
            [201, 400, 200.0,800.0],
        ],
        'co' => [
            [0,   40,  0.0,  9.0],
            [41,  80,  9.0,  11.0],
            [81,  120, 11.0, 13.0],
            [121, 200, 13.0, 15.0],
            [201, 400, 15.0, 50.0],
        ],
        'no2' => [
            [0,   40,  0.0,  200.0],
            [41,  80,  200.0,240.0],
            [81,  120, 240.0,320.0],
            [121, 200, 320.0,1130.0],
            [201, 400, 1130.0,3750.0],
        ],
        'so2' => [
            [0,   40,  0.0,  40.0],
            [41,  80,  40.0, 50.0],
            [81,  120, 50.0, 125.0],
            [121, 200, 125.0,800.0],
            [201, 400, 800.0,2620.0],
        ],
    ];

    // Mapeamento poluente → measurement name na tabela telemetry
    private const MEASUREMENT = [
        'pm10' => 'pm10_ug_m3',
        'pm25' => 'pm25_ug_m3',
        'o3'   => 'o3_ug_m3',
        'co'   => 'co_ppm',
        'no2'  => 'no2_ug_m3',
        'so2'  => 'so2_ug_m3',
        'pts'  => 'pts_ug_m3',
    ];

    // Tipo de janela por poluente
    private const WINDOW_TYPE = [
        'pm10' => '24h_avg',
        'pm25' => '24h_avg',
        'o3'   => '8h_max_moving_avg',
        'co'   => '8h_max_moving_avg',
        'no2'  => '1h_max_hourly_avg',
        'so2'  => '24h_avg',
    ];

    // Mapeamento de faixa de índice → estado
    private const STATE_MAP = [
        [0,   40,  'NORMAL'],
        [41,  80,  'OBSERVATION'],
        [81,  120, 'ATTENTION'],
        [121, 200, 'ALERT'],
        [201, 400, 'CRITICAL'],
    ];

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getConnection();
    }

    // =========================================================================
    // MÉTODO PRINCIPAL
    // =========================================================================

    /**
     * Calcula o IQAr para uma estação.
     *
     * @param int                   $ownerId       ID do proprietário (isolamento de dados)
     * @param string                $stationId     ID da estação
     * @param DateTimeImmutable|null $referenceTime Horário de referência (default: agora)
     * @return array
     */
    public function calculate(
        int $ownerId,
        string $stationId,
        ?DateTimeImmutable $referenceTime = null
    ): array {
        $ref = $referenceTime ?? new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo'));

        $pollutants      = [];
        $missingList     = [];
        $validIndices    = [];

        foreach (self::WINDOW_TYPE as $pollutant => $windowType) {
            $result = $this->calculatePollutant($ownerId, $stationId, $pollutant, $windowType, $ref);
            $pollutants[$pollutant] = $result;

            if ($result['window_status'] !== 'OK') {
                $missingList[] = $pollutant;
            } else {
                $validIndices[] = $result['index'];
            }
        }

        // PTS — separado, não compõe o IQAr
        $pts = $this->calculatePts($ownerId, $stationId, $ref);

        // IQAr geral
        if (empty($validIndices)) {
            // Nenhum poluente com janela completa
            return [
                'state'              => 'INCOMPLETE_DATA',
                'index'              => null,
                'pollutants'         => $pollutants,
                'missing_pollutants' => $missingList,
                'pts'                => $pts,
            ];
        }

        $iqarIndex = max($validIndices);
        $iqarState = $this->indexToState($iqarIndex);

        // Se pelo menos um poluente tem dados mas não todos
        $overallState = !empty($missingList) ? 'INCOMPLETE_DATA' : $iqarState;

        return [
            'state'              => $overallState,
            'index'              => $iqarIndex,
            'pollutants'         => $pollutants,
            'missing_pollutants' => $missingList,
            'pts'                => $pts,
        ];
    }

    // =========================================================================
    // CÁLCULO POR POLUENTE
    // =========================================================================

    private function calculatePollutant(
        int $ownerId,
        string $stationId,
        string $pollutant,
        string $windowType,
        DateTimeImmutable $ref
    ): array {
        $measurement = self::MEASUREMENT[$pollutant];

        switch ($windowType) {
            case '24h_avg':
                return $this->calcWindow24hAvg($ownerId, $stationId, $pollutant, $measurement, $ref);

            case '8h_max_moving_avg':
                return $this->calcWindow8hMaxMovingAvg($ownerId, $stationId, $pollutant, $measurement, $ref);

            case '1h_max_hourly_avg':
                return $this->calcWindowNo2($ownerId, $stationId, $pollutant, $measurement, $ref);

            default:
                return $this->emptyPollutantResult('AGUARDANDO_JANELA');
        }
    }

    // -------------------------------------------------------------------------
    // Janela 24 h — média simples
    // -------------------------------------------------------------------------
    private function calcWindow24hAvg(
        int $ownerId,
        string $stationId,
        string $pollutant,
        string $measurement,
        DateTimeImmutable $ref
    ): array {
        $windowStart = $ref->modify('-24 hours');
        $samples     = $this->fetchSamples($ownerId, $stationId, $measurement, $windowStart, $ref);

        $coverageCheck = $this->checkCoverage($samples, 1440, $ref->getTimestamp() - $windowStart->getTimestamp());
        if (!$coverageCheck['ok']) {
            return $this->emptyPollutantResult('AGUARDANDO_JANELA');
        }

        $values = array_column($samples, 'value');
        $avg    = array_sum($values) / count($values);

        // CO → 1 decimal; outros → inteiro
        $concentration = ($pollutant === 'co')
            ? round($avg, 1)
            : (float)round($avg);

        return $this->buildPollutantResult($pollutant, $concentration, 'OK');
    }

    // -------------------------------------------------------------------------
    // Janela máxima média móvel de 8 h (O3, CO) — no dia calendário corrente
    // -------------------------------------------------------------------------
    private function calcWindow8hMaxMovingAvg(
        int $ownerId,
        string $stationId,
        string $pollutant,
        string $measurement,
        DateTimeImmutable $ref
    ): array {
        // Dia calendário corrente em America/Sao_Paulo
        $tz          = new DateTimeZone('America/Sao_Paulo');
        $dayStart    = new DateTimeImmutable($ref->format('Y-m-d') . ' 00:00:00', $tz);
        $dayEnd      = new DateTimeImmutable($ref->format('Y-m-d') . ' 23:59:59', $tz);
        $effectiveEnd = $ref < $dayEnd ? $ref : $dayEnd;

        $samples = $this->fetchSamples($ownerId, $stationId, $measurement, $dayStart, $effectiveEnd);

        if (empty($samples)) {
            return $this->emptyPollutantResult('AGUARDANDO_JANELA');
        }

        // Verificar cobertura total do dia (exige ≥ 75% das amostras do período já decorrido)
        $elapsedSeconds = $effectiveEnd->getTimestamp() - $dayStart->getTimestamp();
        $expectedSamples = (int)ceil($elapsedSeconds / 60);
        $coverageCheck = $this->checkCoverage($samples, $expectedSamples, $elapsedSeconds);
        if (!$coverageCheck['ok']) {
            return $this->emptyPollutantResult('AGUARDANDO_JANELA');
        }

        // Calcular todas as médias móveis de 8 h e pegar a máxima
        $windowSeconds = 8 * 3600; // 8 h em segundos
        $windowSamples = 480;      // 8 h × 60 leituras/h

        $maxAvg = null;

        // Ordenar por timestamp
        usort($samples, fn($a, $b) => $a['ts'] <=> $b['ts']);

        $n = count($samples);
        for ($i = 0; $i < $n; $i++) {
            // Janela de 8 h terminando na amostra $i
            $windowEnd   = $samples[$i]['ts'];
            $windowStart = $windowEnd - $windowSeconds;

            // Coletar amostras nessa janela de 8 h
            $windowVals = [];
            for ($j = $i; $j >= 0 && $samples[$j]['ts'] >= $windowStart; $j--) {
                $windowVals[] = $samples[$j]['value'];
            }

            // Verificar cobertura da sub-janela de 8 h (75% de 480 = 360)
            if (count($windowVals) < (int)($windowSamples * 0.75)) {
                continue;
            }

            $avg = array_sum($windowVals) / count($windowVals);
            if ($maxAvg === null || $avg > $maxAvg) {
                $maxAvg = $avg;
            }
        }

        if ($maxAvg === null) {
            return $this->emptyPollutantResult('AGUARDANDO_JANELA');
        }

        $concentration = ($pollutant === 'co')
            ? round($maxAvg, 1)
            : (float)round($maxAvg);

        return $this->buildPollutantResult($pollutant, $concentration, 'OK');
    }

    // -------------------------------------------------------------------------
    // NO2 — máxima média horária no dia calendário corrente
    // -------------------------------------------------------------------------
    private function calcWindowNo2(
        int $ownerId,
        string $stationId,
        string $pollutant,
        string $measurement,
        DateTimeImmutable $ref
    ): array {
        $tz          = new DateTimeZone('America/Sao_Paulo');
        $dayStart    = new DateTimeImmutable($ref->format('Y-m-d') . ' 00:00:00', $tz);
        $dayEnd      = new DateTimeImmutable($ref->format('Y-m-d') . ' 23:59:59', $tz);
        $effectiveEnd = $ref < $dayEnd ? $ref : $dayEnd;

        $samples = $this->fetchSamples($ownerId, $stationId, $measurement, $dayStart, $effectiveEnd);

        if (empty($samples)) {
            return $this->emptyPollutantResult('AGUARDANDO_JANELA');
        }

        // Verificar cobertura geral do dia
        $elapsedSeconds = $effectiveEnd->getTimestamp() - $dayStart->getTimestamp();
        $expectedSamples = (int)ceil($elapsedSeconds / 60);
        $coverageCheck = $this->checkCoverage($samples, $expectedSamples, $elapsedSeconds);
        if (!$coverageCheck['ok']) {
            return $this->emptyPollutantResult('AGUARDANDO_JANELA');
        }

        // Calcular médias horárias e pegar a máxima
        // Agrupar amostras por hora do dia
        $hourlyBuckets = [];
        foreach ($samples as $s) {
            $hour = (int)date('G', $s['ts']); // 0-23
            $hourlyBuckets[$hour][] = $s['value'];
        }

        $maxHourlyAvg = null;
        $windowSamplesHour = 60; // 60 leituras por hora

        foreach ($hourlyBuckets as $hour => $vals) {
            // 75% de 60 = 45 amostras mínimas por hora
            if (count($vals) < (int)($windowSamplesHour * 0.75)) {
                continue;
            }
            $avg = array_sum($vals) / count($vals);
            if ($maxHourlyAvg === null || $avg > $maxHourlyAvg) {
                $maxHourlyAvg = $avg;
            }
        }

        if ($maxHourlyAvg === null) {
            return $this->emptyPollutantResult('AGUARDANDO_JANELA');
        }

        $concentration = (float)round($maxHourlyAvg);
        return $this->buildPollutantResult($pollutant, $concentration, 'OK');
    }

    // =========================================================================
    // PTS — separado
    // =========================================================================

    private function calculatePts(int $ownerId, string $stationId, DateTimeImmutable $ref): array
    {
        $windowStart = $ref->modify('-24 hours');
        $samples = $this->fetchSamples($ownerId, $stationId, self::MEASUREMENT['pts'], $windowStart, $ref);

        $concentration = null;
        if (!empty($samples)) {
            $values = array_column($samples, 'value');
            $concentration = (float)round(array_sum($values) / count($values));
        }

        return [
            'concentration' => $concentration,
            'note'          => 'Exibido separadamente, não compõe o IQAr',
        ];
    }

    // =========================================================================
    // HELPERS DE BANCO DE DADOS
    // =========================================================================

    /**
     * Busca amostras VALID de um poluente dentro de um intervalo de tempo.
     * Sempre filtra por owner_id e station_id.
     */
    private function fetchSamples(
        int $ownerId,
        string $stationId,
        string $measurement,
        DateTimeImmutable $from,
        DateTimeImmutable $to
    ): array {
        $stmt = $this->pdo->prepare("
            SELECT
                UNIX_TIMESTAMP(timestamp) AS ts,
                CAST(value AS DECIMAL(18,6)) AS value
            FROM telemetry
            WHERE owner_id    = :owner_id
              AND station_id  = :station_id
              AND measurement = :measurement
              AND quality_state = 'VALID'
              AND timestamp >= :from
              AND timestamp <= :to
            ORDER BY timestamp ASC
        ");

        $stmt->execute([
            ':owner_id'   => $ownerId,
            ':station_id' => $stationId,
            ':measurement'=> $measurement,
            ':from'       => $from->format('Y-m-d H:i:s'),
            ':to'         => $to->format('Y-m-d H:i:s'),
        ]);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(function ($r) {
            return [
                'ts'    => (int)$r['ts'],
                'value' => (float)$r['value'],
            ];
        }, $rows);
    }

    // =========================================================================
    // HELPERS DE COBERTURA
    // =========================================================================

    /**
     * Verifica cobertura mínima das amostras:
     *   1) ≥ 75% das amostras esperadas
     *   2) Nenhuma lacuna contínua > 15 min (900 s)
     */
    private function checkCoverage(array $samples, int $expectedSamples, int $windowSeconds): array
    {
        $count = count($samples);

        if ($expectedSamples <= 0 || $count === 0) {
            return ['ok' => false, 'reason' => 'Sem amostras no período'];
        }

        $minRequired = (int)ceil($expectedSamples * 0.75);
        if ($count < $minRequired) {
            return [
                'ok'     => false,
                'reason' => "Cobertura insuficiente: {$count} de {$expectedSamples} amostras (mín {$minRequired})",
            ];
        }

        // Verificar lacunas > 15 min (900 s)
        $maxGap = 15 * 60; // 900 s
        for ($i = 1, $n = count($samples); $i < $n; $i++) {
            $gap = $samples[$i]['ts'] - $samples[$i - 1]['ts'];
            if ($gap > $maxGap) {
                return [
                    'ok'     => false,
                    'reason' => "Lacuna contínua de {$gap}s detectada (máx permitido: {$maxGap}s)",
                ];
            }
        }

        return ['ok' => true];
    }

    // =========================================================================
    // HELPERS DE ÍNDICE E ESTADO
    // =========================================================================

    /**
     * Interpola linearmente o índice IQAr a partir da concentração.
     */
    private function interpolateIndex(string $pollutant, float $concentration): array
    {
        $table = self::TABLE[$pollutant] ?? [];

        foreach ($table as $band) {
            [$iIni, $iFim, $cIni, $cFim] = $band;

            if ($concentration >= $cIni && $concentration <= $cFim) {
                // Interpolar: I = I_ini + ((I_fim - I_ini) / (C_fim - C_ini)) × (C - C_ini)
                if (($cFim - $cIni) == 0.0) {
                    $index = $iIni;
                } else {
                    $index = $iIni + (($iFim - $iIni) / ($cFim - $cIni)) * ($concentration - $cIni);
                }
                return [
                    'index' => (int)round($index),
                    'above' => false,
                ];
            }
        }

        // Acima do limite superior da tabela → N5 com flag
        $lastBand = end($table);
        return [
            'index' => 400, // teto N5
            'above' => true,
        ];
    }

    /**
     * Mapeia um índice para o estado textual.
     */
    private function indexToState(int $index): string
    {
        foreach (self::STATE_MAP as [$min, $max, $state]) {
            if ($index >= $min && $index <= $max) {
                return $state;
            }
        }
        return 'CRITICAL'; // acima de 400 → CRITICAL
    }

    // =========================================================================
    // HELPERS DE RESULTADO
    // =========================================================================

    private function emptyPollutantResult(string $windowStatus): array
    {
        return [
            'concentration' => null,
            'index'         => null,
            'state'         => $windowStatus,
            'window_status' => $windowStatus,
        ];
    }

    private function buildPollutantResult(
        string $pollutant,
        float $concentration,
        string $windowStatus
    ): array {
        $interp = $this->interpolateIndex($pollutant, $concentration);
        $index  = $interp['index'];
        $state  = $this->indexToState($index);

        if ($interp['above']) {
            $state .= '|ABOVE_IQAR_TABLE';
        }

        return [
            'concentration' => $concentration,
            'index'         => $index,
            'state'         => $state,
            'window_status' => $windowStatus,
        ];
    }
}
