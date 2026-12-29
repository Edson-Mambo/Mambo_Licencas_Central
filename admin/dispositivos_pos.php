<?php

declare(strict_types=1);

/**
 * MAMBO LICENCAS CENTRAL
 * Gestao Global de Dispositivos POS
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/GestaoComandosDispositivosService.php';

exigirAdmin();

$pdo = Database::conectar();

function eDispositivosCentral($valor): string
{
    return htmlspecialchars(
        (string) ($valor ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');


/**
 * Processamento das accoes remotas dos dispositivos.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $tipoFlash = 'erro';
    $mensagemFlash = '';

    try {
        if (!validarTokenCSRF($_POST['csrf_token'] ?? null)) {
            throw new RuntimeException(
                'Pedido recusado: token de seguranca invalido. Actualize a pagina.'
            );
        }

        $instalacaoId = filter_var(
            $_POST['instalacao_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        if ($instalacaoId === false || $instalacaoId === null) {
            throw new InvalidArgumentException('Instalacao invalida.');
        }

        $servicoComandos = new GestaoComandosDispositivosService($pdo);

        $resultadoComando = $servicoComandos->criarComando(
            (int) $instalacaoId,
            (string) ($_POST['dispositivo_uuid'] ?? ''),
            (string) ($_POST['acao'] ?? ''),
            (int) $_SESSION['admin_id'],
            (string) $_SESSION['admin_nome'],
            (string) $_SESSION['admin_email'],
            (string) ($_SERVER['REMOTE_ADDR'] ?? '')
        );

        $tipoFlash = 'sucesso';
        $mensagemFlash =
            'Comando criado. Aguarda sincronizacao do Back Office. Referencia: ' .
            $resultadoComando['uuid'];

    } catch (Throwable $e) {

        error_log('[MAMBO CENTRAL] Erro ao criar comando POS: ' . $e->getMessage());

        $mensagemFlash = $e instanceof PDOException
            ? 'Erro na base de dados ao registar o comando.'
            : $e->getMessage();
    }

    $_SESSION['flash_dispositivos_pos'] = [
        'tipo' => $tipoFlash,
        'mensagem' => $mensagemFlash
    ];

    $destino = 'dispositivos_pos.php';

    if (!empty($_GET)) {
        $destino .= '?' . http_build_query($_GET);
    }

    header('Location: ' . $destino);
    exit;
}

$flashDispositivos = $_SESSION['flash_dispositivos_pos'] ?? null;
unset($_SESSION['flash_dispositivos_pos']);

$pesquisa = trim($_GET['pesquisa'] ?? '');
$estadoFiltro = trim($_GET['estado'] ?? '');

$estadosPermitidos = [
    'pendente',
    'activo',
    'bloqueado',
    'revogado'
];

if (
    $estadoFiltro !== '' &&
    !in_array($estadoFiltro, $estadosPermitidos, true)
) {
    $estadoFiltro = '';
}

/**
 * Indicadores globais.
 */
$indicadores = $pdo->query("
    SELECT
        COUNT(*) AS total,
        COALESCE(SUM(estado = 'activo'), 0) AS activos,
        COALESCE(SUM(estado = 'pendente'), 0) AS pendentes,
        COALESCE(SUM(estado = 'bloqueado'), 0) AS bloqueados,
        COALESCE(SUM(estado = 'revogado'), 0) AS revogados
    FROM dispositivos_pos_central
")->fetch(PDO::FETCH_ASSOC);

/**
 * Pesquisa global.
 */
$sql = "
    SELECT
        d.id,
        d.instalacao_id,
        d.uuid,
        d.nome_dispositivo,
        d.codigo_dispositivo,
        d.estado,
        d.ultima_conexao,
        d.sincronizado_em,
        d.criado_em,
        d.actualizado_em,

        i.codigo_instalacao,
        i.nome_computador,
        i.ip_tailscale,
        i.estado AS estado_instalacao,

        e.id AS empresa_id,
        e.nome_empresa,
        e.estado AS estado_empresa

    FROM dispositivos_pos_central d

    INNER JOIN instalacoes i
        ON i.id = d.instalacao_id

    INNER JOIN empresas e
        ON e.id = i.empresa_id

    WHERE 1 = 1
";

$params = [];

if ($pesquisa !== '') {

    $sql .= "
        AND (
            d.nome_dispositivo LIKE :pesquisa1
            OR d.codigo_dispositivo LIKE :pesquisa2
            OR d.uuid LIKE :pesquisa3
            OR i.codigo_instalacao LIKE :pesquisa4
            OR i.nome_computador LIKE :pesquisa5
            OR e.nome_empresa LIKE :pesquisa6
        )
    ";

    $termo = '%' . $pesquisa . '%';

    for ($i = 1; $i <= 6; $i++) {
        $params[':pesquisa' . $i] = $termo;
    }
}

if ($estadoFiltro !== '') {
    $sql .= " AND d.estado = :estado ";
    $params[':estado'] = $estadoFiltro;
}

$sql .= "
    ORDER BY
        d.actualizado_em DESC,
        d.id DESC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$dispositivos = $stmt->fetchAll(PDO::FETCH_ASSOC);

function classeEstadoDispositivo(string $estado): string
{
    return match ($estado) {
        'activo' => 'activo',
        'pendente' => 'pendente',
        'bloqueado' => 'bloqueado',
        'revogado' => 'revogado',
        default => 'desconhecido'
    };
}

function nomeEstadoDispositivo(string $estado): string
{
    return match ($estado) {
        'activo' => 'Activo',
        'pendente' => 'Pendente',
        'bloqueado' => 'Bloqueado',
        'revogado' => 'Revogado',
        default => ucfirst($estado)
    };
}

?>

<!DOCTYPE html>
<html lang="pt">
<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Dispositivos POS | Mambo Licencas Central</title>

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
    flex-wrap: wrap;
}

