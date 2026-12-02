<?php
declare(strict_types=1);

namespace AmbienteSeguro\Services;

require_once __DIR__ . '/../Config/Database.php';
require_once __DIR__ . '/AuditService.php';
require_once __DIR__ . '/RiskEngine.php';

use AmbienteSeguro\Config\Database;
use PDO;
use PDOException;
use DateTimeImmutable;
use Exception;

class TelemetryService {
    private PDO $pdo;
    private RiskEngine $riskEngine;

    private const MAX_MEASUREMENTS_PER_ENVELOPE = 20;
    private const MAX_ENVELOPES_PER_BATCH = 20;

    private const ALLOWED_SENSOR_TYPES = [
        'rain',
        'temp_humidity',
        'air_quality',
        'smoke',
        'river_level',
        'soil_moisture',
        'wind',
    ];

    /**
     * Faixas válidas e unidades canônicas por campo de medição.
     * Cada entrada: [min, max, require_int, canonical_unit, sensor_type]
     */
    private const FIELD_SPECS = [
        'rain_rate_mm_h'        => [0.0, 300.0, false, 'mm/h',  'rain'],
        'temperature_c'         => [-10.0, 60.0, false, '°C',   'temp_humidity'],
        'relative_humidity_pct' => [0.0, 100.0, false, '%',     'temp_humidity'],
        'pm10'                  => [0.0, 600.0, false, 'µg/m³', 'air_quality'],
        'pm10_ug_m3'            => [0.0, 600.0, false, 'µg/m³', 'air_quality'],
        'pm25'                  => [0.0, 300.0, false, 'µg/m³', 'air_quality'],
        'pm25_ug_m3'            => [0.0, 300.0, false, 'µg/m³', 'air_quality'],
        'o3'                    => [0.0, 800.0, false, 'µg/m³', 'air_quality'],
        'o3_ug_m3'              => [0.0, 800.0, false, 'µg/m³', 'air_quality'],
        'co'                    => [0.0, 50.0,  false, 'ppm',   'air_quality'],
        'co_ppm'                => [0.0, 50.0,  false, 'ppm',   'air_quality'],
        'no2'                   => [0.0, 3750.0,false, 'µg/m³', 'air_quality'],
        'no2_ug_m3'             => [0.0, 3750.0,false, 'µg/m³', 'air_quality'],
        'so2'                   => [0.0, 2620.0,false, 'µg/m³', 'air_quality'],
        'so2_ug_m3'             => [0.0, 2620.0,false, 'µg/m³', 'air_quality'],
        'pts_ug_m3'             => [0.0, 1000.0,false, 'µg/m³', 'air_quality'],
        'ringelmann_grade'      => [0.0, 5.0,   true,  'grade', 'smoke'],
        'level_cm'              => [0.0, 1000.0,false, 'cm',    'river_level'],
        'vwc_pct'               => [0.0, 100.0, false, '%',     'soil_moisture'],
        'wind_speed_m_s'        => [0.0, 60.0,  false, 'm/s',   'wind'],
        'wind_direction_deg'    => [0.0, 359.9, false, '°',     'wind'],
        'wind_gust_m_s'         => [0.0, 75.0,  false, 'm/s',   'wind'],
    ];

    public function __construct(?PDO $pdo = null) {
        $this->pdo = $pdo ?? Database::getConnection();
        $this->riskEngine = new RiskEngine($this->pdo);
    }

