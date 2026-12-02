import mqtt from 'mqtt';
import { spawn, execFileSync } from 'child_process';
import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const rootDir = path.resolve(__dirname, '..');

function resolvePhpBin() {
    if (process.env.PHP_BIN && fs.existsSync(process.env.PHP_BIN)) return process.env.PHP_BIN;
    if (fs.existsSync('D:\\XAMPP\\php\\php.exe')) return 'D:\\XAMPP\\php\\php.exe';
    if (fs.existsSync('C:\\xampp\\php\\php.exe')) return 'C:\\xampp\\php\\php.exe';
    return 'php';
}

const PHP_BIN = resolvePhpBin();
const TEST_API_PORT = '18082';
const TEST_MQTT_PORT = '11883';
const TEST_WS_PORT = '18888';
const TEST_SECRET = 'test_internal_secret_2026';
const WORKER_USER = 'test_mqtt_worker';
const WORKER_PASS = 'test_worker_pass_2026';
const PUB_USER = 'test_mqtt_pub';
const PUB_PASS = 'test_pub_pass_2026';

console.log('====================================================');
console.log('   TESTE DE INTEGRAÇÃO & SEGURANÇA WORKER MQTT (FASE 4)');
console.log('   Banco Isolado: ambiente_seguro_test');
console.log('====================================================');

execFileSync(PHP_BIN, ['-r', "require 'tests/bootstrap.php'; initIsolatedTestDb();"], {
    cwd: rootDir,
    stdio: 'inherit'
});

const testEnv = {
    ...process.env,
    DB_NAME: 'ambiente_seguro_test',
    INTERNAL_API_SECRET: TEST_SECRET,
    SIMULATOR_ENABLED: 'false',
    MQTT_HOST: '127.0.0.1',
    MQTT_PORT: TEST_MQTT_PORT,
    MQTT_WS_PORT: TEST_WS_PORT,
    MQTT_BROKER_URL: `mqtt://127.0.0.1:${TEST_MQTT_PORT}`,
    API_BASE_URL: `http://127.0.0.1:${TEST_API_PORT}`,
    MQTT_WORKER_USER: WORKER_USER,
    MQTT_WORKER_PASS: WORKER_PASS,
    MQTT_PUBLISHER_USER: PUB_USER,
    MQTT_PUBLISHER_PASS: PUB_PASS,
    MQTT_WORKER_CLIENT_ID: 'worker-telemetry-test',
};

console.log(`[1/5] Iniciando PHP Server na porta ${TEST_API_PORT}...`);
const phpServer = spawn(PHP_BIN, ['-S', `127.0.0.1:${TEST_API_PORT}`, '-t', path.join(rootDir, 'public'), path.join(rootDir, 'public', 'index.php')], {
    cwd: rootDir,
    env: testEnv,
    stdio: 'ignore'
});

console.log(`[2/5] Iniciando Broker MQTT autenticado (TCP ${TEST_MQTT_PORT} / WS ${TEST_WS_PORT})...`);
const brokerProcess = spawn('node', [path.join(rootDir, 'worker', 'broker.js')], {
    cwd: path.join(rootDir, 'worker'),
    env: testEnv,
    stdio: 'inherit'
});

await new Promise(r => setTimeout(r, 1500));

console.log('[3/5] Iniciando Worker MQTT autenticado...');
const workerProcess = spawn('node', [path.join(rootDir, 'worker', 'worker.js')], {
    cwd: path.join(rootDir, 'worker'),
    env: testEnv,
    stdio: 'inherit'
});

await new Promise(r => setTimeout(r, 1500));

let failed = false;
function check(label, ok) {
    if (ok) {
        console.log(` [PASS] ${label}`);
    } else {
        console.error(` [FAIL] ${label}`);
        failed = true;
    }
}

