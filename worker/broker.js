import { Aedes } from 'aedes';
import net from 'net';
import http from 'http';
import crypto from 'crypto';
import dotenv from 'dotenv';
import path from 'path';
import { fileURLToPath } from 'url';
import { WebSocketServer, createWebSocketStream } from 'ws';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
dotenv.config({ path: path.resolve(__dirname, '../.env') });

const MQTT_HOST = process.env.MQTT_HOST || '127.0.0.1';
const TCP_PORT = process.env.MQTT_PORT ? parseInt(process.env.MQTT_PORT, 10) : 1883;
const WS_PORT = process.env.MQTT_WS_PORT ? parseInt(process.env.MQTT_WS_PORT, 10) : 8888;

const WORKER_USER = process.env.MQTT_WORKER_USER || '';
const WORKER_PASS = process.env.MQTT_WORKER_PASS || '';
const PUBLISHER_USER = process.env.MQTT_PUBLISHER_USER || '';
const PUBLISHER_PASS = process.env.MQTT_PUBLISHER_PASS || '';

if (!WORKER_USER || !WORKER_PASS) {
    console.error('[ERRO CRÍTICO] MQTT_WORKER_USER e MQTT_WORKER_PASS devem estar configurados no ambiente.');
    process.exit(1);
}

function safeEqual(a, b) {
    const hashA = crypto.createHash('sha256').update(String(a)).digest();
    const hashB = crypto.createHash('sha256').update(String(b)).digest();
    return crypto.timingSafeEqual(hashA, hashB);
}

const TOPIC_PUBLISH_REGEX = /^ambiente-seguro\/v1\/telemetry\/[A-Za-z0-9_-]+\/[A-Za-z0-9_-]+$/;

const aedes = new Aedes();
await aedes.listen();

aedes.authenticate = function (client, username, password, callback) {
    const userStr = typeof username === 'string' ? username : '';
    const passStr = password ? password.toString('utf8') : '';

    if (userStr && passStr && safeEqual(userStr, WORKER_USER) && safeEqual(passStr, WORKER_PASS)) {
        client.role = 'worker';
        return callback(null, true);
    }

    if (PUBLISHER_USER && PUBLISHER_PASS && userStr && passStr &&
        safeEqual(userStr, PUBLISHER_USER) && safeEqual(passStr, PUBLISHER_PASS)) {
        client.role = 'publisher';
        return callback(null, true);
    }

    console.warn(`[MQTT BROKER] Falha de autenticação para cliente '${client?.id || 'desconhecido'}' (usuário '${userStr}')`);
    const err = new Error('Credenciais MQTT inválidas');
    err.returnCode = 4;
    return callback(err, false);
};

aedes.authorizePublish = function (client, packet, callback) {
    if (!client || client.role !== 'publisher') {
        return callback(new Error('Cliente não autorizado a publicar'));
    }
    if (!packet || !TOPIC_PUBLISH_REGEX.test(packet.topic)) {
        return callback(new Error('Tópico não autorizado para publicação'));
    }
    return callback(null);
};

aedes.authorizeSubscribe = function (client, sub, callback) {
    if (!client || client.role !== 'worker') {
        return callback(new Error('Cliente não autorizado a assinar tópicos'));
    }
    if (!sub || (sub.topic !== 'ambiente-seguro/v1/telemetry/#' && !TOPIC_PUBLISH_REGEX.test(sub.topic))) {
        return callback(new Error('Tópico de assinatura não permitido'));
    }
    return callback(null, sub);
};

aedes.authorizeForward = function (client, packet) {
    if (!client || client.role !== 'worker') {
        return null;
    }
    return packet;
};

// Servidor TCP MQTT
const server = net.createServer((socket) => aedes.handle(socket));
server.listen(TCP_PORT, MQTT_HOST, function () {
    console.log(`[MQTT BROKER] Servidor Aedes MQTT TCP autenticado escutando em ${MQTT_HOST}:${TCP_PORT}`);
});

// Servidor WebSocket MQTT
const httpServer = http.createServer();
const wss = new WebSocketServer({ server: httpServer });

wss.on('connection', function (conn) {
    const stream = createWebSocketStream(conn);
    aedes.handle(stream);
});

httpServer.listen(WS_PORT, MQTT_HOST, function () {
    console.log(`[MQTT BROKER] Servidor Aedes MQTT WebSocket autenticado escutando em ${MQTT_HOST}:${WS_PORT}`);
});

aedes.on('client', function (client) {
    console.log(`[MQTT BROKER] Cliente autenticado: ${client ? client.id : 'desconhecido'} (${client?.role || 'sem papel'})`);
});

aedes.on('publish', function (packet, client) {
    if (client) {
        console.log(`[MQTT BROKER] Mensagem publicada no tópico '${packet.topic}' por ${client.id}`);
    }
});
