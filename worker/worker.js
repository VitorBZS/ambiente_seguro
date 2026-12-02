import mqtt from 'mqtt';
import dotenv from 'dotenv';
import path from 'path';
import { fileURLToPath } from 'url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
dotenv.config({ path: path.resolve(__dirname, '../.env') });

const MQTT_BROKER_URL = process.env.MQTT_BROKER_URL || 'mqtt://127.0.0.1:1883';
const MQTT_WORKER_USER = process.env.MQTT_WORKER_USER || '';
const MQTT_WORKER_PASS = process.env.MQTT_WORKER_PASS || '';
const MQTT_WORKER_CLIENT_ID = process.env.MQTT_WORKER_CLIENT_ID || 'worker-telemetry-main';
const INTERNAL_API_SECRET = process.env.INTERNAL_API_SECRET;
const API_BASE_URL = process.env.API_BASE_URL || 'http://127.0.0.1:8000';
const TELEMETRY_ENDPOINT = `${API_BASE_URL}/api/v1/telemetry`;

if (!INTERNAL_API_SECRET) {
    console.error('[ERRO CRÍTICO] INTERNAL_API_SECRET não configurado no .env! O worker não pode operar.');
    process.exit(1);
}

if (!MQTT_WORKER_USER || !MQTT_WORKER_PASS) {
    console.error('[ERRO CRÍTICO] MQTT_WORKER_USER e MQTT_WORKER_PASS não configurados! O worker não pode conectar sem autenticação.');
    process.exit(1);
}

console.log('==========================================================');
console.log('   AMBIENTE SEGURO - WORKER ISOLADO DE TELEMETRIA MQTT');
console.log('   (SEM acesso direto ao MariaDB - apenas HTTP seguro)');
console.log('==========================================================');
console.log(`Conectando ao Broker MQTT: ${MQTT_BROKER_URL}`);
console.log(`Encaminhando para API: ${TELEMETRY_ENDPOINT}`);

const client = mqtt.connect(MQTT_BROKER_URL, {
    clientId: MQTT_WORKER_CLIENT_ID,
    username: MQTT_WORKER_USER,
    password: MQTT_WORKER_PASS,
    clean: false,
    manualAcknowledge: true,
    reconnectPeriod: 3000,
});

client.on('connect', () => {
    console.log('[WORKER] Conectado e autenticado no Broker MQTT com sucesso.');
    const topic = 'ambiente-seguro/v1/telemetry/#';
    client.subscribe(topic, { qos: 1 }, (err, granted) => {
        if (err) {
            console.error('[WORKER] Erro ao assinar tópico:', err);
            return;
        }
        console.log(`[WORKER] Assinado no tópico '${topic}' com QoS ${granted[0]?.qos ?? 1}`);
    });
});

client.on('error', (err) => {
    console.error('[WORKER] Erro no cliente MQTT:', err.message);
});

// Manipulador personalizado com confirmação manual (ACK somente após sucesso na API)
client.handleMessage = async (packet, callback) => {
    const topic = packet.topic;
    const payloadStr = packet.payload.toString('utf-8');

    console.log(`\n[WORKER] Mensagem recebida no tópico [${topic}] (QoS ${packet.qos}, ID ${packet.messageId || 'N/A'})`);

    let payload;
    try {
        payload = JSON.parse(payloadStr);
    } catch (parseErr) {
        console.error('[WORKER] JSON inválido recebido no payload. Descartando sem reter.');
        if (typeof callback === 'function') callback();
        return;
    }

    if (!payload.station_id || !payload.sensor_id || !payload.measurement || payload.value === undefined || !payload.unit) {
        console.error('[WORKER] Estrutura inválida no payload JSON:', payload);
        if (typeof callback === 'function') callback();
        return;
    }

    if (!payload.timestamp) {
        payload.timestamp = new Date().toISOString();
    }

    try {
        const response = await fetch(TELEMETRY_ENDPOINT, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-Internal-Secret': INTERNAL_API_SECRET,
            },
            body: JSON.stringify(payload),
        });

        const status = response.status;
        const responseData = await response.json().catch(() => ({}));

        if (status === 200 || status === 201) {
            console.log(`[WORKER] API respondeu com sucesso (${status}):`, responseData.status || 'OK');
            if (typeof callback === 'function') {
                callback();
                console.log(`[WORKER] PUBACK enviado com sucesso para messageId ${packet.messageId}`);
            }
        } else {
            console.error(`[WORKER] API retornou erro (${status}):`, responseData);
            if (status >= 400 && status < 500) {
                if (typeof callback === 'function') callback();
            }
        }
    } catch (fetchErr) {
        console.error(`[WORKER] Falha de comunicação com API (${TELEMETRY_ENDPOINT}):`, fetchErr.message);
    }
};

process.on('SIGINT', () => {
    console.log('\n[WORKER] Encerrando consumidor MQTT...');
    client.end(false, () => {
        console.log('[WORKER] Desconectado. Finalizado.');
        process.exit(0);
    });
});