try {
    // 4a. Bloqueio de cliente sem credenciais
    console.log('[4/5] Testando bloqueio de cliente anônimo e ACL de assinatura...');
    await new Promise((resolve) => {
        const timer = setTimeout(() => {
            check('Broker rejeita conexão MQTT sem credenciais', false);
            resolve();
        }, 4000);
        const anonClient = mqtt.connect(`mqtt://127.0.0.1:${TEST_MQTT_PORT}`, { reconnectPeriod: 0 });
        anonClient.once('error', () => {
            clearTimeout(timer);
            check('Broker rejeita conexão MQTT sem credenciais', true);
            anonClient.end(true);
            resolve();
        });
        anonClient.once('connect', () => {
            clearTimeout(timer);
            check('Broker rejeita conexão MQTT sem credenciais', false);
            anonClient.end(true);
            resolve();
        });
    });

    // 4b. ACL impede publisher de assinar tópico de telemetria
    await new Promise((resolve) => {
        const timer = setTimeout(() => {
            check('ACL impede publisher de assinar tópico de telemetria', false);
            resolve();
        }, 4000);
        const subClient = mqtt.connect(`mqtt://127.0.0.1:${TEST_MQTT_PORT}`, {
            username: PUB_USER,
            password: PUB_PASS,
            reconnectPeriod: 0
        });
        subClient.once('connect', () => {
            subClient.subscribe('ambiente-seguro/v1/telemetry/#', { qos: 1 }, (subErr, granted) => {
                clearTimeout(timer);
                const denied = Boolean(subErr) || (Array.isArray(granted) && granted.some(g => g.qos === 128));
                check('ACL impede publisher de assinar tópico de telemetria', denied);
                subClient.end(true);
                resolve();
            });
        });
        subClient.once('error', () => {
            clearTimeout(timer);
            check('ACL impede publisher de assinar tópico de telemetria', true);
            subClient.end(true);
            resolve();
        });
    });

    // 5. Publicação QoS 1 autenticada e entrega ao banco isolado
    console.log('[5/5] Testando publicação QoS 1 autenticada end-to-end...');
    const uniqueTs = new Date(Date.now() - 5000).toISOString();

    await new Promise((resolve) => {
        const timer = setTimeout(() => {
            check('Publisher publica telemetria QoS 1 com sucesso', false);
            resolve();
        }, 6000);

        const pubClient = mqtt.connect(`mqtt://127.0.0.1:${TEST_MQTT_PORT}`, {
            username: PUB_USER,
            password: PUB_PASS,
            reconnectPeriod: 0
        });

        pubClient.once('error', (err) => {
            clearTimeout(timer);
            check('Publisher autenticado conecta ao broker', false);
            console.error(err.message);
            pubClient.end(true);
            resolve();
        });

        pubClient.once('connect', () => {
            check('Publisher autenticado conecta ao broker', true);
            const payload = {
                station_id: 'STATION-RIVER-01',
                sensor_id: 'RAIN-01',
                measurement: 'rain_mm',
                value: 12.5,
                unit: 'mm',
                quality: 1.0,
                timestamp: uniqueTs
            };

            pubClient.publish('ambiente-seguro/v1/telemetry/STATION-RIVER-01/RAIN-01', JSON.stringify(payload), { qos: 1 }, (pubErr) => {
                clearTimeout(timer);
                check('Publisher publica telemetria QoS 1 com sucesso', !pubErr);
                pubClient.end(true);
                setTimeout(resolve, 1500);
            });
        });
    });

    const countRaw = execFileSync(PHP_BIN, [
        '-r',
        "putenv('DB_NAME=ambiente_seguro_test'); require 'src/Config/Database.php'; $pdo = AmbienteSeguro\\Config\\Database::getConnection(); echo $pdo->query(\"SELECT COUNT(*) FROM telemetry WHERE sensor_id='RAIN-01' AND value=12.5\")->fetchColumn();"
    ], { cwd: rootDir }).toString().trim();

    check('Telemetria MQTT foi persistida no banco isolado ambiente_seguro_test', parseInt(countRaw, 10) >= 1);
} finally {
    workerProcess.kill();
    brokerProcess.kill();
    phpServer.kill();
}

if (failed) {
    console.error('\n[FAIL] Falhas detectadas no teste MQTT.');
    process.exit(1);
}
console.log('\n[PASS] Todos os testes MQTT e ACL passaram!');
process.exit(0);
