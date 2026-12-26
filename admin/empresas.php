<?php

declare(strict_types=1);

/**
 * MAMBO LICENCAS CENTRAL
 * Módulo de Gestão de Empresas
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

exigirAdmin();

$pdo = Database::conectar();

$mensagem = '';
$tipoMensagem = 'success';

/**
 * Protecção contra XSS.
 */
function e($valor): string
{
    return htmlspecialchars(
        (string) ($valor ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

/**
 * Redireccionamento após operações.
 */
function redireccionarEmpresas(): void
{
    header('Location: empresas.php');
    exit;
}

/**
 * Processamento dos formulários.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? null;

    if (!validarTokenCSRF($token)) {

        http_response_code(403);
        exit('Pedido inválido. Actualize a página e tente novamente.');
    }

    $acao = $_POST['acao'] ?? '';

    try {

        /**
         * REGISTAR EMPRESA
         */
        if ($acao === 'registar') {

            $nome = trim($_POST['nome_empresa'] ?? '');
            $nuit = trim($_POST['nuit'] ?? '');
            $contacto = trim($_POST['contacto'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $endereco = trim($_POST['endereco'] ?? '');

            if ($nome === '') {
                throw new RuntimeException(
                    'O nome da empresa é obrigatório.'
                );
            }

            if (mb_strlen($nome) > 180) {
                throw new RuntimeException(
                    'O nome da empresa não pode ultrapassar 180 caracteres.'
                );
            }

            if ($nuit !== '' && mb_strlen($nuit) > 30) {
                throw new RuntimeException('NUIT inválido.');
            }

            if ($contacto !== '' && mb_strlen($contacto) > 50) {
                throw new RuntimeException('Contacto demasiado longo.');
            }

            if ($email !== '') {

                if (
                    !filter_var($email, FILTER_VALIDATE_EMAIL) ||
                    mb_strlen($email) > 150
                ) {
                    throw new RuntimeException(
                        'Introduza um endereço de email válido.'
                    );
                }
            }

            $sql = "
                INSERT INTO empresas (
                    nome_empresa,
                    nuit,
                    contacto,
                    email,
                    endereco,
                    estado
                ) VALUES (
                    :nome,
                    :nuit,
                    :contacto,
                    :email,
                    :endereco,
                    'activo'
                )
            ";

            $stmt = $pdo->prepare($sql);

            $stmt->execute([
                ':nome' => $nome,
                ':nuit' => $nuit !== '' ? $nuit : null,
                ':contacto' => $contacto !== '' ? $contacto : null,
                ':email' => $email !== '' ? $email : null,
                ':endereco' => $endereco !== '' ? $endereco : null
            ]);

            $_SESSION['empresas_mensagem'] =
                'Empresa registada com sucesso.';

            $_SESSION['empresas_tipo'] = 'success';

            redireccionarEmpresas();
        }

        /**
         * ALTERAR ESTADO DA EMPRESA
         */
        if ($acao === 'alterar_estado') {

            $empresaId = filter_var(
                $_POST['empresa_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            $estado = $_POST['estado'] ?? '';

            $estadosPermitidos = [
                'activo',
                'suspenso',
                'inactivo'
            ];

            if (!$empresaId || $empresaId <= 0) {
                throw new RuntimeException(
                    'Identificador da empresa inválido.'
                );
            }

            if (!in_array($estado, $estadosPermitidos, true)) {
                throw new RuntimeException(
                    'Estado seleccionado inválido.'
                );
            }

            $stmt = $pdo->prepare("
                UPDATE empresas
                SET estado = :estado
                WHERE id = :id
            ");

            $stmt->execute([
                ':estado' => $estado,
                ':id' => $empresaId
            ]);

            if ($stmt->rowCount() === 0) {

                $verificar = $pdo->prepare(
                    "SELECT id, estado FROM empresas WHERE id = ?"
                );

                $verificar->execute([$empresaId]);

                $empresaExiste = $verificar->fetch();

                if (!$empresaExiste) {
                    throw new RuntimeException(
                        'Empresa não encontrada.'
                    );
                }
            }

            $_SESSION['empresas_mensagem'] =
                'Estado da empresa actualizado com sucesso.';

            $_SESSION['empresas_tipo'] = 'success';

            redireccionarEmpresas();
        }

        throw new RuntimeException('Operação não reconhecida.');

    } catch (RuntimeException $e) {

        $_SESSION['empresas_mensagem'] = $e->getMessage();
        $_SESSION['empresas_tipo'] = 'error';

        redireccionarEmpresas();

    } catch (PDOException $e) {

        error_log($e->getMessage());

        $_SESSION['empresas_mensagem'] =
            'Não foi possível concluir a operação na base de dados.';

        $_SESSION['empresas_tipo'] = 'error';

        redireccionarEmpresas();
    }
}

/**
 * Recuperar mensagens.
 */
if (isset($_SESSION['empresas_mensagem'])) {

    $mensagem = $_SESSION['empresas_mensagem'];
    $tipoMensagem = $_SESSION['empresas_tipo'] ?? 'success';

    unset(
        $_SESSION['empresas_mensagem'],
        $_SESSION['empresas_tipo']
    );
}

/**
 * Pesquisa de empresas.
 */
$pesquisa = trim($_GET['pesquisa'] ?? '');

$sql = "
    SELECT
        id,
        nome_empresa,
        nuit,
        contacto,
        email,
        endereco,
        estado,
        criado_em
    FROM empresas
";

$params = [];

if ($pesquisa !== '') {

    $sql .= "
        WHERE
            nome_empresa LIKE :pesquisa
            OR nuit LIKE :pesquisa
            OR contacto LIKE :pesquisa
            OR email LIKE :pesquisa
    ";

    $params[':pesquisa'] = '%' . $pesquisa . '%';
}

$sql .= " ORDER BY criado_em DESC, id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$empresas = $stmt->fetchAll();

/**
 * Indicadores.
 */
$indicadores = $pdo->query("
    SELECT
        COUNT(*) AS total,
        SUM(estado = 'activo') AS activos,
        SUM(estado = 'suspenso') AS suspensos,
        SUM(estado = 'inactivo') AS inactivos
    FROM empresas
")->fetch();

$tokenCSRF = gerarTokenCSRF();

?>

<!DOCTYPE html>
<html lang="pt">
<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Gestão de Empresas | Mambo Licenças Central</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, Helvetica, sans-serif;
    background: #f3f5f9;
    color: #263247;
}

.topbar {
    background: #17243a;
    color: white;
    padding: 20px 30px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
}

.topbar h1 {
    margin: 0;
    font-size: 21px;
}

.topbar a {
    color: white;
    text-decoration: none;
    background: #344761;
    padding: 10px 15px;
    border-radius: 7px;
    font-size: 13px;
}

.container {
    max-width: 1450px;
    margin: 30px auto;
    padding: 0 20px;
}

.subtitle {
    color: #718096;
    margin-top: 7px;
}

.cards {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 18px;
    margin: 25px 0;
}

.card {
    background: white;
    padding: 22px;
    border-radius: 10px;
    box-shadow: 0 2px 8px rgba(0,0,0,.04);
}

.card span {
    display: block;
    color: #718096;
    font-size: 13px;
}

.card strong {
    display: block;
    font-size: 27px;
    margin-top: 10px;
}

.panel {
    background: white;
    border-radius: 10px;
    padding: 25px;
    margin-bottom: 25px;
    box-shadow: 0 2px 8px rgba(0,0,0,.04);
}

.panel h2 {
    margin-top: 0;
    font-size: 19px;
}

.form-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 16px;
}

.field {
    display: flex;
    flex-direction: column;
    gap: 7px;
}

.field.full {
    grid-column: 1 / -1;
}

label {
    font-size: 13px;
    font-weight: bold;
}

input, textarea, select {
    width: 100%;
    padding: 11px;
    border: 1px solid #dce2ea;
    border-radius: 6px;
    font-size: 14px;
    background: white;
}

textarea {
    min-height: 75px;
    resize: vertical;
}

button {
    border: none;
    cursor: pointer;
    border-radius: 6px;
    padding: 11px 17px;
    font-weight: bold;
}

.btn-primary {
    background: #1e65c1;
    color: white;
}

.btn-primary:hover {
    background: #174f99;
}

.btn-update {
    background: #344761;
    color: white;
    padding: 9px 12px;
    font-size: 12px;
}

.search-form {
    display: flex;
    gap: 10px;
    margin-bottom: 20px;
}

.search-form input {
    max-width: 400px;
}

.table-wrapper {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 850px;
}

th, td {
    padding: 13px 12px;
    text-align: left;
    border-bottom: 1px solid #edf0f4;
    font-size: 13px;
}

th {
    background: #f7f9fc;
    color: #59677c;
}

.status {
    display: inline-block;
    padding: 5px 9px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: bold;
}

.activo {
    background: #dcfce7;
    color: #166534;
}

.suspenso {
    background: #fef3c7;
    color: #92400e;
}

.inactivo {
    background: #fee2e2;
    color: #991b1b;
}

.estado-form {
    display: flex;
    align-items: center;
    gap: 6px;
}

.estado-form select {
    min-width: 115px;
    padding: 8px;
}

.alert {
    padding: 14px;
    border-radius: 7px;
    margin-bottom: 20px;
    font-size: 14px;
}

.alert.success {
    background: #dcfce7;
    color: #166534;
}

.alert.error {
    background: #fee2e2;
    color: #991b1b;
}

.empty {
    padding: 25px;
    text-align: center;
    color: #718096;
}

@media(max-width: 850px) {

    .cards {
        grid-template-columns: repeat(2, 1fr);
    }

}

@media(max-width: 550px) {

    .cards {
        grid-template-columns: 1fr 1fr;
        gap: 10px;
    }

    .container {
        padding: 0 12px;
    }

    .panel {
        padding: 16px;
    }

    .form-grid {
        grid-template-columns: 1fr;
    }

    .field.full {
        grid-column: auto;
    }

    .topbar {
        padding: 16px;
    }

}

</style>

</head>

<body>

<header class="topbar">

    <h1>MAMBO | Gestão de Empresas</h1>

    <a href="dashboard.php">Voltar ao Dashboard</a>

</header>

<main class="container">

    <h2>Empresas Clientes</h2>

    <p class="subtitle">
        Registo, consulta e gestão das empresas que utilizam o Mambo POS.
    </p>

    <?php if ($mensagem !== ''): ?>

        <div class="alert <?= e($tipoMensagem) ?>">
            <?= e($mensagem) ?>
        </div>

    <?php endif; ?>

    <section class="cards">

        <div class="card">
            <span>Total de empresas</span>
            <strong><?= (int) ($indicadores['total'] ?? 0) ?></strong>
        </div>

        <div class="card">
            <span>Empresas activas</span>
            <strong><?= (int) ($indicadores['activos'] ?? 0) ?></strong>
        </div>

        <div class="card">
            <span>Empresas suspensas</span>
            <strong><?= (int) ($indicadores['suspensos'] ?? 0) ?></strong>
        </div>

        <div class="card">
            <span>Empresas inactivas</span>
            <strong><?= (int) ($indicadores['inactivos'] ?? 0) ?></strong>
        </div>

    </section>

    <section class="panel">

        <h2>Registar nova empresa</h2>

        <form method="POST" action="empresas.php">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($tokenCSRF) ?>"
            >

            <input
                type="hidden"
                name="acao"
                value="registar"
            >

            <div class="form-grid">

                <div class="field">
                    <label>Nome da empresa *</label>
                    <input
                        type="text"
                        name="nome_empresa"
                        maxlength="180"
                        required
                        placeholder="Nome da empresa"
                    >
                </div>

                <div class="field">
                    <label>NUIT</label>
                    <input
                        type="text"
                        name="nuit"
                        maxlength="30"
                        placeholder="Número de identificação fiscal"
                    >
                </div>

                <div class="field">
                    <label>Contacto</label>
                    <input
                        type="text"
                        name="contacto"
                        maxlength="50"
                        placeholder="+258..."
                    >
                </div>

                <div class="field">
                    <label>Email</label>
                    <input
                        type="email"
                        name="email"
                        maxlength="150"
                        placeholder="empresa@email.com"
                    >
                </div>

                <div class="field full">
                    <label>Endereço</label>
                    <textarea
                        name="endereco"
                        placeholder="Morada da empresa"
                    ></textarea>
                </div>

                <div class="field full">

                    <button
                        type="submit"
                        class="btn-primary"
                    >
                        Registar Empresa
                    </button>

                </div>

            </div>

        </form>

    </section>

    <section class="panel">

        <h2>Empresas registadas</h2>

        <form method="GET" class="search-form">

            <input
                type="search"
                name="pesquisa"
                value="<?= e($pesquisa) ?>"
                placeholder="Pesquisar por nome, NUIT, contacto ou email..."
            >

            <button class="btn-primary" type="submit">
                Pesquisar
            </button>

            <?php if ($pesquisa !== ''): ?>

                <a href="empresas.php"
                   style="padding:11px;text-decoration:none;color:#344761;">
                    Limpar
                </a>

            <?php endif; ?>

        </form>

        <div class="table-wrapper">

            <table>

                <thead>

                    <tr>
                        <th>ID</th>
                        <th>Empresa</th>
                        <th>NUIT</th>
                        <th>Contacto</th>
                        <th>Email</th>
                        <th>Estado</th>
                        <th>Registada em</th>
                        <th>Gestão</th>
                    </tr>

                </thead>

                <tbody>

                <?php if (count($empresas) > 0): ?>

                    <?php foreach ($empresas as $empresa): ?>

                        <tr>

                            <td><?= (int) $empresa['id'] ?></td>

                            <td>
                                <strong>
                                    <?= e($empresa['nome_empresa']) ?>
                                </strong>
                            </td>

                            <td><?= e($empresa['nuit'] ?: '-') ?></td>

                            <td><?= e($empresa['contacto'] ?: '-') ?></td>

                            <td><?= e($empresa['email'] ?: '-') ?></td>

                            <td>
                                <span class="status <?= e($empresa['estado']) ?>">
                                    <?= e(ucfirst($empresa['estado'] ?? '')) ?>
                                </span>
                            </td>

                            <td>
                                <?= e($empresa['criado_em']) ?>
                            </td>

                            <td>

                                <form
                                    method="POST"
                                    action="empresas.php"
                                    class="estado-form"
                                >

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= e($tokenCSRF) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="acao"
                                        value="alterar_estado"
                                    >

                                    <input
                                        type="hidden"
                                        name="empresa_id"
                                        value="<?= (int) $empresa['id'] ?>"
                                    >

                                    <select name="estado">

                                        <option
                                            value="activo"
                                            <?= $empresa['estado'] === 'activo' ? 'selected' : '' ?>
                                        >
                                            Activo
                                        </option>

                                        <option
                                            value="suspenso"
                                            <?= $empresa['estado'] === 'suspenso' ? 'selected' : '' ?>
                                        >
                                            Suspenso
                                        </option>

                                        <option
                                            value="inactivo"
                                            <?= $empresa['estado'] === 'inactivo' ? 'selected' : '' ?>
                                        >
                                            Inactivo
                                        </option>

                                    </select>

                                    <button
                                        type="submit"
                                        class="btn-update"
                                    >
                                        Guardar
                                    </button>

                                </form>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="8" class="empty">
                            Nenhuma empresa encontrada.
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

        <p class="subtitle">
            Empresas encontradas: <?= count($empresas) ?>
        </p>

    </section>

</main>

</body>
</html>
