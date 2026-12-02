<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../src/Auth/AuthService.php';

use AmbienteSeguro\Auth\AuthService;

$pdo = initIsolatedTestDb();

echo "====================================================\n";
echo "   VALIDAÇÃO DE LOGIN, CSRF & RBAC FLOW (viewer + responsible)\n";
echo "   Banco Isolado: " . getenv('DB_NAME') . "\n";
echo "====================================================\n\n";

$pass = 0;
$fail = 0;

function t(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) {
        echo " [PASS] {$name}\n";
        $pass++;
    } else {
        echo " [FAIL] {$name}\n";
        $fail++;
    }
}

$auth = new AuthService($pdo);

// 1. CSRF Token
$token = $auth->getOrCreateCsrfToken();
t('1. Gera token CSRF válido', is_string($token) && strlen($token) === 64);

// 2. Login sem/com token CSRF inválido deve falhar com 403
[$sCsrfErr] = $auth->login('responsible@test.local', 'TestPass#2026!', 'token_invalido_123');
t('2a. Login rejeita token CSRF incorreto com 403', $sCsrfErr === 403);

[$sCsrfNull] = $auth->login('responsible@test.local', 'TestPass#2026!', null);
t('2b. Login rejeita token CSRF ausente com 403', $sCsrfNull === 403);

// 2c. Login pelo username interno não é aceito (apenas e-mail)
[$sUserAsLogin] = $auth->login('test_responsible', 'TestPass#2026!', $token);
t('2c. Login com username interno é rejeitado (401)', $sUserAsLogin === 401);

// 3. Login como responsible (por e-mail)
[$sLogin, $rLogin] = $auth->login('responsible@test.local', 'TestPass#2026!', $token);
t('3. Login bem-sucedido com CSRF retorna 200 e papel responsible', $sLogin === 200 && $rLogin['user']['role'] === 'responsible');

// 4. Permissões de responsible
t('4a. Responsible permitido em ações de escrita', $auth->requireRole('responsible') === null);
t('4b. Responsible permitido em ações de leitura', $auth->requireRole(['viewer', 'responsible']) === null);
t('4c. Validação CSRF aceita novo token rotacionado', $auth->requireCsrf($rLogin['csrf_token']) === null);
t('4d. Validação CSRF rejeita token antigo após rotação', $auth->requireCsrf($token) !== null);

// 5. Login como viewer
$auth->logout();
$viewerToken = $auth->getOrCreateCsrfToken();
[$sViewer, $rViewer] = $auth->login('viewer@test.local', 'TestPass#2026!', $viewerToken);
t('5a. Login como viewer retorna 200', $sViewer === 200 && $rViewer['user']['role'] === 'viewer');
t('5b. Viewer bloqueado em ações exclusivas de responsible (403)', ($auth->requireRole('responsible')[0] ?? 0) === 403);
t('5c. Viewer permitido em rotas de leitura', $auth->requireRole(['viewer', 'responsible']) === null);

// 6. Confirma que não existem contas *_demo no banco principal nem no de teste
$demoCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE username LIKE '%\\_demo'")->fetchColumn();
t('6. Nenhuma conta *_demo presente na tabela users', $demoCount === 0);

echo "\n----------------------------------------------------\n";
echo "TOTAL: {$pass} passaram, {$fail} falharam.\n";
echo "----------------------------------------------------\n";
if ($fail > 0) {
    exit(1);
}
