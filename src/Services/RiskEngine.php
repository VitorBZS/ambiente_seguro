<?php
declare(strict_types=1);

namespace AmbienteSeguro\Services;

use AmbienteSeguro\Config\Database;
use PDO;
use DateTimeImmutable;

require_once __DIR__ . '/IQArService.php';

/**
 * RiskEngine v1.0
 *
 * Motor de risco baseado em estados discretos (sem score numérico).
 * Estados: NORMAL < OBSERVATION < ATTENTION < ALERT < CRITICAL < INDETERMINATE
 * O estado geral é o maior estado individual ativo entre as dimensões essenciais.
 */
class RiskEngine {
    private PDO $pdo;

    // Ordem dos estados para comparação (maior índice = mais grave)
    private const STATE_ORDER = [
        'NORMAL'        => 0,
        'OBSERVATION'   => 1,
        'ATTENTION'     => 2,
        'ALERT'         => 3,
        'CRITICAL'      => 4,
        'INDETERMINATE' => 5,
    ];

    // Dimensões essenciais: se qualquer uma retornar INDETERMINATE,
    // o estado geral será INDETERMINATE.
    private const ESSENTIAL_DIMENSIONS = ['rain', 'river', 'soil'];

    // Stale threshold: 180 segundos
    private const STALE_SECONDS = 180;

    // Janela de 10 minutos em segundos
    private const TEN_MIN_SECONDS = 600;

    public function __construct(?PDO $pdo = null) {
        $this->pdo = $pdo ?? Database::getConnection();
    }

    /**
     * Avalia o risco para uma estação.
     *
     * @param string              $stationId
     * @param int                 $ownerId
     * @param DateTimeImmutable|null $referenceTime
     * @return array
     */
    public function evaluate(string $stationId, int $ownerId = 0, ?DateTimeImmutable $referenceTime = null, ?string $runId = null): array {
        if ($ownerId <= 0) {
            throw new \InvalidArgumentException('owner_id válido (> 0) é obrigatório para avaliação de risco.');
        }
        $refTime    = $referenceTime ?? new DateTimeImmutable();
        $refTimeStr = $refTime->format('Y-m-d H:i:s');

        // Busca bankfull_level_cm da estação
        $bankfull = $this->getBankfullLevel($stationId);

        // Avalia cada dimensão (usando horário observado e run_id quando informado)
        $dimRain         = $this->evaluateRain($stationId, $ownerId, $refTime, $runId);
        $dimRiver        = $this->evaluateRiver($stationId, $ownerId, $refTime, $bankfull, $runId);
        $dimSoil         = $this->evaluateSoil($stationId, $ownerId, $refTime, $runId);
        $dimWind         = $this->evaluateWind($stationId, $ownerId, $refTime, $runId);
        $dimSmoke        = $this->evaluateSmoke($stationId, $ownerId, $refTime, $runId);
        $dimAirQuality   = $this->evaluateAirQuality($stationId, $ownerId, $refTime);
        $dimTempHumidity = $this->evaluateTempHumidity($stationId, $ownerId, $refTime, $runId);

        $dimensions = [
            'rain'          => $dimRain,
            'river'         => $dimRiver,
            'soil'          => $dimSoil,
            'wind'          => $dimWind,
            'smoke'         => $dimSmoke,
            'air_quality'   => $dimAirQuality,
            'temp_humidity' => $dimTempHumidity,
        ];

        // Verificar dimensões essenciais — se qualquer uma INDETERMINATE, retorna INDETERMINATE
        $overallState   = 'NORMAL';
        $hasIndeterminate = false;
        foreach (self::ESSENTIAL_DIMENSIONS as $dim) {
            if (($dimensions[$dim]['state'] ?? 'INDETERMINATE') === 'INDETERMINATE') {
                $hasIndeterminate = true;
                break;
            }
        }

        if ($hasIndeterminate) {
            $overallState = 'INDETERMINATE';
        } else {
            // Estado geral = maior estado entre todas as dimensões (air_quality não entra se INDETERMINATE)
            $participatingDims = ['rain', 'river', 'soil', 'wind', 'smoke', 'air_quality'];
            foreach ($participatingDims as $dim) {
                $dimState = $dimensions[$dim]['state'] ?? 'NORMAL';
                if ($dimState !== 'INDETERMINATE') {
                    $overallState = $this->maxState($overallState, $dimState);
                }
            }

            // Aplica interações (Alternativa A APROVADA) — sem cascata, cada interação aplica-se no máximo uma vez
            $riverElevation = $this->getRiverElevation10Min($stationId, $ownerId, $refTime);
            [$overallState, $interactionsApplied] = $this->applyInteractions(
                $overallState,
                $dimRain,
                $dimRiver,
                $dimSoil,
                $riverElevation
            );
        }

        $result = [
            'station_id'           => $stationId,
            'owner_id'             => $ownerId,
            'run_id'               => $runId,
            'overall_state'        => $overallState,
            'is_demo_threshold'    => true,
            'dimensions'           => $dimensions,
            'interactions_applied' => $interactionsApplied ?? [],
            'reference_time'       => $refTimeStr,
        ];

        $result['id'] = $this->persistAssessment($result, $ownerId, $runId);
        return $result;
    }

