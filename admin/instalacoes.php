<?php

declare(strict_types=1);

/**
 * MAMBO LICENCAS CENTRAL
 * Modulo de Gestao de Instalacoes
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

exigirAdmin();

$pdo = Database::conectar();

function eInstalacoes($valor): string
{
    return htmlspecialchars(
        (string) ($valor ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function redireccionarInstalacoes(): void
{
    header('Location: instalacoes.php');
    exit;
}

$mensagem = '';
$tipoMensagem = 'success';
$chaveGerada = null;
$codigoGerado = null;

/**
 * Impedir cache de dados sensiveis.
 */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

/**
 * Processamento dos formularios.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? null;

    if (!validarTokenCSRF($token)) {
        http_response_code(403);
        exit('Pedido invalido. Actualize a pagina e tente novamente.');
    }

    $acao = $_POST['acao'] ?? '';

    try {

        /**
         * REGISTAR NOVA INSTALACAO
         */
        if ($acao === 'registar') {

            $empresaId = filter_var(
                $_POST['empresa_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            $computador = trim($_POST['nome_computador'] ?? '');
            $sistemaOperativo = trim($_POST['sistema_operativo'] ?? '');
            $versao = trim($_POST['versao_sistema'] ?? '');

            if (!$empresaId || $empresaId <= 0) {
                throw new RuntimeException('Seleccione uma empresa valida.');
            }

            if ($computador === '' || mb_strlen($computador) > 150) {
                throw new RuntimeException(
                    'O nome do computador e obrigatorio e deve ter ate 150 caracteres.'
                );
            }

            if ($sistemaOperativo === '' || mb_strlen($sistemaOperativo) > 100) {
                throw new RuntimeException(
                    'Indique um sistema operativo valido.'
                );
            }

            if ($versao === '' || mb_strlen($versao) > 50) {
                throw new RuntimeException(
                    'Indique uma versao valida, ate 50 caracteres.'
                );
            }

            /**
             * Confirmar que a empresa existe e esta activa.
             */
            $stmtEmpresa = $pdo->prepare("
                SELECT id
                FROM empresas
                WHERE id = ?
                  AND estado = 'activo'
                LIMIT 1
            ");

            $stmtEmpresa->execute([$empresaId]);

            if (!$stmtEmpresa->fetch()) {
                throw new RuntimeException(
                    'A empresa seleccionada nao existe ou nao esta activa.'
                );
            }

            /**
             * Gerar codigo unico da instalacao.
             */
            do {
                $codigoInstalacao = 'M95-' . strtoupper(
                    bin2hex(random_bytes(10))
                );

                $verificarCodigo = $pdo->prepare("
                    SELECT id
                    FROM instalacoes
                    WHERE codigo_instalacao = ?
                    LIMIT 1
                ");

                $verificarCodigo->execute([$codigoInstalacao]);

            } while ($verificarCodigo->fetch());

            /**
             * Gerar chave API forte.
             * A chave original nao sera guardada na base de dados.
             */
            $chaveApi = bin2hex(random_bytes(32));

            $chaveApiHash = hash('sha256', $chaveApi);

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                INSERT INTO instalacoes (
                    empresa_id,
                    codigo_instalacao,
                    chave_api_hash,
                    nome_computador,
                    sistema_operativo,
                    versao_sistema,
                    estado
                ) VALUES (
                    :empresa_id,
                    :codigo,
                    :chave_hash,
                    :computador,
                    :sistema,
                    :versao,
                    'activa'
                )
            ");

            $stmt->execute([
                ':empresa_id' => $empresaId,
                ':codigo' => $codigoInstalacao,
                ':chave_hash' => $chaveApiHash,
                ':computador' => $computador,
                ':sistema' => $sistemaOperativo,
                ':versao' => $versao
            ]);

            $pdo->commit();

            /**
             * Guardar temporariamente na sessao para
             * apresentar a chave uma unica vez.
             */
            $_SESSION['instalacoes_mensagem'] =
                'Instalacao registada com sucesso.';

            $_SESSION['instalacoes_tipo'] = 'success';

            $_SESSION['instalacoes_chave_gerada'] = $chaveApi;
            $_SESSION['instalacoes_codigo_gerado'] = $codigoInstalacao;

            redireccionarInstalacoes();
        }

        /**
         * ALTERAR ESTADO DA INSTALACAO
         */
        if ($acao === 'alterar_estado') {

            $instalacaoId = filter_var(
                $_POST['instalacao_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            $estado = $_POST['estado'] ?? '';

            $estadosPermitidos = [
                'activa',
                'suspensa',
                'bloqueada'
            ];

            if (!$instalacaoId || $instalacaoId <= 0) {
                throw new RuntimeException(
                    'Identificador da instalacao invalido.'
                );
            }

            if (!in_array($estado, $estadosPermitidos, true)) {
                throw new RuntimeException(
                    'Estado seleccionado invalido.'
                );
            }

            $stmt = $pdo->prepare("
                UPDATE instalacoes
                SET estado = :estado
                WHERE id = :id
            ");

            $stmt->execute([
                ':estado' => $estado,
                ':id' => $instalacaoId
            ]);

            if ($stmt->rowCount() === 0) {

                $verificar = $pdo->prepare("
                    SELECT id
                    FROM instalacoes
                    WHERE id = ?
                ");

                $verificar->execute([$instalacaoId]);

                if (!$verificar->fetch()) {
                    throw new RuntimeException(
                        'Instalacao nao encontrada.'
                    );
                }
            }

            $_SESSION['instalacoes_mensagem'] =
                'Estado da instalacao actualizado com sucesso.';

            $_SESSION['instalacoes_tipo'] = 'success';

            redireccionarInstalacoes();
        }

        /**
         * GUARDAR ENDERECO TAILSCALE DO BACK OFFICE
         */
        if ($acao === 'guardar_ip_tailscale') {

            $instalacaoId = filter_var(
                $_POST['instalacao_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            $ipTailscale = trim($_POST['ip_tailscale'] ?? '');

            if (!$instalacaoId || $instalacaoId <= 0) {
                throw new RuntimeException('Identificador da instalacao invalido.');
            }

            if ($ipTailscale !== '') {
                if (filter_var($ipTailscale, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                    throw new RuntimeException('Indique um endereco IPv4 Tailscale valido.');
                }

                $partesIp = array_map('intval', explode('.', $ipTailscale));

                if ((int) $partesIp[0] !== 100 || $partesIp[1] < 64 || $partesIp[1] > 127) {
                    throw new RuntimeException('O endereco deve pertencer a rede privada Tailscale (100.64.0.0/10).');
                }
            }

            $stmt = $pdo->prepare(
                "UPDATE instalacoes SET ip_tailscale = ? WHERE id = ?"
            );
            $stmt->execute([$ipTailscale !== '' ? $ipTailscale : null, $instalacaoId]);

            if ($stmt->rowCount() === 0) {
                $verificar = $pdo->prepare("SELECT id FROM instalacoes WHERE id = ?");
                $verificar->execute([$instalacaoId]);

                if (!$verificar->fetch()) {
                    throw new RuntimeException('Instalacao nao encontrada.');
                }
            }

            $_SESSION['instalacoes_mensagem'] = 'Endereco Tailscale actualizado com sucesso.';
            $_SESSION['instalacoes_tipo'] = 'success';

            redireccionarInstalacoes();
        }
        throw new RuntimeException('Operacao nao reconhecida.');

    } catch (RuntimeException $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $_SESSION['instalacoes_mensagem'] = $e->getMessage();
        $_SESSION['instalacoes_tipo'] = 'error';

        redireccionarInstalacoes();

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log(
            'Erro no modulo de instalacoes: ' . $e->getMessage()
        );

        $_SESSION['instalacoes_mensagem'] =
            'Nao foi possivel concluir a operacao. Verifique os registos do servidor.';

        $_SESSION['instalacoes_tipo'] = 'error';

        redireccionarInstalacoes();
    }
}

/**
 * Recuperar mensagens e chave gerada.
 */
if (isset($_SESSION['instalacoes_mensagem'])) {

    $mensagem = $_SESSION['instalacoes_mensagem'];
    $tipoMensagem = $_SESSION['instalacoes_tipo'] ?? 'success';

    unset(
        $_SESSION['instalacoes_mensagem'],
        $_SESSION['instalacoes_tipo']
    );
}

if (isset($_SESSION['instalacoes_chave_gerada'])) {

    $chaveGerada = $_SESSION['instalacoes_chave_gerada'];
    $codigoGerado = $_SESSION['instalacoes_codigo_gerado'] ?? '';

    unset(
        $_SESSION['instalacoes_chave_gerada'],
        $_SESSION['instalacoes_codigo_gerado']
    );
}

/**
 * Empresas activas para o formulario.
 */
$empresas = $pdo->query("
    SELECT id, nome_empresa
    FROM empresas
    WHERE estado = 'activo'
    ORDER BY nome_empresa ASC
")->fetchAll();

/**
 * Pesquisa de instalacoes.
 */
$pesquisa = trim($_GET['pesquisa'] ?? '');

$sql = "
    SELECT
        i.id,
        i.empresa_id,
        i.codigo_instalacao,
        i.nome_computador,
        i.ip_tailscale,
        i.sistema_operativo,
        i.versao_sistema,
        i.ultima_conexao,
        i.estado,
        i.criado_em,
        e.nome_empresa
    FROM instalacoes i
    INNER JOIN empresas e ON e.id = i.empresa_id
";

$params = [];

if ($pesquisa !== '') {

    $sql .= "
        WHERE
            i.codigo_instalacao LIKE :pesquisa
            OR i.nome_computador LIKE :pesquisa
            OR i.sistema_operativo LIKE :pesquisa
            OR e.nome_empresa LIKE :pesquisa
    ";

    $params[':pesquisa'] = '%' . $pesquisa . '%';
}

$sql .= " ORDER BY i.criado_em DESC, i.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$instalacoes = $stmt->fetchAll();

/**
 * Indicadores.
 */
$indicadores = $pdo->query("
    SELECT
        COUNT(*) AS total,
        SUM(estado = 'activa') AS activas,
        SUM(estado = 'suspensa') AS suspensas,
        SUM(estado = 'bloqueada') AS bloqueadas
    FROM instalacoes
")->fetch();

$tokenCSRF = gerarTokenCSRF();

?>

<!DOCTYPE html>
<html lang="pt">
<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Gestao de Instalacoes | Mambo Licencas Central</title>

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

input, select {
    width: 100%;
    padding: 11px;
    border: 1px solid #dce2ea;
    border-radius: 6px;
    font-size: 14px;
    background: white;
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
    max-width: 450px;
}

.table-wrapper {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 1050px;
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

.activa {
    background: #dcfce7;
    color: #166534;
}

.suspensa {
    background: #fef3c7;
    color: #92400e;
}

.bloqueada {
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

.alert.warning {
    background: #fff7ed;
    color: #9a3412;
}

.secret-box {
    background: #fff7ed;
    border: 1px solid #fed7aa;
    padding: 18px;
    border-radius: 8px;
    margin-bottom: 25px;
}

.secret-box code {
    display: block;
    background: white;
    border: 1px solid #fed7aa;
    padding: 12px;
    margin: 10px 0;
    word-break: break-all;
    font-size: 13px;
}

.secret-box button {
    background: #344761;
    color: white;
    margin-top: 8px;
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

    .search-form {
        flex-wrap: wrap;
    }
}

</style>

</head>

<body>

<header class="topbar">

    <h1>MAMBO | Gestao de Instalacoes</h1>

    <a href="dashboard.php">Voltar ao Dashboard</a>

</header>

<main class="container">

    <h2>Instalacoes dos Clientes</h2>

    <p class="subtitle">
        Registo, autenticacao e controlo dos computadores que utilizam o Mambo POS.
    </p>

    <?php if ($mensagem !== ''): ?>

        <div class="alert <?= eInstalacoes($tipoMensagem) ?>">
            <?= eInstalacoes($mensagem) ?>
        </div>

    <?php endif; ?>

    <?php if ($chaveGerada !== null): ?>

        <section class="secret-box">

            <h2>Credenciais da instalacao</h2>

            <p>
                A instalacao foi criada. Guarde estas credenciais num local seguro.
                A chave API sera apresentada apenas nesta visualizacao.
            </p>

            <strong>Codigo da instalacao</strong>

            <code id="codigoInstalacao">
                <?= eInstalacoes($codigoGerado) ?>
            </code>

            <strong>Chave API</strong>

            <code id="chaveApi">
                <?= eInstalacoes($chaveGerada) ?>
            </code>

            <button type="button" onclick="copiarCredenciais()">
                Copiar credenciais
            </button>

            <p>
                <strong>Importante:</strong>
                nao feche nem actualize esta pagina antes de guardar a chave.
                Nao partilhe esta chave publicamente.
            </p>

        </section>

    <?php endif; ?>

    <section class="cards">

        <div class="card">
            <span>Total de instalacoes</span>
            <strong><?= (int) ($indicadores['total'] ?? 0) ?></strong>
        </div>

        <div class="card">
            <span>Instalacoes activas</span>
            <strong><?= (int) ($indicadores['activas'] ?? 0) ?></strong>
        </div>

        <div class="card">
            <span>Instalacoes suspensas</span>
            <strong><?= (int) ($indicadores['suspensas'] ?? 0) ?></strong>
        </div>

        <div class="card">
            <span>Instalacoes bloqueadas</span>
            <strong><?= (int) ($indicadores['bloqueadas'] ?? 0) ?></strong>
        </div>

    </section>

    <section class="panel">

        <h2>Registar nova instalacao</h2>

        <?php if (count($empresas) > 0): ?>

            <form method="POST" action="instalacoes.php">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= eInstalacoes($tokenCSRF) ?>"
                >

                <input
                    type="hidden"
                    name="acao"
                    value="registar"
                >

                <div class="form-grid">

                    <div class="field">
                        <label>Empresa cliente *</label>

                        <select name="empresa_id" required>

                            <option value="">Seleccione a empresa</option>

                            <?php foreach ($empresas as $empresa): ?>

                                <option value="<?= (int) $empresa['id'] ?>">
                                    <?= eInstalacoes($empresa['nome_empresa']) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>
                    </div>

                    <div class="field">
                        <label>Nome do computador *</label>

                        <input
                            type="text"
                            name="nome_computador"
                            maxlength="150"
                            required
                            placeholder="Ex.: PC-CAIXA-01"
                        >
                    </div>

                    <div class="field">
                        <label>Sistema operativo *</label>

                        <select name="sistema_operativo" required>
                            <option value="">Seleccione</option>
                            <option value="Windows">Windows</option>
                            <option value="Linux">Linux</option>
                            <option value="macOS">macOS</option>
                            <option value="Outro">Outro</option>
                        </select>
                    </div>

                    <div class="field">
                        <label>Versao do sistema *</label>

                        <input
                            type="text"
                            name="versao_sistema"
                            maxlength="50"
                            required
                            value="1.0.0"
                            placeholder="Ex.: 1.0.0"
                        >
                    </div>

                    <div class="field full">

                        <button type="submit" class="btn-primary">
                            Registar Instalacao
                        </button>

                    </div>

                </div>

            </form>

        <?php else: ?>

            <div class="alert warning">
                Nao existem empresas activas. Registe ou active uma empresa
                antes de criar uma instalacao.
            </div>

        <?php endif; ?>

    </section>

    <section class="panel">

        <h2>Instalacoes registadas</h2>

        <form method="GET" class="search-form">

            <input
                type="search"
                name="pesquisa"
                value="<?= eInstalacoes($pesquisa) ?>"
                placeholder="Pesquisar por codigo, empresa ou computador..."
            >

            <button class="btn-primary" type="submit">
                Pesquisar
            </button>

            <?php if ($pesquisa !== ''): ?>

                <a
                    href="instalacoes.php"
                    style="padding:11px;text-decoration:none;color:#344761;"
                >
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
                        <th>Codigo da instalacao</th>
                        <th>Computador</th>
                        <th>Acesso remoto</th>
                        <th>Sistema</th>
                        <th>Versao</th>
                        <th>Estado</th>
                        <th>Ultima conexao</th>
                        <th>Registada em</th>
                        <th>Gestao</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (count($instalacoes) > 0): ?>

                    <?php foreach ($instalacoes as $instalacao): ?>

                        <tr>

                            <td>
                                <?= (int) $instalacao['id'] ?>
                            </td>

                            <td>
                                <strong>
                                    <?= eInstalacoes($instalacao['nome_empresa']) ?>
                                </strong>
                            </td>

                            <td>
                                <?= eInstalacoes($instalacao['codigo_instalacao']) ?>
                            </td>

                            <td>
                                <?= eInstalacoes($instalacao['nome_computador'] ?: '-') ?>
                            </td>

                            <td>
                                <?php
                                $ipRemoto = (string) ($instalacao['ip_tailscale'] ?? '');
                                $ipRemotoValido = filter_var($ipRemoto, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;

                                if ($ipRemotoValido) {
                                    $partesRemoto = array_map('intval', explode('.', $ipRemoto));
                                    $ipRemotoValido = (
                                        (int) $partesRemoto[0] === 100 &&
                                        $partesRemoto[1] >= 64 &&
                                        $partesRemoto[1] <= 127
                                    );
                                }
                                ?>

                                <form method="POST" action="instalacoes.php" style="min-width:190px;">
                                    <input type="hidden" name="csrf_token" value="<?= eInstalacoes($tokenCSRF) ?>">
                                    <input type="hidden" name="acao" value="guardar_ip_tailscale">
                                    <input type="hidden" name="instalacao_id" value="<?= (int) $instalacao['id'] ?>">
                                    <input type="text" name="ip_tailscale" value="<?= eInstalacoes($ipRemoto) ?>" placeholder="Ex.: 100.92.86.116" maxlength="45" style="margin-bottom:7px;">
                                    <button type="submit" class="btn-update">Guardar IP</button>
                                </form>

                                <?php if ($ipRemotoValido && $instalacao['estado'] === 'activa'): ?>
                                    <a href="<?= eInstalacoes('http://' . $ipRemoto . '/Mambo_system_sales_95/client/auth/login.php') ?>"
                                       target="_blank"
                                       rel="noopener noreferrer"
                                       style="display:inline-block;margin-top:8px;background:#167044;color:white;padding:9px 12px;border-radius:6px;text-decoration:none;font-size:12px;font-weight:bold;">
                                        Aceder ao Back Office
                                    </a>
                                <?php elseif ($instalacao['estado'] !== 'activa'): ?>
                                    <small style="display:block;margin-top:7px;color:#92400e;">Instalacao nao activa</small>
                                <?php else: ?>
                                    <small style="display:block;margin-top:7px;color:#718096;">IP ainda nao configurado</small>
                                <?php endif; ?>
                            </td>
                            </td>

                            <td>
                                <?= eInstalacoes($instalacao['sistema_operativo'] ?: '-') ?>
                            </td>

                            <td>
                                <?= eInstalacoes($instalacao['versao_sistema'] ?: '-') ?>
                            </td>

                            <td>
                                <span class="status <?= eInstalacoes($instalacao['estado']) ?>">
                                    <?= eInstalacoes(ucfirst($instalacao['estado'] ?? '')) ?>
                                </span>
                            </td>

                            <td>
                                <?= eInstalacoes($instalacao['ultima_conexao'] ?: 'Nunca conectou') ?>
                            </td>

                            <td>
                                <?= eInstalacoes($instalacao['criado_em']) ?>
                            </td>

                            <td>

                                <form
                                    method="POST"
                                    action="instalacoes.php"
                                    class="estado-form"
                                >

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= eInstalacoes($tokenCSRF) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="acao"
                                        value="alterar_estado"
                                    >

                                    <input
                                        type="hidden"
                                        name="instalacao_id"
                                        value="<?= (int) $instalacao['id'] ?>"
                                    >

                                    <select name="estado">

                                        <option
                                            value="activa"
                                            <?= $instalacao['estado'] === 'activa' ? 'selected' : '' ?>
                                        >
                                            Activa
                                        </option>

                                        <option
                                            value="suspensa"
                                            <?= $instalacao['estado'] === 'suspensa' ? 'selected' : '' ?>
                                        >
                                            Suspensa
                                        </option>

                                        <option
                                            value="bloqueada"
                                            <?= $instalacao['estado'] === 'bloqueada' ? 'selected' : '' ?>
                                        >
                                            Bloqueada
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
                        <td colspan="10" class="empty">
                            Nenhuma instalacao encontrada.
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

        <p class="subtitle">
            Instalacoes encontradas: <?= count($instalacoes) ?>
        </p>

    </section>

</main>

<script>
function copiarCredenciais() {

    const codigo = document.getElementById('codigoInstalacao').innerText.trim();
    const chave = document.getElementById('chaveApi').innerText.trim();

    const texto =
        'Codigo da instalacao: ' + codigo +
        '\nChave API: ' + chave;

    navigator.clipboard.writeText(texto)
        .then(function () {
            alert('Credenciais copiadas. Guarde-as num local seguro.');
        })
        .catch(function () {
            alert('Nao foi possivel copiar automaticamente. Seleccione e copie as credenciais.');
        });
}
</script>

</body>
</html>
