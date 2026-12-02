<?php
declare(strict_types=1);

namespace AmbienteSeguro\Auth;

require_once __DIR__ . '/../Config/Database.php';
require_once __DIR__ . '/../Services/AuditService.php';
require_once __DIR__ . '/../Services/MailerInterface.php';
require_once __DIR__ . '/../Services/SmtpMailer.php';
require_once __DIR__ . '/../Services/RateLimiter.php';

use AmbienteSeguro\Config\Database;
use AmbienteSeguro\Services\AuditService;
use AmbienteSeguro\Services\MailerInterface;
use AmbienteSeguro\Services\SmtpMailer;
use AmbienteSeguro\Services\RateLimiter;
use PDO;

class AuthService {
    private PDO $pdo;
    private MailerInterface $mailer;
    private RateLimiter $rateLimiter;

    public function __construct(
        ?PDO $pdo = null,
        ?MailerInterface $mailer = null,
        ?RateLimiter $rateLimiter = null
    ) {
        $this->pdo         = $pdo ?? Database::getConnection();
        $this->mailer      = $mailer ?? new SmtpMailer();
        $this->rateLimiter = $rateLimiter ?? new RateLimiter($this->pdo);
        $this->startSecureSession();
    }

    public static function isHttpsRequest(): bool {
        if (filter_var(getenv('FORCE_HTTPS_COOKIES') ?: 'false', FILTER_VALIDATE_BOOLEAN)) {
            return true;
        }
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }
        $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '';
        $trustedRaw = trim((string)(getenv('TRUSTED_PROXIES') ?: ''));
        if ($trustedRaw !== '' && $remoteAddr !== '') {
            $trusted = array_map('trim', explode(',', $trustedRaw));
            if (in_array($remoteAddr, $trusted, true)) {
                $proto = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
                if ($proto === 'https') {
                    return true;
                }
            }
        }
        return false;
    }

    public static function getClientIp(): string {
        $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $trustedRaw = trim((string)(getenv('TRUSTED_PROXIES') ?: ''));
        if ($trustedRaw !== '') {
            $trusted = array_map('trim', explode(',', $trustedRaw));
            if (in_array($remoteAddr, $trusted, true) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
                $parts = explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR']);
                $candidate = trim($parts[0]);
                if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                    return $candidate;
                }
            }
        }
        return $remoteAddr;
    }

    private function startSecureSession(): void {
        if (session_status() !== PHP_SESSION_NONE) {
            return;
        }
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            $isHttps = self::isHttpsRequest();
            @ini_set('session.use_strict_mode', '1');
            @ini_set('session.cookie_httponly', '1');
            @session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'domain' => '',
                'secure' => $isHttps,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        @session_start();
    }

    public function getOrCreateCsrfToken(): string {
        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    /**
     * Normaliza um e-mail para comparação/armazenamento (minúsculas + trim).
     */
    public static function normalizeEmail(string $email): string {
        $email = trim($email);
        return function_exists('mb_strtolower') ? mb_strtolower($email, 'UTF-8') : strtolower($email);
    }

    public function login(string $email, string $password, ?string $csrfToken = null): array {
        if (!$this->validateCsrf($csrfToken)) {
            return [403, ['error' => 'invalid_csrf', 'message' => 'Token CSRF ausente, inválido ou expirado']];
        }

        $ip = self::getClientIp();
        if (!$this->rateLimiter->allow('login_ip', $ip, 10, 60)) {
            return [429, ['error' => 'too_many_requests', 'message' => 'Muitas tentativas de login. Aguarde 1 minuto.']];
        }
        $normalizedEmail = self::normalizeEmail($email);
        if ($normalizedEmail !== '' && !$this->rateLimiter->allow('login_ident', $normalizedEmail, 8, 300)) {
            return [429, ['error' => 'too_many_requests', 'message' => 'Muitas tentativas para esta conta. Tente novamente em alguns minutos.']];
        }

        // Autenticação EXCLUSIVAMENTE por e-mail normalizado.
        // O campo `username` existe apenas como identificador interno e não é aceito como login.
        $user = null;
        if ($normalizedEmail !== '' && filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL)) {
            $stmt = $this->pdo->prepare("
                SELECT id, username, email, password_hash, role, is_active, email_verified
                FROM users
                WHERE email = :email
                LIMIT 1
            ");
            $stmt->execute([':email' => $normalizedEmail]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        if (!$user || !(int)$user['is_active'] || !password_verify($password, (string)$user['password_hash'])) {
            return [401, ['error' => 'invalid_credentials', 'message' => 'Credenciais inválidas ou conta inativa']];
        }

        // MVP: não há confirmação de identidade nem de e-mail; a conta ativa entra direto.

        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            session_regenerate_id(true);
        }

        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        AuditService::log(
            actorType: 'user',
            actorId: (string)$user['id'],
            action: 'login_success',
            entityType: 'user',
            entityId: (string)$user['id'],
            pdo: $this->pdo
        );

        return [
            200,
            [
                'status' => 'authenticated',
                'user' => [
                    'id' => (int)$user['id'],
                    'username' => $user['username'],
                    'role' => $user['role']
                ],
                'csrf_token' => $_SESSION['csrf_token']
            ]
        ];
    }

    public function logout(): array {
        $userId = $_SESSION['user_id'] ?? null;
        if ($userId) {
            AuditService::log(
                actorType: 'user',
                actorId: (string)$userId,
                action: 'logout',
                entityType: 'user',
                entityId: (string)$userId,
                pdo: $this->pdo
            );
        }
        $_SESSION = [];
        if (PHP_SAPI !== 'cli' && ini_get('session.use_cookies') && !headers_sent()) {
            $params = session_get_cookie_params();
            @setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_destroy();
        }
        return [200, ['status' => 'logged_out']];
    }

    public function getCurrentUser(): ?array {
        if (!isset($_SESSION['user_id'])) {
            return null;
        }

        $stmt = $this->pdo->prepare("SELECT id, username, email, role, is_active, email_verified FROM users WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => (int)$_SESSION['user_id']]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user || !(int)$user['is_active']) {
            $_SESSION = [];
            return null;
        }

        $_SESSION['username'] = $user['username'];
        $_SESSION['role'] = $user['role'];

        return [
            'id'             => (int)$user['id'],
            'email'          => (string)$user['email'],
            // `username` é apenas o identificador interno; nunca é usado como credencial de login.
            'username'       => (string)$user['username'],
            'role'           => (string)$user['role'],
            'email_verified' => (bool)(int)$user['email_verified'],
            'csrf_token'     => $this->getOrCreateCsrfToken()
        ];
    }

    public function requireRole(array|string $allowedRoles): ?array {
        $user = $this->getCurrentUser();
        if (!$user) {
            return [401, ['error' => 'unauthorized', 'message' => 'Autenticação necessária']];
        }
        $allowed = is_array($allowedRoles) ? $allowedRoles : [$allowedRoles];
        if (!in_array($user['role'], $allowed, true)) {
            return [403, ['error' => 'forbidden', 'message' => 'Permissão insuficiente para esta operação']];
        }
        return null;
    }

    public function validateCsrf(?string $token): bool {
        if (!$token || empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            return false;
        }
        return hash_equals($_SESSION['csrf_token'], $token);
    }

    public function requireCsrf(?string $token): ?array {
        if (!$this->validateCsrf($token)) {
            return [403, ['error' => 'invalid_csrf', 'message' => 'Token CSRF ausente ou inválido']];
        }
        return null;
    }

    // ----------------------------------------------------------------
    // Registro público (MVP: conta criada já ativa, sem verificação de e-mail)
    // ----------------------------------------------------------------
    public function register(string $email, string $password, ?string $csrfToken): array {
        if (!$this->validateCsrf($csrfToken)) {
            return [403, ['error' => 'invalid_csrf', 'message' => 'Token CSRF ausente, inválido ou expirado']];
        }

        $ip = self::getClientIp();
        if (!$this->rateLimiter->allow('register_ip', $ip, 5, 3600)) {
            return [429, ['error' => 'too_many_requests', 'message' => 'Muitas solicitações de cadastro. Tente novamente mais tarde.']];
        }

        $email = self::normalizeEmail($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return [400, ['error' => 'invalid_email', 'message' => 'Formato de e-mail inválido']];
        }

        if (strlen($password) < 8) {
            return [400, ['error' => 'weak_password', 'message' => 'A senha deve ter pelo menos 8 caracteres']];
        }

        $stmt = $this->pdo->prepare("SELECT id FROM users WHERE email = :email LIMIT 1");
        $stmt->execute([':email' => $email]);
        if ($stmt->fetch()) {
            return [409, ['error' => 'email_already_registered', 'message' => 'E-mail já cadastrado']];
        }

        $passwordHash = password_hash($password, PASSWORD_BCRYPT);
        $username     = 'user_' . substr(bin2hex(random_bytes(8)), 0, 12);

        $this->pdo->beginTransaction();
        try {
            // MVP: a conta é criada já ativa. Não há confirmação de identidade nem de e-mail.
            $insert = $this->pdo->prepare("
                INSERT INTO users (username, email, password_hash, role, is_active, email_verified)
                VALUES (:username, :email, :pw, 'responsible', 1, 1)
            ");
            $insert->execute([
                ':username' => $username,
                ':email'    => $email,
                ':pw'       => $passwordHash,
            ]);
            $userId = (int)$this->pdo->lastInsertId();

            AuditService::log(
                actorType: 'user',
                actorId:   (string)$userId,
                action:    'register',
                entityType: 'user',
                entityId:  (string)$userId,
                pdo:       $this->pdo
            );

            $this->pdo->commit();

            return [201, [
                'status'  => 'registered',
                'message' => 'Conta criada com sucesso. Faça login para acessar.'
            ]];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log("[AuthService::register] Erro: " . $e->getMessage());
            return [500, ['error' => 'internal_error', 'message' => 'Erro interno ao registrar conta.']];
        }
    }

    // ----------------------------------------------------------------
    // Verificação de e-mail via token (hash SHA-256, uso único e expirável)
    // ----------------------------------------------------------------
    public function verifyEmail(string $token): array {
        $ip = self::getClientIp();
        if (!$this->rateLimiter->allow('verify_ip', $ip, 20, 300)) {
            return [429, ['error' => 'too_many_requests', 'message' => 'Muitas tentativas de verificação. Aguarde alguns minutos.']];
        }

        $token = trim($token);
        if ($token === '') {
            return [404, ['error' => 'invalid_token', 'message' => 'Token de verificação inválido ou expirado']];
        }

        $tokenHash = hash('sha256', $token);
        $nowUtc    = gmdate('Y-m-d H:i:s');

        $upd = $this->pdo->prepare("
            UPDATE users
            SET email_verified = 1,
                email_verification_token = NULL,
                email_verification_expires = NULL
            WHERE email_verification_token = :hash
              AND email_verified = 0
              AND (email_verification_expires IS NULL OR email_verification_expires > :now)
        ");
        $upd->execute([':hash' => $tokenHash, ':now' => $nowUtc]);

        if ($upd->rowCount() !== 1) {
            return [404, ['error' => 'invalid_token', 'message' => 'Token de verificação inválido ou expirado']];
        }

        AuditService::log(
            actorType:  'user',
            actorId:    null,
            action:     'email_verified',
            entityType: 'user',
            entityId:   'verified_by_token',
            pdo:        $this->pdo
        );

        return [200, ['status' => 'verified']];
    }

    // ----------------------------------------------------------------
    // Solicitar reset de senha (resposta neutra; nunca retorna token na API)
    // ----------------------------------------------------------------
    public function requestPasswordReset(string $email): array {
        $ip = self::getClientIp();
        if (!$this->rateLimiter->allow('reset_req_ip', $ip, 5, 300)) {
            return [429, ['error' => 'too_many_requests', 'message' => 'Muitas solicitações de recuperação. Aguarde alguns minutos.']];
        }

        if (!$this->mailer->isConfigured()) {
            return [503, [
                'error'   => 'email_service_unavailable',
                'message' => 'Serviço de envio de e-mail não está configurado neste ambiente. Recuperação de senha indisponível.'
            ]];
        }

        $email = self::normalizeEmail($email);
        if ($email !== '' && !$this->rateLimiter->allow('reset_req_email', $email, 3, 300)) {
            return [200, ['status' => 'reset_requested', 'message' => 'Se o e-mail estiver cadastrado, você receberá instruções de redefinição.']];
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $stmt = $this->pdo->prepare("SELECT id FROM users WHERE email = :email AND is_active = 1 LIMIT 1");
            $stmt->execute([':email' => $email]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($user) {
                $rawToken  = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $rawToken);
                $expires   = gmdate('Y-m-d H:i:s', time() + 3600);

                $upd = $this->pdo->prepare(
                    "UPDATE users SET password_reset_token = :hash, password_reset_expires = :expires WHERE id = :id"
                );
                $upd->execute([':hash' => $tokenHash, ':expires' => $expires, ':id' => (int)$user['id']]);

                $appUrl = rtrim((string)(getenv('APP_URL') ?: 'http://127.0.0.1:8000'), '/');
                $resetUrl = $appUrl . '/login.html?token=' . urlencode($rawToken);
                $this->mailer->send(
                    $email,
                    'Ambiente Seguro (Educacional) — Redefinição de Senha',
                    "Olá,\n\nRecebemos uma solicitação de redefinição de senha. Acesse o link abaixo (válido por 1 hora):\n{$resetUrl}\n\nSe você não solicitou, ignore esta mensagem."
                );
            }
        }

        return [200, ['status' => 'reset_requested', 'message' => 'Se o e-mail estiver cadastrado, você receberá instruções de redefinição.']];
    }

    // ----------------------------------------------------------------
    // Redefinir senha via token de reset (atômico e uso único)
    // ----------------------------------------------------------------
    public function resetPassword(string $token, string $newPassword, ?string $csrfToken): array {
        if (!$this->validateCsrf($csrfToken)) {
            return [403, ['error' => 'invalid_csrf', 'message' => 'Token CSRF ausente, inválido ou expirado']];
        }

        $ip = self::getClientIp();
        if (!$this->rateLimiter->allow('reset_pwd_ip', $ip, 10, 300)) {
            return [429, ['error' => 'too_many_requests', 'message' => 'Muitas tentativas. Aguarde alguns minutos.']];
        }

        $token = trim($token);
        if ($token === '') {
            return [400, ['error' => 'invalid_or_expired_token', 'message' => 'Token inválido ou expirado']];
        }

        if (strlen($newPassword) < 8) {
            return [400, ['error' => 'weak_password', 'message' => 'A senha deve ter pelo menos 8 caracteres']];
        }

        $tokenHash = hash('sha256', $token);
        $nowUtc    = gmdate('Y-m-d H:i:s');
        $newHash   = password_hash($newPassword, PASSWORD_BCRYPT);

        $this->pdo->beginTransaction();
        try {
            $sel = $this->pdo->prepare("
                SELECT id FROM users
                WHERE password_reset_token = :hash
                  AND password_reset_expires > :now
                LIMIT 1
            ");
            $sel->execute([':hash' => $tokenHash, ':now' => $nowUtc]);
            $user = $sel->fetch(PDO::FETCH_ASSOC);

            if (!$user) {
                $this->pdo->rollBack();
                return [400, ['error' => 'invalid_or_expired_token', 'message' => 'Token inválido ou expirado']];
            }

            $upd = $this->pdo->prepare("
                UPDATE users
                SET password_hash = :pw,
                    password_reset_token = NULL,
                    password_reset_expires = NULL
                WHERE id = :id
                  AND password_reset_token = :hash
                  AND password_reset_expires > :now
            ");
            $upd->execute([
                ':pw'   => $newHash,
                ':id'   => (int)$user['id'],
                ':hash' => $tokenHash,
                ':now'  => $nowUtc,
            ]);

            if ($upd->rowCount() !== 1) {
                $this->pdo->rollBack();
                return [400, ['error' => 'invalid_or_expired_token', 'message' => 'Token inválido ou expirado']];
            }

            AuditService::log(
                actorType:  'user',
                actorId:    (string)$user['id'],
                action:     'password_reset',
                entityType: 'user',
                entityId:   (string)$user['id'],
                pdo:        $this->pdo
            );

            $this->pdo->commit();
            return [200, ['status' => 'password_reset']];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log("[AuthService::resetPassword] Erro: " . $e->getMessage());
            return [500, ['error' => 'internal_error', 'message' => 'Erro interno ao redefinir senha.']];
        }
    }

    public function isEmailVerified(int $userId): bool {
        $stmt = $this->pdo->prepare("SELECT email_verified FROM users WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? (bool)(int)$row['email_verified'] : false;
    }
}
