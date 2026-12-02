<?php
declare(strict_types=1);

/**
 * Testes de autenticação por E-MAIL e senha (banco isolado SQLite em memória).
 *
 * Cobre a matriz exigida pelo roteiro:
 *  - cadastro válido; e-mail inválido; e-mail duplicado; senha inválida;
 *  - login correto; login com senha incorreta;
 *  - bloqueio de conta inativa;
 *  - MVP: cadastro cria conta já ativa e verificada, sem e-mail de confirmação;
 *  - reset de senha com token válido, expirado e já utilizado;
 *  - token nunca aparece na resposta da API;
 *  - CSRF ausente/inválido rejeitado;
 *  - rate limit exercido;
 *  - isolamento entre usuários.
 */

require_once __DIR__ . '/../src/Services/AuditService.php';
require_once __DIR__ . '/../src/Services/MailerInterface.php';
require_once __DIR__ . '/../src/Services/RateLimiter.php';
require_once __DIR__ . '/../src/Auth/AuthService.php';

use AmbienteSeguro\Auth\AuthService;
use AmbienteSeguro\Services\MailerInterface;
use AmbienteSeguro\Services\RateLimiter;

$passed = 0;
$failed = 0;

function assertEq($actual, $expected, string $label): void {
    global $passed, $failed;
    if ($actual === $expected) {
        $passed++;
    } else {
        $failed++;
        echo "[FAIL] {$label}: esperado " . var_export($expected, true) . ", obtido " . var_export($actual, true) . "\n";
    }
}

function assertTrue(bool $cond, string $label): void {
    assertEq($cond, true, $label);
}

/** Procura recursivamente um valor textual em qualquer parte de um array/objeto. */
function containsValueDeep($haystack, string $needle): bool {
    if (is_array($haystack)) {
        foreach ($haystack as $v) {
            if (containsValueDeep($v, $needle)) {
                return true;
            }
        }
        return false;
    }
    if (is_object($haystack)) {
        return containsValueDeep((array)$haystack, $needle);
    }
    return is_string($haystack) && $needle !== '' && str_contains($haystack, $needle);
}

