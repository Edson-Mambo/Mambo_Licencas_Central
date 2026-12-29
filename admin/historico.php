<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../services/HistoricoLicencasService.php';

exigirAdmin();

function eHistorico($valor): string
{
    return htmlspecialchars((string)($valor ?? ''), ENT_QUOTES, 'UTF-8');
}

$erro = null;
$registos = [];

$filtroEmpresa = trim((string)($_GET['empresa'] ?? ''));
$filtroEvento = trim((string)($_GET['evento'] ?? ''));
$dataInicio = trim((string)($_GET['inicio'] ?? ''));
$dataFim = trim((string)($_GET['fim'] ?? ''));
$pesquisa = trim((string)($_GET['q'] ?? ''));

try {
    $servico = new HistoricoLicencasService();
    $todos = $servico->listar();

    foreach ($todos as $registo) {
        $empresa = (string)($registo['nome_empresa'] ?? '');
        $evento = (string)($registo['evento'] ?? '');
        $descricao = (string)($registo['descricao'] ?? '');
        $codigoLicenca = (string)($registo['codigo_licenca'] ?? '');
        $codigoInstalacao = (string)($registo['codigo_instalacao'] ?? '');
        $computador = (string)($registo['nome_computador'] ?? '');
        $ip = (string)($registo['endereco_ip'] ?? '');
        $data = (string)($registo['criado_em'] ?? '');

        if ($filtroEmpresa !== '' && stripos($empresa, $filtroEmpresa) === false) {
            continue;
        }

        if ($filtroEvento !== '' && $evento !== $filtroEvento) {
            continue;
        }

        $dia = substr($data, 0, 10);

        if ($dataInicio !== '' && $dia < $dataInicio) {
            continue;
        }

        if ($dataFim !== '' && $dia > $dataFim) {
            continue;
        }

        if ($pesquisa !== '') {
            $texto = implode(' ', [
                $empresa,
                $evento,
                $descricao,
                $codigoLicenca,
                $codigoInstalacao,
                $computador,
                $ip
            ]);

            if (stripos($texto, $pesquisa) === false) {
                continue;
            }
        }

        $registos[] = $registo;
    }
} catch (Throwable $ex) {
    error_log('Erro no histórico: ' . $ex->getMessage());
    $erro = 'Não foi possível carregar o histórico. Verifique os registos de erro do servidor.';
}

$eventos = [];
$empresas = [];

foreach ($todos ?? [] as $item) {
    $ev = trim((string)($item['evento'] ?? ''));
    $em = trim((string)($item['nome_empresa'] ?? ''));

    if ($ev !== '') {
        $eventos[$ev] = $ev;
    }

    if ($em !== '') {
        $empresas[$em] = $em;
    }
}

sort($eventos);
sort($empresas);

$total = count($registos);
$totalHoje = 0;
$hoje = date('Y-m-d');