    /**
     * Processa um lote de envelopes da mesma execução do simulador em transação única.
     */
    public function ingestBatch(array $envelopes, string $actorId, int $ownerId, string $runId = ''): array {
        if ($ownerId <= 0) {
            return [401, ['error' => 'owner_required', 'message' => 'Proprietário autenticado obrigatório.']];
        }
        if (empty($envelopes)) {
            return [400, ['error' => 'empty_batch', 'message' => 'Lista de envelopes vazia.']];
        }
        if (count($envelopes) > self::MAX_ENVELOPES_PER_BATCH) {
            return [422, ['error' => 'too_many_envelopes', 'message' => 'Quantidade máxima de envelopes por lote excedida.']];
        }

        $effectiveRunId = $this->normalizeRunId($runId);
        if ($effectiveRunId === null) {
            return [400, ['error' => 'invalid_run_id', 'message' => 'Identificador de execução (run_id) inválido.']];
        }

        $prepared = [];
        $stationId = null;
        foreach ($envelopes as $env) {
            if (!is_array($env)) {
                return [400, ['error' => 'invalid_envelope', 'message' => 'Cada item do lote deve ser um objeto JSON.']];
            }
            $env['run_id'] = $effectiveRunId;
            $val = $this->validateEnvelope($env, $ownerId);
            if (isset($val['error_response'])) {
                return $val['error_response'];
            }
            if (isset($val['duplicate_response'])) {
                continue;
            }
            if ($stationId === null) {
                $stationId = $val['station_id'];
            } elseif ($stationId !== $val['station_id']) {
                return [422, ['error' => 'mixed_stations_in_run', 'message' => 'Todos os envelopes de uma execução devem pertencer à mesma estação.']];
            }
            $prepared[] = $val;
        }

        if (empty($prepared)) {
            return [200, ['status' => 'duplicate_ignored', 'run_id' => $effectiveRunId, 'message' => 'Todos os envelopes do lote já foram processados.']];
        }

        $now = new DateTimeImmutable();
        try {
            $this->pdo->beginTransaction();

            $allIds = [];
            $worstState = 'VALID';
            foreach ($prepared as $item) {
                $ids = $this->insertPreparedRows($item, $ownerId, $effectiveRunId);
                $allIds = array_merge($allIds, $ids);
                foreach ($item['rows'] as $r) {
                    if ($r['quality_state'] === 'INVALID') {
                        $worstState = 'INVALID';
                    } elseif ($r['quality_state'] === 'SUSPECT' && $worstState !== 'INVALID') {
                        $worstState = 'SUSPECT';
                    }
                }
            }

            $assessment = $this->riskEngine->evaluate($stationId, $ownerId, $now, $effectiveRunId);

            AuditService::log(
                actorType: 'user',
                actorId: (string)$ownerId,
                action: 'telemetry_batch_ingested',
                entityType: 'telemetry_run',
                entityId: $effectiveRunId,
                before: null,
                after: [
                    'run_id'        => $effectiveRunId,
                    'station_id'    => $stationId,
                    'envelopes'     => count($prepared),
                    'overall_state' => $assessment['overall_state'],
                ],
                pdo: $this->pdo
            );

            $this->pdo->commit();

            return [201, [
                'status'        => 'created',
                'run_id'        => $effectiveRunId,
                'telemetry_ids' => $allIds,
                'quality_state' => $worstState,
                'assessment'    => [
                    'id'                   => $assessment['id'] ?? null,
                    'run_id'               => $effectiveRunId,
                    'station_id'           => $stationId,
                    'owner_id'             => $ownerId,
                    'overall_state'        => $assessment['overall_state'],
                    'interactions_applied' => $assessment['interactions_applied'],
                    'dimensions'           => $assessment['dimensions'],
                ],
            ]];
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($e->getCode() == 23000 || (isset($e->errorInfo[1]) && $e->errorInfo[1] == 1062)) {
                return [200, ['status' => 'duplicate_ignored', 'run_id' => $effectiveRunId, 'message' => 'Leitura duplicada ignorada.']];
            }
            error_log('[TelemetryService::ingestBatch] DB error: ' . $e->getMessage());
            return [500, ['error' => 'database_error', 'message' => 'Erro ao persistir lote de telemetria e avaliação.']];
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('[TelemetryService::ingestBatch] Error: ' . $e->getMessage());
            return [500, ['error' => 'internal_error', 'message' => 'Erro interno ao processar lote de telemetria.']];
        }
    }