    // =========================================================================
    // DIMENSÕES
    // =========================================================================

    /**
     * Dimensão: Chuva (rain_rate_mm_h)
     * Classificação por taxa instantânea em mm/h.
     */
    private function evaluateRain(string $stationId, int $ownerId, DateTimeImmutable $refTime, ?string $runId = null): array {
        $row = $this->fetchLatestSample($stationId, $ownerId, 'rain_rate_mm_h', $refTime, $runId);

        if ($row === null) {
            return [
                'state' => 'INDETERMINATE', 'category' => null, 'rate_mm_h' => null,
                'accumulated_1h_mm' => null, 'accumulated_6h_mm' => null, 'accumulated_24h_mm' => null,
                'accumulated_status' => 'insufficient_coverage', 'stale' => true
            ];
        }

        $stale = $this->isStale($row, $refTime);
        if ($stale) {
            return [
                'state' => 'INDETERMINATE', 'category' => null, 'rate_mm_h' => null,
                'accumulated_1h_mm' => null, 'accumulated_6h_mm' => null, 'accumulated_24h_mm' => null,
                'accumulated_status' => 'stale_observation', 'stale' => true
            ];
        }

        $rate = (float)$row['value'];

        // Aplica regra de redução (5 medições consecutivas abaixo do limiar)
        $effectiveState = $this->applyReductionRule($stationId, $ownerId, 'rain_rate_mm_h', $rate, $refTime, 'rain');

        [$category, $rawState] = $this->classifyRainRate($rate);

        $finalState = $this->maxState($rawState, $effectiveState);

        return [
            'state'              => $finalState,
            'category'           => $category,
            'rate_mm_h'          => $rate,
            'observed_at'        => $row['timestamp'] ?? null,
            'accumulated_1h_mm'  => null,
            'accumulated_6h_mm'  => null,
            'accumulated_24h_mm' => null,
            'accumulated_status' => 'not_computed_intensity_only',
            'is_demo_threshold'  => true,
            'stale'              => false,
        ];
    }

