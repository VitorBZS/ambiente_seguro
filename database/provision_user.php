<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Este script deve ser executado apenas via CLI.\n");
    exit(1);
}

require_once __DIR__ . '/../src/Config/Database.php';

use AmbienteSeguro\Config\Database;

Database::loadEnv();

$username = trim((string)($argv[1] ?? (getenv('APP_ADMIN_USER') ?: '')));
$password = (string)($argv[2] ?? (getenv('APP_ADMIN_PASSWORD') ?: ''));
$role     = trim((string)($argv[3] ?? 'responsible'));

if ($username === '' || $password === '') {
    fwrite(STDERR, "Uso: php database/provision_user.php <username> <password> [responsible|viewer]\n");
    fwrite(STDERR, "Ou defina APP_ADMIN_USER e APP_ADMIN_PASSWORD no ambiente.\n");
    exit(1);
}

if (!preg_match('/^[a-zA-Z0-9_.-]{3,50}$/', $username)) {
    fwrite(STDERR, "Username inválido (3-50 caracteres alfanuméricos, _, ., -).\n");
    exit(1);
}

if (strlen($password) < 8) {
    fwrite(STDERR, "A senha deve ter no mínimo 8 caracteres.\n");
    exit(1);
}

if (!in_array($role, ['responsible', 'viewer'], true)) {
    fwrite(STDERR, "Papel inválido. Valores permitidos: responsible, viewer.\n");
    exit(1);
}

try {
    $pdo = Database::getConnection();
    $hash = password_hash($password, PASSWORD_BCRYPT);

    $pdo->beginTransaction();

    $email = str_contains($username, '@') ? $username : "{$username}@local.invalid";

    $stmt = $pdo->prepare("
        INSERT INTO users (username, email, email_verified, password_hash, role, is_active)
        VALUES (:username, :email, 1, :password_hash, :role, 1)
        ON DUPLICATE KEY UPDATE
            email = VALUES(email),
            email_verified = 1,
            password_hash = VALUES(password_hash),
            role = VALUES(role),
            is_active = 1
    ");
    $stmt->execute([
        ':username' => $username,
        ':email' => $email,
        ':password_hash' => $hash,
        ':role' => $role,
    ]);

    $pdo->commit();
    echo "[OK] Conta única '{$username}' provisionada com papel '{$role}' e demais contas desativadas.\n";
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "[ERRO] " . $e->getMessage() . "\n");
    exit(1);
}