    /**
     * Processa um envelope de telemetria v1.0 dentro de transação única síncrona.
     */
    public function ingest(array $payload, string $actorId = 'worker', int $ownerId = 0): array {
        if ($ownerId <= 0 && str_starts_with($actorId, 'simulator_user:')) {
            $ownerId = (int)substr($actorId, strlen('simulator_user:'));
        }
        if ($ownerId <= 0) {
            return [401, ['error' => 'owner_required', 'message' => 'Proprietário autenticado obrigatório para ingestão de telemetria.']];
        }

        $rawRunId = trim((string)($payload['run_id'] ?? ''));
        $effectiveRunId = $this->normalizeRunId($rawRunId !== '' ? $rawRunId : (string)($payload['measurement_id'] ?? ''));
        if ($effectiveRunId === null) {
            return [400, ['error' => 'invalid_run_id', 'message' => 'Identificador de execução (run_id) inválido.']];
        }

        $val = $this->validateEnvelope($payload, $ownerId);
        if (isset($val['error_response'])) {
            return $val['error_response'];
        }
        if (isset($val['duplicate_response'])) {
            return $val['duplicate_response'];
        }

        $now = new DateTimeImmutable();
        try {
            $this->pdo->beginTransaction();

            $insertedIds = $this->insertPreparedRows($val, $ownerId, $effectiveRunId);
            $assessment = $this->riskEngine->evaluate($val['station_id'], $ownerId, $now, $effectiveRunId);

            AuditService::log(
                actorType: 'user',
                actorId: (string)$ownerId,
                action: 'telemetry_ingested',
                entityType: 'telemetry',
                entityId: (string)($insertedIds[0] ?? $val['measurement_id']),
                before: null,
                after: [
                    'run_id'         => $effectiveRunId,
                    'measurement_id' => $val['measurement_id'],
                    'sensor_id'      => $val['sensor_id'],
                    'sensor_type'    => $val['sensor_type'],
                    'sequence'       => $val['sequence'],
                    'is_late'        => $val['is_late'],
                    'overall_state'  => $assessment['overall_state'],
                ],
                pdo: $this->pdo
            );

            $this->pdo->commit();

            $worstState = 'VALID';
            foreach ($val['rows'] as $row) {
                if ($row['quality_state'] === 'INVALID') {
                    $worstState = 'INVALID';
                    break;
                }
                if ($row['quality_state'] === 'SUSPECT') {
                    $worstState = 'SUSPECT';
                }
            }

            return [
                201,
                [
                    'status'         => 'created',
                    'run_id'         => $effectiveRunId,
                    'measurement_id' => $val['measurement_id'],
                    'telemetry_ids'  => $insertedIds,
                    'is_late'        => (bool)$val['is_late'],
                    'quality_state'  => $worstState,
                    'assessment'     => [
                        'id'                   => $assessment['id'] ?? null,
                        'run_id'               => $effectiveRunId,
                        'station_id'           => $val['station_id'],
                        'owner_id'             => $ownerId,
                        'overall_state'        => $assessment['overall_state'],
                        'interactions_applied' => $assessment['interactions_applied'],
                        'dimensions'           => $assessment['dimensions'],
                    ]
                ]
            ];
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            if ($e->getCode() == 23000 || (isset($e->errorInfo[1]) && $e->errorInfo[1] == 1062)) {
                return [
                    200,
                    [
                        'status'         => 'duplicate_ignored',
                        'message'        => 'Leitura idêntica ignorada por restrição única.',
                        'measurement_id' => $val['measurement_id'],
                        'sensor_id'      => $val['sensor_id'],
                    ]
                ];
            }

            error_log('[TelemetryService::ingest] DB error: ' . $e->getMessage());
            return [500, ['error' => 'database_error', 'message' => 'Erro ao persistir telemetria e avaliação de risco.']];
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('[TelemetryService::ingest] Error: ' . $e->getMessage());
            return [500, ['error' => 'internal_error', 'message' => 'Erro interno ao processar telemetria.']];
        }
    }