    /**
     * Classifica a taxa de chuva (mm/h) em categoria de intensidade e estado interno.
     *
     * A categoria segue a escala interna experimental registrada no chunk
     * `INT-R01-CH001` do corpus aprovado (mm/h, em 11 faixas):
     *   < 0,5        → Sem chuva
     *   0,5 – < 1    → Garoa
     *   1   – < 1,5  → Muito fraca
     *   1,5 – < 3    → Fraca
     *   3   – < 6    → Moderada fraca
     *   6   – < 12   → Moderada
     *   12  – < 25   → Moderada forte
     *   25  – < 50   → Forte
     *   50  – < 100  → Muito forte
     *   100 – < 200  → Muitíssimo forte
     *   ≥ 200        → Extrema
     *
     * Assim, 10 mm/h é classificado como "Moderada". Esta é uma classificação
     * interna e experimental, NÃO uma regra oficial da Defesa Civil.
     *
     * A categoria de intensidade da chuva é independente da classificação geral do
     * alerta: o estado retornado aqui é apenas o estado interno desta dimensão, que
     * participa do estado geral sem, sozinho, determiná-lo.
     *
     * @return array [category, state]
     */
    private function classifyRainRate(float $rate): array {
        if ($rate < 0.5)   return ['Sem chuva',        'NORMAL'];
        if ($rate < 1.0)   return ['Garoa',            'OBSERVATION'];
        if ($rate < 1.5)   return ['Muito fraca',      'OBSERVATION'];
        if ($rate < 3.0)   return ['Fraca',            'OBSERVATION'];
        if ($rate < 6.0)   return ['Moderada fraca',   'ATTENTION'];
        if ($rate < 12.0)  return ['Moderada',         'ATTENTION'];
        if ($rate < 25.0)  return ['Moderada forte',   'ALERT'];
        if ($rate < 50.0)  return ['Forte',            'ALERT'];
        if ($rate < 100.0) return ['Muito forte',      'CRITICAL'];
        if ($rate < 200.0) return ['Muitíssimo forte', 'CRITICAL'];
        return ['Extrema', 'CRITICAL'];
    }

    /**
     * Dimensão: Nível do rio (level_cm)
     * level_pct = level_cm / bankfull_level_cm × 100
     */
    private function evaluateRiver(string $stationId, int $ownerId, DateTimeImmutable $refTime, ?int $bankfull, ?string $runId = null): array {
        if ($bankfull === null || $bankfull <= 0) {
            return ['state' => 'INDETERMINATE', 'level_cm' => null, 'level_pct' => null, 'bankfull_cm' => null, 'stale' => true, 'reason' => 'bankfull_unavailable'];
        }

        $row = $this->fetchLatestSample($stationId, $ownerId, 'level_cm', $refTime, $runId);

        if ($row === null) {
            return ['state' => 'INDETERMINATE', 'level_cm' => null, 'level_pct' => null, 'bankfull_cm' => $bankfull, 'stale' => true];
        }

        $stale = $this->isStale($row, $refTime);
        if ($stale) {
            return ['state' => 'INDETERMINATE', 'level_cm' => null, 'level_pct' => null, 'bankfull_cm' => $bankfull, 'stale' => true];
        }

        $levelCm  = (float)$row['value'];
        $levelPct = ($levelCm / $bankfull) * 100.0;

        $rawState = $this->classifyRiverPct($levelPct);
        $effectiveState = $this->applyReductionRule($stationId, $ownerId, 'level_cm', $levelCm, $refTime, 'river', $bankfull);
        $finalState = $this->maxState($rawState, $effectiveState);

        return [
            'state'             => $finalState,
            'level_cm'          => $levelCm,
            'level_pct'         => round($levelPct, 2),
            'bankfull_cm'       => $bankfull,
            'observed_at'       => $row['timestamp'] ?? null,
            'is_demo_threshold' => true,
            'stale'             => false,
        ];
    }

    private function classifyRiverPct(float $pct): string {
        if ($pct < 50.0)  return 'NORMAL';
        if ($pct < 70.0)  return 'OBSERVATION';
        if ($pct < 85.0)  return 'ATTENTION';
        if ($pct < 100.0) return 'ALERT';
        return 'CRITICAL';
    }