foreach ($registos as $item) {
    if (substr((string)($item['criado_em'] ?? ''), 0, 10) === $hoje) {
        $totalHoje++;
    }
}
?>
<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Histórico | Mambo Licenças Central</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: #f3f5f9;
            color: #202938;
            font-family: Arial, Helvetica, sans-serif;
        }

        .sidebar {
            position: fixed;
            top: 0;
            left: 0;
            bottom: 0;
            width: 245px;
            background: #172033;
            color: #fff;
            padding: 25px 16px;
            overflow-y: auto;
        }

        .brand {
            font-size: 21px;
            font-weight: bold;
            line-height: 1.5;
            margin: 0 0 28px 10px;
        }

        .menu-title {
            color: #98a5bb;
            font-size: 11px;
            font-weight: bold;
            text-transform: uppercase;
            margin: 23px 10px 10px;
        }

        .sidebar a {
            display: block;
            color: #dce3ef;
            text-decoration: none;
            padding: 12px 11px;
            border-radius: 7px;
            margin-bottom: 4px;
            font-size: 14px;
        }

        .sidebar a:hover,
        .sidebar a.active {
            background: #293954;
            color: #fff;
        }

        .main {
            margin-left: 245px;
            padding: 30px;
        }

        .top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 25px;
            flex-wrap: wrap;
        }

        h1 {
            margin: 0 0 7px;
            font-size: 26px;
        }

        .sub {
            color: #687386;
            font-size: 14px;
        }

        .btn {
            display: inline-block;
            background: #263b5b;
            color: white;
            padding: 10px 15px;
            border-radius: 7px;
            text-decoration: none;
            border: 0;
            cursor: pointer;
            font-size: 13px;
        }

        .btn.secondary {
            background: #e4e9f0;
            color: #263448;
        }

        .cards {
            display: grid;
            grid-template-columns: repeat(2, minmax(150px, 1fr));
            gap: 16px;
            margin-bottom: 22px;
        }

        .card {
            background: white;
            padding: 20px;
            border-radius: 10px;
            box-shadow: 0 2px 9px rgba(20, 35, 55, .05);
        }

        .card small {
            color: #687386;
        }

        .card strong {
            display: block;
            font-size: 27px;
            margin-top: 9px;
        }

        .panel {
            background: white;
            padding: 20px;
            border-radius: 10px;
            box-shadow: 0 2px 9px rgba(20, 35, 55, .05);
            margin-bottom: 20px;
        }

        .filters {
            display: grid;
            grid-template-columns: repeat(5, minmax(130px, 1fr));
            gap: 12px;
            align-items: end;
        }

        label {
            display: block;
            font-size: 12px;
            color: #536174;
            margin-bottom: 6px;
        }

        input, select {
            width: 100%;
            padding: 10px;
            border: 1px solid #d8dee8;
            border-radius: 6px;
            background: white;
            color: #202938;
        }

        .table-wrap {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1050px;
        }

        th, td {
            padding: 13px 11px;
            text-align: left;
            border-bottom: 1px solid #edf0f4;
            font-size: 13px;
            vertical-align: top;
        }

        th {
            background: #f7f8fa;
            color: #536174;
            font-size: 11px;
            text-transform: uppercase;
        }

        .evento {
            display: inline-block;
            background: #e9eef7;
            color: #263b5b;
            padding: 5px 8px;
            border-radius: 5px;
            font-size: 11px;
            font-weight: bold;
        }

        .muted {
            color: #8791a1;
        }

        .empty {
            text-align: center;
            padding: 35px;
            color: #7b8797;
        }

        .error {
            padding: 14px;
            border-radius: 7px;
            background: #fff0f0;
            color: #a52828;
            margin-bottom: 18px;
        }

        @media (max-width: 950px) {
            .sidebar {
                position: static;
                width: 100%;
            }

            .main {
                margin-left: 0;
                padding: 18px;
            }

            .filters {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 520px) {
            .cards, .filters {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>

<body>

<aside class="sidebar">
    <div class="brand">MAMBO<br>LICENÇAS CENTRAL</div>

    <div class="menu-title">Principal</div>
    <a href="dashboard.php">▦ Dashboard</a>

    <div class="menu-title">Gestão</div>
    <a href="empresas.php">▣ Empresas</a>
    <a href="instalacoes.php">▤ Instalações</a>
    <a href="dispositivos_pos.php">▣ Dispositivos POS</a>
    <a href="licencas.php">♧ Licenças</a>
    <a href="planos.php">◇ Planos</a>
    <a href="pagamentos.php">▤ Pagamentos</a>

    <div class="menu-title">Sistema</div>
    <a href="historico.php" class="active">◷ Histórico</a>
</aside>

<main class="main">

    <div class="top">
        <div>
            <h1>Histórico de actividades</h1>
            <div class="sub">Auditoria e acompanhamento dos eventos de licenciamento.</div>
        </div>
        <a class="btn secondary" href="dashboard.php">Voltar ao Dashboard</a>
    </div>

    <?php if ($erro !== null): ?>
        <div class="error"><?= eHistorico($erro) ?></div>
    <?php else: ?>

        <section class="cards">
            <div class="card">
                <small>Registos encontrados</small>
                <strong><?= number_format($total, 0, ',', '.') ?></strong>
            </div>
            <div class="card">
                <small>Actividades de hoje</small>
                <strong><?= number_format($totalHoje, 0, ',', '.') ?></strong>
            </div>
        </section>

        <section class="panel">
            <form method="get" action="historico.php">
                <div class="filters">

                    <div>
                        <label for="q">Pesquisa geral</label>
                        <input type="text" id="q" name="q"
                               value="<?= eHistorico($pesquisa) ?>"
                               placeholder="Empresa, licença, IP...">
                    </div>

                    <div>
                        <label for="empresa">Empresa</label>
                        <select id="empresa" name="empresa">
                            <option value="">Todas as empresas</option>
                            <?php foreach ($empresas as $empresa): ?>
                                <option value="<?= eHistorico($empresa) ?>"
                                    <?= $filtroEmpresa === $empresa ? 'selected' : '' ?>>
                                    <?= eHistorico($empresa) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label for="evento">Evento</label>
                        <select id="evento" name="evento">
                            <option value="">Todos os eventos</option>
                            <?php foreach ($eventos as $evento): ?>
                                <option value="<?= eHistorico($evento) ?>"
                                    <?= $filtroEvento === $evento ? 'selected' : '' ?>>
                                    <?= eHistorico($evento) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label for="inicio">Data inicial</label>
                        <input type="date" id="inicio" name="inicio"
                               value="<?= eHistorico($dataInicio) ?>">
                    </div>

                    <div>
                        <label for="fim">Data final</label>
                        <input type="date" id="fim" name="fim"
                               value="<?= eHistorico($dataFim) ?>">
                    </div>

                </div>

                <div style="margin-top:15px;display:flex;gap:9px;flex-wrap:wrap">
                    <button class="btn" type="submit">Aplicar filtros</button>
                    <a class="btn secondary" href="historico.php">Limpar filtros</a>
                </div>
            </form>
        </section>

        <section class="panel">
            <div style="margin-bottom:16px;font-weight:bold">
                Registos de auditoria
            </div>

            <div class="table-wrap">
                <table>
                    <thead>
                    <tr>
                        <th>Data</th>
                        <th>Empresa</th>
                        <th>Instalação</th>
                        <th>Licença</th>
                        <th>Evento</th>
                        <th>Descrição</th>
                        <th>Endereço IP</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (count($registos) === 0): ?>
                        <tr>
                            <td colspan="7" class="empty">
                                Não existem registos para os filtros seleccionados.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($registos as $item): ?>
                            <tr>
                                <td>
                                    <?= eHistorico($item['criado_em'] ?? '') ?>
                                </td>
                                <td>
                                    <?= eHistorico($item['nome_empresa'] ?? '—') ?>
                                </td>
                                <td>
                                    <?= eHistorico($item['codigo_instalacao'] ?? '—') ?>
                                    <br>
                                    <span class="muted">
                                        <?= eHistorico($item['nome_computador'] ?? '') ?>
                                    </span>
                                </td>
                                <td>
                                    <?= eHistorico($item['codigo_licenca'] ?? '—') ?>
                                    <br>
                                    <span class="muted">
                                        <?= eHistorico($item['tipo_licenca'] ?? '') ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="evento">
                                        <?= eHistorico($item['evento'] ?? '—') ?>
                                    </span>
                                </td>
                                <td>
                                    <?= eHistorico($item['descricao'] ?? '—') ?>
                                </td>
                                <td>
                                    <?= eHistorico($item['endereco_ip'] ?? '—') ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

    <?php endif; ?>

</main>
</body>
</html>