    private function normalizeRunId(string $runId): ?string {
        $runId = trim($runId);
        if ($runId === '') {
            return sprintf(
                '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
                random_int(0, 0xffff), random_int(0, 0xffff),
                random_int(0, 0xffff),
                random_int(0, 0x0fff) | 0x4000,
                random_int(0, 0x3fff) | 0x8000,
                random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff)
            );
        }
        if (!preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $runId)) {
            return null;
        }
        return $runId;
    }

    private function validateEnvelope(array $payload, int $ownerId): array {
        if (!isset($payload['simulation']) || $payload['simulation'] !== true) {
            return ['error_response' => [422, ['error' => 'simulation_required', 'message' => 'O campo simulation deve ser true neste ambiente.']]];
        }

        $schemaVersion = trim((string)($payload['schema_version'] ?? ''));
        $measurementId = trim((string)($payload['measurement_id'] ?? ''));
        $stationId     = trim((string)($payload['station_id'] ?? ''));
        $sensorId      = trim((string)($payload['sensor_id'] ?? ''));
        $sensorType    = trim((string)($payload['sensor_type'] ?? ''));
        $rawMeasuredAt = trim((string)($payload['measured_at'] ?? ''));
        $measurements  = $payload['measurements'] ?? null;

        if (
            $schemaVersion === '' ||
            $measurementId === '' ||
            $stationId === '' ||
            $sensorId === '' ||
            $sensorType === '' ||
            $rawMeasuredAt === '' ||
            !isset($payload['sequence']) ||
            (!is_int($payload['sequence']) && !ctype_digit((string)$payload['sequence'])) ||
            !is_array($measurements) ||
            empty($measurements)
        ) {
            return ['error_response' => [400, [
                'error'   => 'invalid_structure',
                'message' => 'Campos obrigatórios do envelope v1.0: schema_version, measurement_id, station_id, sensor_id, sensor_type, measured_at, sequence, simulation, measurements'
            ]]];
        }

        if (count($measurements) > self::MAX_MEASUREMENTS_PER_ENVELOPE) {
            return ['error_response' => [422, ['error' => 'too_many_measurements', 'message' => 'Quantidade máxima de medições por envelope excedida.']]];
        }

        if (!in_array($sensorType, self::ALLOWED_SENSOR_TYPES, true)) {
            return ['error_response' => [422, ['error' => 'unknown_sensor_type', 'message' => "Tipo de sensor desconhecido: {$sensorType}."]]];
        }

        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $measurementId)) {
            return ['error_response' => [400, ['error' => 'invalid_measurement_id', 'message' => 'O campo measurement_id deve ser um UUID válido.']]];
        }

        $sequence = (int)$payload['sequence'];

        try {
            $readingTime = new DateTimeImmutable($rawMeasuredAt);
            $readingTime = $readingTime->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        } catch (Exception $e) {
            return ['error_response' => [400, ['error' => 'invalid_timestamp_format', 'message' => 'Formato de measured_at inválido (esperado ISO-8601 UTC).']]];
        }

        $now = new DateTimeImmutable();
        $readingTimestamp = $readingTime->getTimestamp();
        $nowTimestamp = $now->getTimestamp();

        if ($readingTimestamp > ($nowTimestamp + 60)) {
            return ['error_response' => [422, ['error' => 'future_timestamp_rejected', 'message' => 'measured_at no futuro não é permitido.']]];
        }

        $isLate = ($nowTimestamp - $readingTimestamp) > 86400 ? 1 : 0;
        $formattedTimestamp = $readingTime->format('Y-m-d H:i:s.v');
        $receivedAtStr = $now->format('Y-m-d H:i:s');

        $dupStmt = $this->pdo->prepare("SELECT id FROM telemetry WHERE measurement_id = :mid AND owner_id = :uid LIMIT 1");
        $dupStmt->execute([':mid' => $measurementId, ':uid' => $ownerId]);
        if ($dupStmt->fetch(PDO::FETCH_ASSOC)) {
            return ['duplicate_response' => [200, [
                'status'         => 'duplicate_ignored',
                'message'        => 'Envelope com measurement_id já processado anteriormente.',
                'measurement_id' => $measurementId,
                'sensor_id'      => $sensorId,
            ]]];
        }

        $sensorCheck = $this->pdo->prepare("SELECT id, station_id, is_active FROM sensors WHERE id = :sensor_id LIMIT 1");
        $sensorCheck->execute([':sensor_id' => $sensorId]);
        $sensorRow = $sensorCheck->fetch(PDO::FETCH_ASSOC);

        if (!$sensorRow) {
            return ['error_response' => [404, ['error' => 'sensor_not_found', 'message' => "Sensor {$sensorId} não encontrado no sistema."]]];
        }
        if (!(int)$sensorRow['is_active']) {
            return ['error_response' => [422, ['error' => 'sensor_inactive', 'message' => "Sensor {$sensorId} está inativo."]]];
        }
        if ($sensorRow['station_id'] !== $stationId) {
            return ['error_response' => [422, ['error' => 'sensor_station_mismatch', 'message' => "Sensor {$sensorId} não pertence à estação {$stationId}."]]];
        }

        // Sequence check isolado por owner_id
        $seqStmt = $this->pdo->prepare("
            SELECT MAX(sequence) AS last_seq
            FROM telemetry
            WHERE sensor_id = :sensor_id
              AND owner_id = :owner_id
              AND sequence IS NOT NULL
        ");
        $seqStmt->execute([':sensor_id' => $sensorId, ':owner_id' => $ownerId]);
        $seqRow = $seqStmt->fetch(PDO::FETCH_ASSOC);
        $lastKnownSeq = ($seqRow && $seqRow['last_seq'] !== null) ? (int)$seqRow['last_seq'] : null;
        $isOutOfOrder = ($lastKnownSeq !== null && $sequence < $lastKnownSeq);

        $providedUnits = is_array($payload['units'] ?? null) ? $payload['units'] : [];
        $rowsToInsert = [];

        foreach ($measurements as $field => $rawValue) {
            if ($rawValue === null) {
                continue;
            }
            $fieldName = (string)$field;
            if (!isset(self::FIELD_SPECS[$fieldName])) {
                return ['error_response' => [422, [
                    'error'   => 'unknown_measurement',
                    'message' => "Medição desconhecida não suportada: '{$fieldName}'."
                ]]];
            }

            [$min, $max, $requireInt, $canonicalUnit, $expectedSensorType] = self::FIELD_SPECS[$fieldName];
            if ($expectedSensorType !== $sensorType) {
                return ['error_response' => [422, [
                    'error'   => 'incompatible_measurement_sensor',
                    'message' => "Medição '{$fieldName}' incompatível com sensor_type '{$sensorType}'."
                ]]];
            }

            if (isset($providedUnits[$fieldName]) && (string)$providedUnits[$fieldName] !== $canonicalUnit) {
                return ['error_response' => [422, [
                    'error'   => 'unexpected_unit',
                    'message' => "Unidade inesperada para '{$fieldName}': esperado '{$canonicalUnit}'."
                ]]];
            }

            if (is_bool($rawValue) || !is_numeric($rawValue) || !is_finite((float)$rawValue)) {
                return ['error_response' => [400, [
                    'error'   => 'invalid_measurement_value',
                    'message' => "O campo '{$fieldName}' em measurements deve ser um número finito válido."
                ]]];
            }

            $value = (float)$rawValue;
            $qualityState = $this->determineQualityState($fieldName, $value, $isOutOfOrder);
            $qualityEffective = match ($qualityState) {
                'VALID'   => 1.00,
                'SUSPECT' => 0.50,
                'INVALID' => 0.00,
            };

            $rowsToInsert[] = [
                'measurement'       => $fieldName,
                'value'             => $value,
                'unit'              => $canonicalUnit,
                'quality_state'     => $qualityState,
                'quality_effective' => $qualityEffective,
            ];
        }

        if (empty($rowsToInsert)) {
            return ['error_response' => [400, ['error' => 'empty_measurements', 'message' => 'Nenhum campo numérico válido presente em measurements.']]];
        }

        return [
            'measurement_id' => $measurementId,
            'station_id'     => $stationId,
            'sensor_id'      => $sensorId,
            'sensor_type'    => $sensorType,
            'sequence'       => $sequence,
            'is_late'        => $isLate,
            'timestamp'      => $formattedTimestamp,
            'received_at'    => $receivedAtStr,
            'rows'           => $rowsToInsert,
        ];
    }

    private function insertPreparedRows(array $val, int $ownerId, string $runId): array {
        $insertStmt = $this->pdo->prepare("
            INSERT INTO telemetry (
                measurement_id, station_id, owner_id, run_id, sensor_id, sensor_type,
                measurement, value, unit, quality_effective, quality_state,
                sequence, is_late, timestamp, received_at
            )
            VALUES (
                :measurement_id, :station_id, :owner_id, :run_id, :sensor_id, :sensor_type,
                :measurement, :value, :unit, :quality_effective, :quality_state,
                :sequence, :is_late, :timestamp, :received_at
            )
        ");

        $insertedIds = [];
        foreach ($val['rows'] as $row) {
            $insertStmt->execute([
                ':measurement_id'    => $val['measurement_id'],
                ':station_id'        => $val['station_id'],
                ':owner_id'          => $ownerId,
                ':run_id'            => $runId,
                ':sensor_id'         => $val['sensor_id'],
                ':sensor_type'       => $val['sensor_type'],
                ':measurement'       => $row['measurement'],
                ':value'             => $row['value'],
                ':unit'              => $row['unit'],
                ':quality_effective' => $row['quality_effective'],
                ':quality_state'     => $row['quality_state'],
                ':sequence'          => $val['sequence'],
                ':is_late'           => $val['is_late'],
                ':timestamp'         => $val['timestamp'],
                ':received_at'       => $val['received_at'],
            ]);
            $insertedIds[] = (int)$this->pdo->lastInsertId();
        }
        return $insertedIds;
    }

    private function determineQualityState(string $field, float $value, bool $isOutOfOrder): string {
        if (isset(self::FIELD_SPECS[$field])) {
            [$min, $max, $requireInt] = self::FIELD_SPECS[$field];
            if ($value < $min || $value > $max) {
                return 'INVALID';
            }
            if ($requireInt && floor($value) !== $value) {
                return 'INVALID';
            }
        }

        if ($isOutOfOrder) {
            return 'SUSPECT';
        }

        return 'VALID';
    }
}