    /**
     * Dimensão: Solo (VWC %)
     */
    private function evaluateSoil(string $stationId, int $ownerId, DateTimeImmutable $refTime, ?string $runId = null): array {
        $row = $this->fetchLatestSample($stationId, $ownerId, 'vwc_pct', $refTime, $runId);

        if ($row === null) {
            return ['state' => 'INDETERMINATE', 'vwc_pct' => null, 'stale' => true];
        }

        $stale = $this->isStale($row, $refTime);
        if ($stale) {
            return ['state' => 'INDETERMINATE', 'vwc_pct' => null, 'stale' => true];
        }

        $vwc = (float)$row['value'];
        $rawState = $this->classifySoilVwc($vwc);
        $effectiveState = $this->applyReductionRule($stationId, $ownerId, 'vwc_pct', $vwc, $refTime, 'soil');
        $finalState = $this->maxState($rawState, $effectiveState);

        return [
            'state'             => $finalState,
            'vwc_pct'           => $vwc,
            'observed_at'       => $row['timestamp'] ?? null,
            'is_demo_threshold' => true,
            'stale'             => false,
        ];
    }

    private function classifySoilVwc(float $vwc): string {
        if ($vwc < 15.0)  return 'NORMAL';
        if ($vwc < 30.0)  return 'OBSERVATION';
        if ($vwc < 45.0)  return 'ATTENTION';
        if ($vwc < 55.0)  return 'ALERT';
        return 'CRITICAL';
    }