function makePdo(): PDO {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("
        CREATE TABLE users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL UNIQUE,
            email TEXT NOT NULL DEFAULT '',
            email_verified INTEGER NOT NULL DEFAULT 0,
            email_verification_token TEXT NULL,
            email_verification_expires TEXT NULL,
            password_reset_token TEXT NULL,
            password_reset_expires TEXT NULL,
            password_hash TEXT NOT NULL,
            role TEXT NOT NULL,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE rate_limits (
            key_hash TEXT PRIMARY KEY,
            hits INTEGER NOT NULL DEFAULT 1,
            window_start TEXT NOT NULL,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE audit_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            actor_type TEXT NOT NULL,
            actor_id TEXT NULL,
            action TEXT NOT NULL,
            entity_type TEXT NOT NULL,
            entity_id TEXT NOT NULL,
            before_json TEXT NULL,
            after_json TEXT NULL,
            ip_address TEXT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
    ");
    return $pdo;
}

/** Mailer de teste que grava os e-mails em memória (sem envio real). */
final class CapturingMailer implements MailerInterface {
    public array $sent = [];
    public function isConfigured(): bool { return true; }
    public function send(string $toEmail, string $subject, string $bodyText): bool {
        $this->sent[] = ['to' => $toEmail, 'subject' => $subject, 'body' => $bodyText];
        return true;
    }
}

function extractTokenFromBody(string $body): string {
    if (preg_match('/token=([a-f0-9]{64})/', $body, $m)) {
        return $m[1];
    }
    return '';
}

$pdo     = makePdo();
$mailer  = new CapturingMailer();
$limiter = new RateLimiter($pdo);
$auth    = new AuthService($pdo, $mailer, $limiter);

// =========================================================================
// 1. Cadastro
// =========================================================================
$csrf = $auth->getOrCreateCsrfToken();

// 1a. CSRF ausente/inválido rejeitado
[$noCsrfCode] = $auth->register('a@example.com', 'StrongPass#123', null);
assertEq($noCsrfCode, 403, 'Cadastro sem CSRF é rejeitado com 403');
[$badCsrfCode] = $auth->register('a@example.com', 'StrongPass#123', 'token_errado');
assertEq($badCsrfCode, 403, 'Cadastro com CSRF inválido é rejeitado com 403');

// 1b. E-mail inválido
[$badEmailCode] = $auth->register('nao-e-email', 'StrongPass#123', $csrf);
assertEq($badEmailCode, 400, 'Cadastro com e-mail inválido retorna 400');

// 1c. Senha fraca
[$weakPwdCode] = $auth->register('weak@example.com', '123', $csrf);
assertEq($weakPwdCode, 400, 'Cadastro com senha fraca retorna 400');

// 1d. Cadastro válido
[$okCode, $okResp] = $auth->register('UserA@Example.com', 'StrongPass#123', $csrf);
assertEq($okCode, 201, 'Cadastro válido retorna 201');
assertEq($okResp['status'], 'registered', 'Resposta de cadastro com status=registered');
assertTrue(!containsValueDeep($okResp, 'token='), 'Resposta de cadastro não contém link/token de verificação');

// E-mail normalizado (minúsculas) foi persistido
$rowA = $pdo->query("SELECT * FROM users WHERE email = 'usera@example.com'")->fetch(PDO::FETCH_ASSOC);
assertTrue($rowA !== false && $rowA !== null, 'E-mail foi normalizado para minúsculas no cadastro');
// MVP: a conta nasce ativa e verificada; nenhum e-mail de verificação é enviado.
assertEq((int)$rowA['email_verified'], 1, 'Conta criada já marcada como verificada (MVP)');
assertEq((int)$rowA['is_active'], 1, 'Conta criada já ativa (MVP)');
assertEq(count($mailer->sent), 0, 'Cadastro não envia e-mail de verificação');

// 1e. E-mail duplicado (mesma caixa, capitalização diferente)
[$dupCode] = $auth->register('usera@example.com', 'StrongPass#123', $csrf);
assertEq($dupCode, 409, 'Cadastro com e-mail duplicado retorna 409');

// =========================================================================
// 2. Login
// =========================================================================
$csrf = $auth->getOrCreateCsrfToken();

// 2a. MVP: a conta recém-criada entra direto (sem confirmação de e-mail)
[$immediateCode, $immediateResp] = $auth->login('usera@example.com', 'StrongPass#123', $csrf);
assertEq($immediateCode, 200, 'Login imediato após cadastro funciona (sem verificação de e-mail)');
assertEq($immediateResp['status'], 'authenticated', 'Login imediato retorna status=authenticated');

// 2b. CSRF ausente no login
[$loginNoCsrf] = $auth->login('usera@example.com', 'StrongPass#123', null);
assertEq($loginNoCsrf, 403, 'Login sem CSRF é rejeitado com 403');

// 2c. Senha incorreta (o login bem-sucedido acima rotaciona o CSRF: reobtém o token)
$csrf = $auth->getOrCreateCsrfToken();
[$wrongPwdCode] = $auth->login('usera@example.com', 'SenhaErrada#999', $csrf);
assertEq($wrongPwdCode, 401, 'Login com senha incorreta retorna 401');

// 2e. Login correto (via e-mail normalizado)
$csrf = $auth->getOrCreateCsrfToken();
[$loginCode, $loginResp] = $auth->login('USERA@example.com', 'StrongPass#123', $csrf);
assertEq($loginCode, 200, 'Login com e-mail e senha corretos retorna 200');
assertEq($loginResp['status'], 'authenticated', 'Login retorna status=authenticated');
assertTrue(!containsValueDeep($loginResp, 'password_hash'), 'Resposta de login não expõe hash de senha');
assertTrue(!containsValueDeep($loginResp, 'token='), 'Resposta de login não expõe tokens');

// 2f. Username interno NÃO é aceito como credencial
$csrf = $auth->getOrCreateCsrfToken();
$rowUsername = (string)$rowA['username'];
[$userAsLoginCode] = $auth->login($rowUsername, 'StrongPass#123', $csrf);
assertEq($userAsLoginCode, 401, 'Login usando o username interno é rejeitado (401)');

// 2g. Conta inativa é bloqueada
$pdo->exec("UPDATE users SET is_active = 0 WHERE email = 'usera@example.com'");
$csrf = $auth->getOrCreateCsrfToken();
[$inactiveCode] = $auth->login('usera@example.com', 'StrongPass#123', $csrf);
assertEq($inactiveCode, 401, 'Login de conta inativa é bloqueado com 401');
$pdo->exec("UPDATE users SET is_active = 1 WHERE email = 'usera@example.com'");

// =========================================================================
// 3. Recuperação de senha (reset)
// =========================================================================
$pdo->exec("DELETE FROM rate_limits");
$csrf = $auth->getOrCreateCsrfToken();

// 4a. Resposta neutra: mesmo texto para e-mail existente e inexistente
[$rstKnownCode, $rstKnownResp] = $auth->requestPasswordReset('usera@example.com');
[$rstUnknownCode, $rstUnknownResp] = $auth->requestPasswordReset('naoexiste@example.com');
assertEq($rstKnownCode, 200, 'Solicitação de reset (e-mail existente) retorna 200');
assertEq($rstUnknownCode, 200, 'Solicitação de reset (e-mail inexistente) retorna 200');
assertEq($rstKnownResp['message'], $rstUnknownResp['message'], 'Resposta de reset é equivalente (anti-enumeração)');
assertTrue(!containsValueDeep($rstKnownResp, 'token='), 'Resposta de reset não expõe token');

$rawResetA = extractTokenFromBody($mailer->sent[count($mailer->sent) - 1]['body'] ?? '');
assertTrue(strlen($rawResetA) === 64, 'E-mail de reset contém token de 64 hex');
$dbResetHash = $pdo->query("SELECT password_reset_token FROM users WHERE email = 'usera@example.com'")->fetchColumn();
assertEq((string)$dbResetHash, hash('sha256', $rawResetA), 'Banco guarda hash SHA-256 do token de reset');

// 4b. Reset com token válido
[$rpOk] = $auth->resetPassword($rawResetA, 'NewStrong#456', $csrf);
assertEq($rpOk, 200, 'Reset de senha com token válido retorna 200');

// 4c. Token de reset é de uso único
[$rpReused] = $auth->resetPassword($rawResetA, 'Another#789', $csrf);
assertEq($rpReused, 400, 'Token de reset não pode ser reutilizado (400)');

// 4d. Token inválido
[$rpInvalid] = $auth->resetPassword(str_repeat('b', 64), 'Another#789', $csrf);
assertEq($rpInvalid, 400, 'Reset com token inválido retorna 400');

// 4e. CSRF obrigatório no reset
[$rpNoCsrf] = $auth->resetPassword(str_repeat('c', 64), 'Another#789', null);
assertEq($rpNoCsrf, 403, 'Reset sem CSRF é rejeitado com 403');

// 4f. Token de reset expirado
$pdo->exec("DELETE FROM rate_limits");
[$rstExpCode] = $auth->requestPasswordReset('usera@example.com');
assertEq($rstExpCode, 200, 'Nova solicitação de reset para testar expiração');
$rawResetExp = extractTokenFromBody($mailer->sent[count($mailer->sent) - 1]['body'] ?? '');
$pdo->exec("UPDATE users SET password_reset_expires = '2020-01-01 00:00:00' WHERE email = 'usera@example.com'");
$csrfExp = $auth->getOrCreateCsrfToken();
[$rpExpired] = $auth->resetPassword($rawResetExp, 'YetAnother#101', $csrfExp);
assertEq($rpExpired, 400, 'Reset com token expirado retorna 400');

// 4g. A senha realmente mudou: login com a nova senha funciona
$csrfNew = $auth->getOrCreateCsrfToken();
[$loginNewPwd] = $auth->login('usera@example.com', 'NewStrong#456', $csrfNew);
assertEq($loginNewPwd, 200, 'Login funciona com a senha redefinida');

// =========================================================================
// 5. Isolamento entre usuários
// =========================================================================
$pdo->exec("DELETE FROM rate_limits");
$csrf = $auth->getOrCreateCsrfToken();
[$regC] = $auth->register('userc@example.com', 'StrongPass#123', $csrf);
assertEq($regC, 201, 'Cadastro de userC para teste de isolamento');

// Reset de senha do userC NÃO altera a conta do userA
$pdo->exec("DELETE FROM rate_limits");
$auth->requestPasswordReset('userc@example.com');
$rawResetC = extractTokenFromBody($mailer->sent[count($mailer->sent) - 1]['body'] ?? '');
$csrfIso = $auth->getOrCreateCsrfToken();
[$rpC] = $auth->resetPassword($rawResetC, 'UserC#Password9', $csrfIso);
assertEq($rpC, 200, 'Reset de senha do userC é aplicado');

// userA mantém a senha anterior
$csrfA = $auth->getOrCreateCsrfToken();
[$loginAAgain] = $auth->login('usera@example.com', 'NewStrong#456', $csrfA);
assertEq($loginAAgain, 200, 'Senha do userA permanece intacta após reset do userC');

// senha do userC não vale para o userA
$csrfX = $auth->getOrCreateCsrfToken();
[$crossLogin] = $auth->login('usera@example.com', 'UserC#Password9', $csrfX);
assertEq($crossLogin, 401, 'Senha de outro usuário não autentica a conta alheia');

// =========================================================================
// 6. Rate limit exercido (cadastro)
// =========================================================================
$pdo->exec("DELETE FROM rate_limits");
$limited = false;
for ($i = 0; $i < 8; $i++) {
    $c = $auth->getOrCreateCsrfToken();
    [$code] = $auth->register("lim{$i}@example.com", 'StrongPass#123', $c);
    if ($code === 429) {
        $limited = true;
        break;
    }
}
assertTrue($limited, 'Rate limit de cadastro é exercido (retorna 429)');

echo "\n----------------------------------------------------\n";
echo "RESULTADO (auth por e-mail): {$passed} passaram, {$failed} falharam.\n";
echo "----------------------------------------------------\n";
exit($failed > 0 ? 1 : 0);
