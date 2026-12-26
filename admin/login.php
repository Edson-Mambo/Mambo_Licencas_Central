
<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/auth.php';

// Se já estiver autenticado, seguir para o painel.
if (adminAutenticado()) {
    header('Location: dashboard.php');
    exit;
}

$erro = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $email = strtolower(trim($_POST['email'] ?? ''));
    $senha = $_POST['senha'] ?? '';
    $token = $_POST['csrf_token'] ?? '';

    if (!validarTokenCSRF($token)) {

        $erro = 'Sessão inválida. Actualize a página e tente novamente.';

    } elseif (
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        !is_string($senha) ||
        $senha === ''
    ) {

        $erro = 'Email ou palavra-passe inválidos.';

    } else {

        try {

            $pdo = Database::conectar();

            $stmt = $pdo->prepare("
                SELECT id, nome, email, senha_hash, estado
                FROM administradores
                WHERE email = ?
                LIMIT 1
            ");

            $stmt->execute([$email]);

            $admin = $stmt->fetch(PDO::FETCH_ASSOC);

            if (
                !$admin ||
                !password_verify($senha, $admin['senha_hash'])
            ) {

                $erro = 'Email ou palavra-passe incorrectos.';

            } elseif ($admin['estado'] !== 'activo') {

                $erro = 'Esta conta administrativa está bloqueada.';

            } else {

                // Renovar o identificador da sessão.
                session_regenerate_id(true);

                $_SESSION['admin_id'] = (int) $admin['id'];
                $_SESSION['admin_nome'] = $admin['nome'];
                $_SESSION['admin_email'] = $admin['email'];

                // Renovar token CSRF.
                $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));

                // Actualizar último acesso.
                $update = $pdo->prepare("
                    UPDATE administradores
                    SET ultimo_login = UTC_TIMESTAMP()
                    WHERE id = ?
                ");

                $update->execute([(int) $admin['id']]);

                header('Location: dashboard.php');
                exit;
            }

        } catch (Throwable $e) {

            error_log(
                'Erro no login administrativo: ' . $e->getMessage()
            );

            $erro = 'Não foi possível efectuar o login. Tente novamente.';
        }
    }
}

$csrf = gerarTokenCSRF();

?>
<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Login Administrativo | Mambo Licenças Central</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            font-family: Arial, sans-serif;
            background: #101827;
        }

        .login-container {
            width: 100%;
            max-width: 420px;
            padding: 35px;
            background: #ffffff;
            border-radius: 12px;
            box-shadow: 0 15px 45px rgba(0,0,0,.25);
        }

        .logo {
            text-align: center;
            margin-bottom: 25px;
        }

        .logo h1 {
            margin: 0;
            color: #b8860b;
            font-size: 25px;
        }

        .logo p {
            margin-top: 8px;
            color: #64748b;
            font-size: 13px;
        }

        h2 {
            text-align: center;
            color: #1e293b;
            margin-bottom: 25px;
        }

        label {
            display: block;
            margin-bottom: 7px;
            font-weight: bold;
            color: #334155;
        }

        input {
            width: 100%;
            padding: 13px;
            margin-bottom: 18px;
            border: 1px solid #cbd5e1;
            border-radius: 7px;
            font-size: 15px;
        }

        input:focus {
            outline: none;
            border-color: #b8860b;
        }

        button {
            width: 100%;
            padding: 14px;
            border: none;
            border-radius: 7px;
            background: #b8860b;
            color: white;
            font-size: 16px;
            font-weight: bold;
            cursor: pointer;
        }

        button:hover {
            background: #966d08;
        }

        .erro {
            padding: 12px;
            margin-bottom: 18px;
            border-radius: 7px;
            background: #fee2e2;
            color: #991b1b;
            font-size: 14px;
        }

        .footer {
            margin-top: 25px;
            text-align: center;
            color: #94a3b8;
            font-size: 12px;
        }
    </style>
</head>

<body>

<div class="login-container">

    <div class="logo">
        <h1>MAMBO</h1>
        <p>LICENÇAS CENTRAL</p>
    </div>

    <h2>Painel Administrativo</h2>

    <?php if ($erro !== ''): ?>
        <div class="erro">
            <?= htmlspecialchars($erro, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <form method="POST" action="login.php">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>"
        >

        <label for="email">Email</label>

        <input
            type="email"
            id="email"
            name="email"
            value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>"
            placeholder="Introduza o email"
            autocomplete="username"
            required
        >

        <label for="senha">Palavra-passe</label>

        <input
            type="password"
            id="senha"
            name="senha"
            placeholder="Introduza a palavra-passe"
            autocomplete="current-password"
            required
        >

        <button type="submit">
            Entrar no painel
        </button>

    </form>

    <div class="footer">
        Mambo Licenças Central &copy; <?= date('Y') ?>
    </div>

</div>

</body>
</html>