    /**
     * Dimensão: Vento
     * Estado = maior entre média móvel 10 min e rajada máxima 10 min.
     */
    private function evaluateWind(string $stationId, int $ownerId, DateTimeImmutable $refTime, ?string $runId = null): array {
        $tenMinAgo = $refTime->modify('-10 minutes')->format('Y-m-d H:i:s');
        $refTimeStr = $refTime->format('Y-m-d H:i:s.999');
        $runClause = ($runId !== null && $runId !== '') ? "AND run_id = :run_id" : "";

        // Busca todas as amostras de velocidade de vento nos últimos 10 min (horário observado)
        $stmtSpeed = $this->pdo->prepare("
            SELECT value, timestamp, received_at, created_at
            FROM telemetry
            WHERE station_id = :station_id
              AND owner_id = :owner_id
              AND measurement = 'wind_speed_m_s'
              AND timestamp BETWEEN :start AND :end
              {$runClause}
              AND quality_state != 'INVALID'
            ORDER BY timestamp DESC
        ");
        $params = [':station_id' => $stationId, ':owner_id' => $ownerId, ':start' => $tenMinAgo, ':end' => $refTimeStr];
        if ($runClause !== '') $params[':run_id'] = $runId;
        $stmtSpeed->execute($params);
        $speedRows = $stmtSpeed->fetchAll(PDO::FETCH_ASSOC);

        // Busca rajada máxima nos últimos 10 min (horário observado)
        $stmtGust = $this->pdo->prepare("
            SELECT value, timestamp, received_at, created_at
            FROM telemetry
            WHERE station_id = :station_id
              AND owner_id = :owner_id
              AND measurement = 'wind_gust_m_s'
              AND timestamp BETWEEN :start AND :end
              {$runClause}
              AND quality_state != 'INVALID'
            ORDER BY value DESC
            LIMIT 1
        ");
        $stmtGust->execute($params);
        $gustRow = $stmtGust->fetch(PDO::FETCH_ASSOC);

        // Busca direção mais recente (horário observado)
        $stmtDir = $this->pdo->prepare("
            SELECT value, timestamp, received_at, created_at
            FROM telemetry
            WHERE station_id = :station_id
              AND owner_id = :owner_id
              AND measurement = 'wind_direction_deg'
              AND timestamp <= :end
              {$runClause}
              AND quality_state != 'INVALID'
            ORDER BY timestamp DESC
            LIMIT 1
        ");
        $dirParams = [':station_id' => $stationId, ':owner_id' => $ownerId, ':end' => $refTimeStr];
        if ($runClause !== '') $dirParams[':run_id'] = $runId;
        $stmtDir->execute($dirParams);
        $dirRow = $stmtDir->fetch(PDO::FETCH_ASSOC);

        // Se não há dados de velocidade nem rajada nos últimos 10 min, ou se o mais recente está STALE (>180s)
        if (empty($speedRows) && !$gustRow) {
            return [
                'state'         => 'INDETERMINATE',
                'avg_m_s'       => null,
                'gust_m_s'      => null,
                'direction_deg' => null,
                'stale'         => true,
            ];
        }

        $latestWindRow = !empty($speedRows) ? $speedRows[0] : $gustRow;
        if ($this->isStale($latestWindRow, $refTime)) {
            return [
                'state'         => 'INDETERMINATE',
                'avg_m_s'       => null,
                'gust_m_s'      => null,
                'direction_deg' => null,
                'stale'         => true,
            ];
        }

        // Calcular média aritmética de velocidade
        $avgSpeed = 0.0;
        if (!empty($speedRows)) {
            $sum = 0.0;
            foreach ($speedRows as $r) {
                $sum += (float)$r['value'];
            }
            $avgSpeed = $sum / count($speedRows);
        }

        $maxGust = $gustRow ? (float)$gustRow['value'] : 0.0;
        $direction = $dirRow ? (float)$dirRow['value'] : 0.0;

        // Estado da média e da rajada
        $stateAvg  = $this->classifyWindAvg($avgSpeed);
        $stateGust = $this->classifyWindGust($maxGust);
        $finalState = $this->maxState($stateAvg, $stateGust);

        return [
            'state'         => $finalState,
            'avg_m_s'       => round($avgSpeed, 2),
            'gust_m_s'      => $maxGust,
            'direction_deg' => $direction,
            'stale'         => false,
        ];
    }

    private function classifyWindAvg(float $avg): string {
        if ($avg < 5.0)   return 'NORMAL';
        if ($avg < 10.0)  return 'OBSERVATION';
        if ($avg < 15.0)  return 'ATTENTION';
        if ($avg < 20.0)  return 'ALERT';
        return 'CRITICAL';
    }

    private function classifyWindGust(float $gust): string {
        if ($gust < 10.0)  return 'NORMAL';
        if ($gust < 15.0)  return 'OBSERVATION';
        if ($gust < 20.0)  return 'ATTENTION';
        if ($gust < 25.0)  return 'ALERT';
        return 'CRITICAL';
    }

    /**
     * Dimensão: Fumaça (Ringelmann)
     */
    private function evaluateSmoke(string $stationId, int $ownerId, DateTimeImmutable $refTime, ?string $runId = null): array {
        $row = $this->fetchLatestSample($stationId, $ownerId, 'ringelmann_grade', $refTime, $runId);

        if ($row === null) {
            return ['state' => 'INDETERMINATE', 'ringelmann_grade' => null, 'stale' => true];
        }

        $stale = $this->isStale($row, $refTime);
        if ($stale) {
            return ['state' => 'INDETERMINATE', 'ringelmann_grade' => null, 'stale' => true];
        }

        $grade = (int)round((float)$row['value']);
        $state = $this->classifySmoke($grade);

        return [
            'state'            => $state,
            'ringelmann_grade' => $grade,
            'observed_at'      => $row['timestamp'] ?? null,
            'stale'            => false,
        ];
    }

    private function classifySmoke(int $grade): string {
        if ($grade <= 1) return 'NORMAL';
        if ($grade === 2) return 'OBSERVATION';
        if ($grade === 3) return 'ATTENTION';
        if ($grade === 4) return 'ALERT';
        return 'CRITICAL'; // 5
    }

    /**
     * Dimensão: Temperatura/Umidade — apenas exibição, sem alerta.
     */
    private function evaluateTempHumidity(string $stationId, int $ownerId, DateTimeImmutable $refTime, ?string $runId = null): array {
        $tempRow = $this->fetchLatestSample($stationId, $ownerId, 'temperature_c', $refTime, $runId);
        $rhRow   = $this->fetchLatestSample($stationId, $ownerId, 'relative_humidity_pct', $refTime, $runId);

        $tempStale = ($tempRow === null) || $this->isStale($tempRow, $refTime);
        $rhStale   = ($rhRow === null) || $this->isStale($rhRow, $refTime);
        $stale     = $tempStale && $rhStale;

        return [
            'state'         => ($tempStale && $rhStale) ? 'INDETERMINATE' : 'NORMAL',
            'temperature_c' => !$tempStale ? (float)$tempRow['value'] : null,
            'rh_pct'        => !$rhStale ? (float)$rhRow['value'] : null,
            'stale'         => $stale,
        ];
    }

    // =========================================================================
    // INTERAÇÕES (Alternativa A APROVADA)
    // =========================================================================

    /**
     * Aplica as interações entre dimensões.
     * Nenhuma cascata — cada interação aplica-se no máximo uma vez.
     *
     * @return array [string $overallState, string[] $interactionsApplied]
     */
    private function applyInteractions(
        string $overallState,
        array $dimRain,
        array $dimRiver,
        array $dimSoil,
        float $riverElevation
    ): array {
        $applied = [];
        $rainState   = $dimRain['state'] ?? 'NORMAL';
        $vwc         = $dimSoil['vwc_pct'] ?? 0.0;
        $levelPct    = $dimRiver['level_pct'] ?? 0.0;

        // Interação 1: Chuva em ATTENTION ou acima + VWC ≥45% → eleva estado geral um nível
        if ($this->stateAtLeast($rainState, 'ATTENTION') && $vwc !== null && $vwc >= 45.0) {
            $overallState = $this->elevateState($overallState);
            $applied[]    = 'interaction_1_rain_soil';
        }

        // Interação 2: Rio ≥70% da referência + elevação ≥5 cm/10 min → garante mínimo ATTENTION
        if ($levelPct !== null && $levelPct >= 70.0 && $riverElevation >= 5.0) {
            if (!$this->stateAtLeast($overallState, 'ATTENTION')) {
                $overallState = 'ATTENTION';
            }
            $applied[] = 'interaction_2_river_rising';
        }

        // Interação 3: Chuva em ATTENTION ou acima + rio ≥70% + elevação ≥5 cm/10 min → eleva um nível
        if (
            $this->stateAtLeast($rainState, 'ATTENTION') &&
            $levelPct !== null && $levelPct >= 70.0 &&
            $riverElevation >= 5.0
        ) {
            $overallState = $this->elevateState($overallState);
            $applied[]    = 'interaction_3_rain_river_rising';
        }

        return [$overallState, $applied];
    }

    // =========================================================================
    // REGRA DE REDUÇÃO (5 medições consecutivas abaixo do limiar de saída)
    // =========================================================================

    /**
     * Verifica se o estado pode ser reduzido.
     * Retorna o estado que deveria ser mantido se a redução ainda não foi satisfeita,
     * ou o estado calculado atual se a condição de redução foi cumprida.
     *
     * Para simplificação prática:
     *  - Busca as últimas 5 amostras da dimensão
     *  - Se TODAS estão abaixo do limiar de saída do estado atual, a redução é permitida (retorna NORMAL)
     *  - Caso contrário, mantém o estado anterior (retorna o estado anterior ou NORMAL se não houver histórico)
     *
     * Na prática, esta função retorna o "estado mínimo forçado" pelo histórico.
     * O caller faz maxState(rawState, effectiveState) para obter o estado final.
     */
    private function applyReductionRule(
        string $stationId,
        int $ownerId,
        string $measurement,
        float $currentValue,
        DateTimeImmutable $refTime,
        string $dimensionType,
        int $bankfull = 300
    ): string {
        // Busca as últimas 5 amostras (incluindo a atual)
        $stmt = $this->pdo->prepare("
            SELECT value
            FROM telemetry
            WHERE station_id = :station_id
              AND owner_id = :owner_id
              AND measurement = :measurement
              AND timestamp <= :ref_time
              AND quality_state != 'INVALID'
            ORDER BY timestamp DESC
            LIMIT 5
        ");
        $params = [
            ':station_id'  => $stationId,
            ':owner_id'    => $ownerId,
            ':measurement' => $measurement,
            ':ref_time'    => $refTime->format('Y-m-d H:i:s.999'),
        ];
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($rows)) {
            return 'NORMAL';
        }

        // Mantém o estado máximo das últimas 5 amostras (exige 5 medições consecutivas abaixo do limiar para reduzir)
        $minState = 'NORMAL';
        foreach ($rows as $row) {
            $val   = (float)$row['value'];
            $state = $this->classifyDimensionValue($dimensionType, $val, $bankfull);
            $minState = $this->maxState($minState, $state);
        }

        return $minState;
    }

    /**
     * Classifica um valor de acordo com a dimensão para a regra de redução.
     */
    private function classifyDimensionValue(string $dimensionType, float $val, int $bankfull = 300): string {
        return match ($dimensionType) {
            'rain'  => $this->classifyRainRate($val)[1],
            'river' => $this->classifyRiverPct($bankfull > 0 ? ($val / $bankfull * 100.0) : 0.0),
            'soil'  => $this->classifySoilVwc($val),
            default => 'NORMAL',
        };
    }

    // =========================================================================
    // UTILIDADES
    // =========================================================================

    /**
     * Busca a amostra mais recente de uma medição para a estação/owner.
     */
    private function fetchLatestSample(
        string $stationId,
        int $ownerId,
        string $measurement,
        DateTimeImmutable $refTime,
        ?string $runId = null
    ): ?array {
        $runClause = ($runId !== null && $runId !== '') ? "AND run_id = :run_id" : "";
        $stmt = $this->pdo->prepare("
            SELECT value, timestamp, received_at, created_at
            FROM telemetry
            WHERE station_id = :station_id
              AND owner_id = :owner_id
              AND measurement = :measurement
              AND timestamp <= :ref_time
              {$runClause}
              AND quality_state != 'INVALID'
            ORDER BY timestamp DESC
            LIMIT 1
        ");
        $params = [
            ':station_id'  => $stationId,
            ':owner_id'    => $ownerId,
            ':measurement' => $measurement,
            ':ref_time'    => $refTime->format('Y-m-d H:i:s.999'),
        ];
        if ($runClause !== '') $params[':run_id'] = $runId;
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Verifica se um dado é STALE (horário OBSERVADO há mais de 180 segundos).
     */
    private function isStale(array $row, DateTimeImmutable $refTime): bool {
        $timestamp = $row['timestamp'] ?? null;
        if ($timestamp === null || $timestamp === '') return true;

        try {
            $sampleTime = new DateTimeImmutable($timestamp);
            $diffSeconds = $refTime->getTimestamp() - $sampleTime->getTimestamp();
            return $diffSeconds > self::STALE_SECONDS;
        } catch (\Exception $e) {
            return true;
        }
    }

    /**
     * Retorna o maior (mais grave) entre dois estados.
     */
    private function maxState(string $a, string $b): string {
        $orderA = self::STATE_ORDER[$a] ?? 0;
        $orderB = self::STATE_ORDER[$b] ?? 0;
        return $orderA >= $orderB ? $a : $b;
    }

    /**
     * Verifica se o estado $state é pelo menos $minimum.
     */
    private function stateAtLeast(string $state, string $minimum): bool {
        return (self::STATE_ORDER[$state] ?? 0) >= (self::STATE_ORDER[$minimum] ?? 0);
    }

    /**
     * Eleva o estado um nível, sem ultrapassar CRITICAL.
     */
    private function elevateState(string $state): string {
        $order = self::STATE_ORDER[$state] ?? 0;
        // Não eleva além de CRITICAL (índice 4); INDETERMINATE não é elevado
        if ($state === 'INDETERMINATE') return 'INDETERMINATE';
        $newOrder = min($order + 1, 4); // 4 = CRITICAL
        return array_search($newOrder, self::STATE_ORDER) ?: $state;
    }

    /**
     * Busca o bankfull_level_cm da estação. Padrão: 300.
     */
    private function getBankfullLevel(string $stationId): ?int {
        $stmt = $this->pdo->prepare("SELECT bankfull_level_cm FROM stations WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $stationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && $row['bankfull_level_cm'] !== null && (int)$row['bankfull_level_cm'] > 0) {
            return (int)$row['bankfull_level_cm'];
        }
        return null;
    }

    /**
     * Calcula a elevação do rio nos últimos 10 minutos (cm) usando horário observado.
     */
    private function getRiverElevation10Min(string $stationId, int $ownerId, DateTimeImmutable $refTime): float {
        $tenMinAgo = $refTime->modify('-10 minutes')->format('Y-m-d H:i:s');

        $stmtRecent = $this->pdo->prepare("
            SELECT value FROM telemetry
            WHERE station_id = :station_id
              AND owner_id = :owner_id
              AND measurement = 'level_cm'
              AND timestamp <= :ref_time
              AND quality_state != 'INVALID'
            ORDER BY timestamp DESC
            LIMIT 1
        ");
        $stmtRecent->execute([':station_id' => $stationId, ':owner_id' => $ownerId, ':ref_time' => $refTime->format('Y-m-d H:i:s.999')]);
        $recentRow = $stmtRecent->fetch(PDO::FETCH_ASSOC);

        $stmtOld = $this->pdo->prepare("
            SELECT value FROM telemetry
            WHERE station_id = :station_id
              AND owner_id = :owner_id
              AND measurement = 'level_cm'
              AND timestamp <= :ten_min_ago
              AND quality_state != 'INVALID'
            ORDER BY timestamp DESC
            LIMIT 1
        ");
        $stmtOld->execute([':station_id' => $stationId, ':owner_id' => $ownerId, ':ten_min_ago' => $tenMinAgo]);
        $oldRow = $stmtOld->fetch(PDO::FETCH_ASSOC);

        if (!$recentRow || !$oldRow) return 0.0;
        return max(0.0, (float)$recentRow['value'] - (float)$oldRow['value']);
    }

    /**
     * Avalia a dimensão air_quality via IQArService.
     * Retorna INDETERMINATE quando o IQAr estiver em AGUARDANDO_JANELA ou INCOMPLETE_DATA.
     */
    private function evaluateAirQuality(string $stationId, int $ownerId, DateTimeImmutable $refTime): array {
        $iqarService = new IQArService($this->pdo);
        $iqar = $iqarService->calculate($ownerId, $stationId, $refTime);
        $iqarState = $iqar['state'] ?? 'INCOMPLETE_DATA';

        $state = in_array($iqarState, ['AGUARDANDO_JANELA', 'INCOMPLETE_DATA'], true)
            ? 'INDETERMINATE'
            : $iqarState;

        return [
            'state'              => $state,
            'iqar_state'         => $iqarState,
            'index'              => $iqar['index'] ?? null,
            'missing_pollutants' => $iqar['missing_pollutants'] ?? [],
            'pts'                => $iqar['pts'] ?? null,
        ];
    }

    /**
     * Persiste o resultado do assessment no banco.
     * Erros de persistência propagam exceção para garantir rollback atômico.
     */
    private function persistAssessment(array $result, int $ownerId, ?string $runId = null): int {
        $stmt = $this->pdo->prepare("
            INSERT INTO risk_assessments (station_id, owner_id, run_id, risk_level, details_json)
            VALUES (:station_id, :owner_id, :run_id, :risk_level, :details_json)
        ");
        $stmt->execute([
            ':station_id'   => $result['station_id'],
            ':owner_id'     => $ownerId,
            ':run_id'       => $runId,
            ':risk_level'   => $result['overall_state'],
            ':details_json' => json_encode($result, JSON_UNESCAPED_UNICODE),
        ]);
        return (int)$this->pdo->lastInsertId();
    }
}