.topbar h1 {
    margin: 0;
    font-size: 21px;
}

.links {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

.links a {
    color: white;
    background: #344761;
    text-decoration: none;
    padding: 10px 14px;
    border-radius: 6px;
    font-size: 13px;
}

.container {
    max-width: 1550px;
    margin: 30px auto;
    padding: 0 20px;
}

.subtitle {
    color: #718096;
    font-size: 14px;
}

.cards {
    display: grid;
    grid-template-columns: repeat(5, 1fr);
    gap: 16px;
    margin: 25px 0;
}

.card {
    background: white;
    border-radius: 9px;
    padding: 20px;
    box-shadow: 0 2px 8px rgba(0,0,0,.04);
}

.card span {
    color: #718096;
    font-size: 13px;
}

.card strong {
    display: block;
    margin-top: 10px;
    font-size: 28px;
}

.panel {
    background: white;
    border-radius: 10px;
    padding: 24px;
    margin-bottom: 25px;
    box-shadow: 0 2px 8px rgba(0,0,0,.04);
}

.panel h2 {
    margin-top: 0;
    font-size: 19px;
}

.search-form {
    display: flex;
    gap: 10px;
    margin: 20px 0;
    flex-wrap: wrap;
}

input, select {
    padding: 11px;
    border: 1px solid #dce2ea;
    border-radius: 6px;
    font-size: 13px;
    background: white;
}

.search-form input {
    flex: 1;
    min-width: 220px;
}

button {
    border: none;
    cursor: pointer;
    background: #1e65c1;
    color: white;
    border-radius: 6px;
    padding: 11px 18px;
    font-weight: bold;
}

.flash {
    padding: 14px 18px;
    border-radius: 7px;
    margin: 18px 0;
    font-size: 13px;
    line-height: 1.5;
    overflow-wrap: anywhere;
}

.flash.sucesso {
    background: #dcfce7;
    color: #166534;
    border: 1px solid #bbf7d0;
}

.flash.erro {
    background: #fee2e2;
    color: #991b1b;
    border: 1px solid #fecaca;
}

.acoes {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    min-width: 190px;
}

.acoes form {
    display: inline-block;
    margin: 0;
}

button.btn-acao {
    padding: 8px 10px;
    font-size: 11px;
    border-radius: 5px;
}

button.btn-bloquear { background: #b45309; }
button.btn-desbloquear { background: #15803d; }
button.btn-revogar { background: #b91c1c; }

.estado-final {
    color: #991b1b;
    font-weight: bold;
    font-size: 12px;
}
.btn-clear {
    display: inline-block;
    padding: 11px;
    color: #344761;
    text-decoration: none;
}

.table-wrapper {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 1250px;
}

th, td {
    text-align: left;
    padding: 13px 11px;
    border-bottom: 1px solid #edf0f4;
    font-size: 12px;
}

th {
    background: #f7f9fc;
    color: #59677c;
    white-space: nowrap;
}

.status {
    display: inline-block;
    padding: 6px 10px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: bold;
}

.status.activo {
    background: #dcfce7;
    color: #166534;
}

.status.pendente {
    background: #dbeafe;
    color: #1e40af;
}

.status.bloqueado {
    background: #fef3c7;
    color: #92400e;
}

.status.revogado {
    background: #fee2e2;
    color: #991b1b;
}

.status.desconhecido {
    background: #e5e7eb;
    color: #374151;
}

.codigo {
    font-family: Consolas, monospace;
    font-size: 11px;
    word-break: break-all;
}

.company {
    font-weight: bold;
    color: #263247;
}

.secondary {
    display: block;
    color: #718096;
    margin-top: 5px;
    font-size: 11px;
}

.empty {
    text-align: center;
    padding: 30px;
    color: #718096;
}

.footer-info {
    margin-top: 18px;
    color: #718096;
    font-size: 13px;
}

@media(max-width: 1050px) {
    .cards {
        grid-template-columns: repeat(3, 1fr);
    }
}

@media(max-width: 600px) {
    .cards {
        grid-template-columns: repeat(2, 1fr);
        gap: 10px;
    }

    .container {
        padding: 0 12px;
    }

    .panel {
        padding: 15px;
    }

    .topbar {
        padding: 16px;
    }
}

</style>

</head>

<body>

<header class="topbar">

    <h1>MAMBO | Dispositivos POS</h1>

    <nav class="links">
        <a href="dashboard.php">Dashboard</a>
        <a href="instalacoes.php">Instalacoes</a>
    </nav>

</header>

<main class="container">

    <h2>Gestao Global de Dispositivos</h2>

    <p class="subtitle">
        Monitorizacao dos computadores POS de todas as empresas
        e respectivas instalacoes Back Office.
    </p>

    <section class="cards">

        <div class="card">
            <span>Total de dispositivos</span>
            <strong><?= (int) $indicadores['total'] ?></strong>
        </div>

        <div class="card">
            <span>Activos</span>
            <strong><?= (int) $indicadores['activos'] ?></strong>
        </div>

        <div class="card">
            <span>Pendentes</span>
            <strong><?= (int) $indicadores['pendentes'] ?></strong>
        </div>

        <div class="card">
            <span>Bloqueados</span>
            <strong><?= (int) $indicadores['bloqueados'] ?></strong>
        </div>

        <div class="card">
            <span>Revogados</span>
            <strong><?= (int) $indicadores['revogados'] ?></strong>
        </div>

    </section>

    <section class="panel">

        <h2>Dispositivos registados na Central</h2>

        <?php if (is_array($flashDispositivos)): ?>
            <div class="flash <?= eDispositivosCentral($flashDispositivos['tipo'] ?? 'erro') ?>">
                <?= eDispositivosCentral($flashDispositivos['mensagem'] ?? '') ?>
            </div>
        <?php endif; ?>

        <form method="GET" action="dispositivos_pos.php" class="search-form">

            <input
                type="search"
                name="pesquisa"
                value="<?= eDispositivosCentral($pesquisa) ?>"
                placeholder="Empresa, instalacao, computador, codigo ou UUID..."
            >

            <select name="estado">

                <option value="">Todos os estados</option>

                <option value="activo"
                    <?= $estadoFiltro === 'activo' ? 'selected' : '' ?>>
                    Activos
                </option>

                <option value="pendente"
                    <?= $estadoFiltro === 'pendente' ? 'selected' : '' ?>>
                    Pendentes
                </option>

                <option value="bloqueado"
                    <?= $estadoFiltro === 'bloqueado' ? 'selected' : '' ?>>
                    Bloqueados
                </option>

                <option value="revogado"
                    <?= $estadoFiltro === 'revogado' ? 'selected' : '' ?>>
                    Revogados
                </option>

            </select>

            <button type="submit">Pesquisar</button>

            <?php if ($pesquisa !== '' || $estadoFiltro !== ''): ?>
                <a href="dispositivos_pos.php" class="btn-clear">
                    Limpar filtros
                </a>
            <?php endif; ?>

        </form>

        <div class="table-wrapper">

            <table>

                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Empresa</th>
                        <th>Instalacao Back Office</th>
                        <th>Dispositivo POS</th>
                        <th>Codigo POS</th>
                        <th>UUID</th>
                        <th>Estado POS</th>
                        <th>Ultima conexao</th>
                        <th>Ultima sincronizacao</th>
                        <th>Accoes remotas</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (count($dispositivos) > 0): ?>

                    <?php foreach ($dispositivos as $d): ?>

                        <tr>

                            <td>
                                <?= (int) $d['id'] ?>
                            </td>

                            <td>
                                <span class="company">
                                    <?= eDispositivosCentral($d['nome_empresa']) ?>
                                </span>

                                <span class="secondary">
                                    Empresa #<?= (int) $d['empresa_id'] ?>
                                </span>
                            </td>

                            <td>
                                <strong>
                                    <?= eDispositivosCentral($d['nome_computador'] ?: '-') ?>
                                </strong>

                                <span class="secondary codigo">
                                    <?= eDispositivosCentral($d['codigo_instalacao']) ?>
                                </span>

                                <span class="secondary">
                                    Instalacao #<?= (int) $d['instalacao_id'] ?>
                                </span>
                            </td>

                            <td>
                                <strong>
                                    <?= eDispositivosCentral($d['nome_dispositivo']) ?>
                                </strong>
                            </td>

                            <td class="codigo">
                                <?= eDispositivosCentral($d['codigo_dispositivo']) ?>
                            </td>

                            <td class="codigo">
                                <?= eDispositivosCentral($d['uuid']) ?>
                            </td>

                            <td>
                                <span class="status <?= eDispositivosCentral(
                                    classeEstadoDispositivo($d['estado'])
                                ) ?>">
                                    <?= eDispositivosCentral(
                                        nomeEstadoDispositivo($d['estado'])
                                    ) ?>
                                </span>
                            </td>

                            <td>
                                <?= eDispositivosCentral(
                                    $d['ultima_conexao'] ?: 'Sem conexao'
                                ) ?>
                            </td>

                            <td>
                                <?= eDispositivosCentral(
                                    $d['sincronizado_em'] ?: 'Ainda nao sincronizado'
                                ) ?>
                            </td>

                            <td>
                                <div class="acoes">

                                    <?php if ($d['estado'] === 'activo'): ?>
                                        <form method="POST" action="dispositivos_pos.php"
                                              onsubmit="return confirm('Confirma o bloqueio deste POS?');">
                                            <input type="hidden" name="csrf_token" value="<?= eDispositivosCentral(gerarTokenCSRF()) ?>">
                                            <input type="hidden" name="instalacao_id" value="<?= (int) $d['instalacao_id'] ?>">
                                            <input type="hidden" name="dispositivo_uuid" value="<?= eDispositivosCentral($d['uuid']) ?>">
                                            <input type="hidden" name="acao" value="bloquear">
                                            <button type="submit" class="btn-acao btn-bloquear">Bloquear</button>
                                        </form>
                                    <?php elseif ($d['estado'] === 'bloqueado'): ?>
                                        <form method="POST" action="dispositivos_pos.php"
                                              onsubmit="return confirm('Confirma o desbloqueio deste POS?');">
                                            <input type="hidden" name="csrf_token" value="<?= eDispositivosCentral(gerarTokenCSRF()) ?>">
                                            <input type="hidden" name="instalacao_id" value="<?= (int) $d['instalacao_id'] ?>">
                                            <input type="hidden" name="dispositivo_uuid" value="<?= eDispositivosCentral($d['uuid']) ?>">
                                            <input type="hidden" name="acao" value="desbloquear">
                                            <button type="submit" class="btn-acao btn-desbloquear">Desbloquear</button>
                                        </form>
                                    <?php endif; ?>

                                    <?php if ($d['estado'] !== 'revogado'): ?>
                                        <form method="POST" action="dispositivos_pos.php"
                                              onsubmit="return confirm('ATENCAO: confirma a REVOGACAO deste POS?');">
                                            <input type="hidden" name="csrf_token" value="<?= eDispositivosCentral(gerarTokenCSRF()) ?>">
                                            <input type="hidden" name="instalacao_id" value="<?= (int) $d['instalacao_id'] ?>">
                                            <input type="hidden" name="dispositivo_uuid" value="<?= eDispositivosCentral($d['uuid']) ?>">
                                            <input type="hidden" name="acao" value="revogar">
                                            <button type="submit" class="btn-acao btn-revogar">Revogar</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="estado-final">Ja revogado</span>
                                    <?php endif; ?>

                                </div>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="10" class="empty">
                            Nenhum dispositivo encontrado.
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

        <p class="footer-info">
            Dispositivos encontrados:
            <strong><?= count($dispositivos) ?></strong>
            | Dados apresentados conforme a ultima sincronizacao recebida.
        </p>

    </section>

</main>

</body>
</html>