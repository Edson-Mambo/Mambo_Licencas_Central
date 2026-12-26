
<?php

/**
 * MAMBO LICENCAS CENTRAL
 * Autenticação e protecção do painel administrativo.
 */

if (session_status() === PHP_SESSION_NONE) {

    // Configurações de segurança da sessão
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');

    $https = (
        isset($_SERVER['HTTPS']) &&
        $_SERVER['HTTPS'] !== 'off'
    );

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/Mambo_Licencas_Central/',
        'domain' => '',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Strict'
    ]);

    session_name('MAMBO_ADMIN_SESSION');

    session_start();
}

/**
 * Verifica se existe um administrador autenticado.
 */
function adminAutenticado(): bool
{
    return (
        isset($_SESSION['admin_id']) &&
        is_numeric($_SESSION['admin_id']) &&
        (int) $_SESSION['admin_id'] > 0 &&
        isset($_SESSION['admin_email']) &&
        isset($_SESSION['admin_nome'])
    );
}

/**
 * Exige autenticação administrativa.
 */
function exigirAdmin(): void
{
    if (!adminAutenticado()) {

        header('Location: login.php');
        exit;
    }
}

/**
 * Protecção CSRF.
 */
function gerarTokenCSRF(): string
{
    if (empty($_SESSION['admin_csrf'])) {
        $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['admin_csrf'];
}

/**
 * Validação CSRF.
 */
function validarTokenCSRF(?string $token): bool
{
    return (
        is_string($token) &&
        isset($_SESSION['admin_csrf']) &&
        hash_equals($_SESSION['admin_csrf'], $token)
    );
}

/**
 * Termina a sessão administrativa.
 */
function terminarSessaoAdmin(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {

        $params = session_get_cookie_params();

        setcookie(
            session_name(),
            '',
            [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Strict'
            ]
        );
    }

    session_destroy();
}
