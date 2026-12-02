<?php
declare(strict_types=1);

namespace AmbienteSeguro\Services;

require_once __DIR__ . '/MailerInterface.php';

/**
 * Implementação SMTP leve via sockets PHP (sem dependências externas).
 * Configurada exclusivamente por variáveis de ambiente:
 * MAIL_HOST, MAIL_PORT, MAIL_USER, MAIL_PASS, MAIL_FROM, MAIL_FROM_NAME, MAIL_ENCRYPTION.
 */
class SmtpMailer implements MailerInterface {
    private string $host;
    private int $port;
    private string $user;
    private string $pass;
    private string $from;
    private string $fromName;
    private string $encryption;

    public function __construct() {
        $this->host       = trim((string)(getenv('MAIL_HOST') ?: ''));
        $this->port       = (int)(getenv('MAIL_PORT') ?: 587);
        $this->user       = trim((string)(getenv('MAIL_USER') ?: ''));
        $this->pass       = (string)(getenv('MAIL_PASS') ?: '');
        $this->from       = trim((string)(getenv('MAIL_FROM') ?: ''));
        $this->fromName   = trim((string)(getenv('MAIL_FROM_NAME') ?: 'Ambiente Seguro (Educacional)'));
        $this->encryption = strtolower(trim((string)(getenv('MAIL_ENCRYPTION') ?: 'tls')));
    }

    public function isConfigured(): bool {
        return $this->host !== '' && $this->from !== '' && filter_var($this->from, FILTER_VALIDATE_EMAIL) !== false;
    }

    public function send(string $toEmail, string $subject, string $bodyText): bool {
        if (!$this->isConfigured()) {
            return false;
        }
        if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        // Previne header injection
        $safeSubject = str_replace(["\r", "\n"], '', $subject);
        $safeTo      = str_replace(["\r", "\n"], '', $toEmail);
        $safeFrom    = str_replace(["\r", "\n"], '', $this->from);

        $remote = ($this->encryption === 'ssl' ? 'ssl://' : 'tcp://') . $this->host . ':' . $this->port;
        $socket = @stream_socket_client($remote, $errno, $errstr, 10);
        if (!$socket) {
            error_log("[SmtpMailer] Falha de conexão SMTP ({$errno}): {$errstr}");
            return false;
        }

        stream_set_timeout($socket, 10);

        try {
            $this->expect($socket, [220]);
            $this->cmd($socket, "EHLO localhost", [250]);

            if ($this->encryption === 'tls') {
                $this->cmd($socket, "STARTTLS", [220]);
                if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new \RuntimeException('Falha ao iniciar STARTTLS');
                }
                $this->cmd($socket, "EHLO localhost", [250]);
            }

            if ($this->user !== '') {
                $this->cmd($socket, "AUTH LOGIN", [334]);
                $this->cmd($socket, base64_encode($this->user), [334]);
                $this->cmd($socket, base64_encode($this->pass), [235]);
            }

            $this->cmd($socket, "MAIL FROM:<{$safeFrom}>", [250]);
            $this->cmd($socket, "RCPT TO:<{$safeTo}>", [250, 251]);
            $this->cmd($socket, "DATA", [354]);

            $headers = [
                "From: =?UTF-8?B?" . base64_encode($this->fromName) . "?= <{$safeFrom}>",
                "To: <{$safeTo}>",
                "Subject: =?UTF-8?B?" . base64_encode($safeSubject) . "?=",
                "MIME-Version: 1.0",
                "Content-Type: text/plain; charset=UTF-8",
                "Content-Transfer-Encoding: 8bit",
            ];
            $message = implode("\r\n", $headers) . "\r\n\r\n" . str_replace("\n.", "\n..", $bodyText) . "\r\n.";
            $this->cmd($socket, $message, [250]);
            $this->cmd($socket, "QUIT", [221]);

            fclose($socket);
            return true;
        } catch (\Throwable $e) {
            error_log("[SmtpMailer] Erro no envio SMTP: " . $e->getMessage());
            @fclose($socket);
            return false;
        }
    }

    private function cmd($socket, string $command, array $expectedCodes): void {
        fwrite($socket, $command . "\r\n");
        $this->expect($socket, $expectedCodes);
    }

    private function expect($socket, array $expectedCodes): void {
        $response = '';
        while (($line = fgets($socket, 515)) !== false) {
            $response .= $line;
            if (strlen($line) >= 4 && $line[3] === ' ') {
                break;
            }
        }
        $code = (int)substr($response, 0, 3);
        if (!in_array($code, $expectedCodes, true)) {
            throw new \RuntimeException("SMTP resposta inesperada ({$code})");
        }
    }
}
