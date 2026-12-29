
<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/auth.php';

// Proteger o dashboard.
exigirAdmin();

$pdo = Database::conectar();

function totalRegistos(PDO $pdo, string $sql): int
{
    return (int) $pdo->query($sql)->fetchColumn();
}

function formatarMZN($valor): string
{
    return number_format((float) $valor, 2, ',', '.') . ' MT';
}

try {

    // =========================================
    // INDICADORES GERAIS
    // =========================================

    $totalEmpresas = totalRegistos(
        $pdo,
        "SELECT COUNT(*) FROM empresas"
    );

    $empresasActivas = totalRegistos(
        $pdo,
        "SELECT COUNT(*) FROM empresas WHERE estado = 'activo'"
    );

    $totalInstalacoes = totalRegistos(
        $pdo,
        "SELECT COUNT(*) FROM instalacoes"
    );

    $instalacoesActivas = totalRegistos(
        $pdo,
        "SELECT COUNT(*) FROM instalacoes WHERE estado = 'activa'"
    );

    $totalLicencas = totalRegistos(
        $pdo,
        "SELECT COUNT(*) FROM licencas"
    );

    $licencasActivas = totalRegistos(
        $pdo,
        "SELECT COUNT(*) FROM licencas
         WHERE estado = 'activa' AND validade > UTC_TIMESTAMP()"
    );

    $licencasPendentes = totalRegistos(
        $pdo,
        "SELECT COUNT(*) FROM licencas WHERE estado = 'pendente'"
    );

    $licencasExpiradas = totalRegistos(
        $pdo,
        "SELECT COUNT(*) FROM licencas
         WHERE estado = 'expirada'
         OR (estado = 'activa' AND validade <= UTC_TIMESTAMP())"
    );

    $licencasSuspensas = totalRegistos(
        $pdo,
        "SELECT COUNT(*) FROM licencas WHERE estado = 'suspensa'"
    );

    $licencasCanceladas = totalRegistos(
        $pdo,
        "SELECT COUNT(*) FROM licencas WHERE estado = 'cancelada'"
    );

    // =========================================
    // PAGAMENTOS
    // =========================================

    $totalPagamentos = totalRegistos(
        $pdo,
        "SELECT COUNT(*) FROM pagamentos"
    );

    $pagamentosConfirmados = totalRegistos(
        $pdo,
        "SELECT COUNT(*) FROM pagamentos WHERE estado = 'confirmado'"
    );

    $pagamentosPendentes = totalRegistos(
        $pdo,
        "SELECT COUNT(*) FROM pagamentos WHERE estado = 'pendente'"
    );

    $pagamentosCancelados = totalRegistos(
        $pdo,
        "SELECT COUNT(*) FROM pagamentos WHERE estado = 'cancelado'"
    );

    $stmt = $pdo->query("
        SELECT COALESCE(SUM(valor), 0)
        FROM pagamentos
        WHERE estado = 'confirmado'
    ");

    $valorConfirmado = (float) $stmt->fetchColumn();

    // =========================================
    // PLANOS
    // =========================================

    $totalPlanos = totalRegistos(
        $pdo,
        "SELECT COUNT(*) FROM planos"
    );

    $planosActivos = totalRegistos(
        $pdo,
        "SELECT COUNT(*) FROM planos WHERE estado = 'activo'"
    );

    // =========================================
    // ACTIVIDADE RECENTE
    // =========================================

    $stmt = $pdo->query("
        SELECT
            l.id,
            l.evento,
            l.descricao,
            l.endereco_ip,
            l.criado_em,
            i.codigo_instalacao
        FROM logs_licenciamento l
        LEFT JOIN instalacoes i
            ON i.id = l.instalacao_id
        ORDER BY l.criado_em DESC, l.id DESC
        LIMIT 10
    ");

    $actividades = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // =========================================
    // EMPRESAS RECENTES
    // =========================================

    $stmt = $pdo->query("
        SELECT
            id,
            nome_empresa,
            email,
            estado,
            criado_em
        FROM empresas
        ORDER BY criado_em DESC, id DESC
        LIMIT 5
    ");

    $empresasRecentes = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {

    error_log(
        'Erro ao carregar dashboard: ' . $e->getMessage()
    );

    http_response_code(500);

    exit(
        'Não foi possível carregar o dashboard. ' .
        'Verifique o log de erros do PHP.'
    );
}

// Protecção de saída HTML.
function h($valor): string
{
    return htmlspecialchars(
        (string) ($valor ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

?>
<!DOCTYPE html>
<html lang="pt">
<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Dashboard | Mambo Licenças Central</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f1f5f9;
            color: #1e293b;
        }

        .sidebar {
            position: fixed;
            top: 0;
            left: 0;
            bottom: 0;
            width: 250px;
            background: #101827;
            color: white;
            padding: 25px 15px;
            overflow-y: auto;
        }

        .brand {
            padding: 0 12px 25px;
            border-bottom: 1px solid #334155;
            margin-bottom: 25px;
        }

        .brand h2 {
            margin: 0;
            color: #d4a72c;
            font-size: 24px;
        }

        .brand small {
            color: #94a3b8;
        }

        .menu-title {
            color: #94a3b8;
            font-size: 11px;
            font-weight: bold;
            padding: 12px;
            text-transform: uppercase;
        }

        .menu a {
            display: block;
            padding: 12px;
            margin-bottom: 5px;
            color: #cbd5e1;
            text-decoration: none;
            border-radius: 6px;
            font-size: 14px;
        }

        .menu a:hover,
        .menu a.active {
            background: #253247;
            color: white;
        }

        .menu a.active {
            border-left: 3px solid #d4a72c;
        }

        .logout {
            margin-top: 30px;
            border-top: 1px solid #334155;
            padding-top: 20px;
        }

        .logout a {
            color: #fca5a5;
        }

        .main {
            margin-left: 250px;
            padding: 30px;
        }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
            margin-bottom: 30px;
        }

        .topbar h1 {
            margin: 0;
            font-size: 27px;
        }

        .admin-info {
            background: white;
            padding: 12px 18px;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0,0,0,.04);
            font-size: 13px;
        }

        .section-title {
            margin: 30px 0 15px;
            font-size: 18px;
        }

        .cards {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 16px;
        }

        .card {
            background: white;
            padding: 22px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0,0,0,.04);
            border: 1px solid #e2e8f0;
        }

        .card-label {
            color: #64748b;
            font-size: 13px;
            margin-bottom: 12px;
        }

        .card-value {
            font-size: 27px;
            font-weight: bold;
            color: #1e293b;
        }

        .card-note {
            margin-top: 8px;
            color: #94a3b8;
            font-size: 12px;
        }

        .gold {
            border-top: 3px solid #d4a72c;
        }

        .green {
            border-top: 3px solid #16a34a;
        }

        .blue {
            border-top: 3px solid #2563eb;
        }

        .red {
            border-top: 3px solid #dc2626;
        }

        .orange {
            border-top: 3px solid #ea580c;
        }

        .content-grid {
            display: grid;
            grid-template-columns: 1.5fr 1fr;
            gap: 18px;
            margin-top: 25px;
        }

        .panel {
            background: white;
            padding: 22px;
            border-radius: 10px;
            border: 1px solid #e2e8f0;
            overflow-x: auto;
        }

        .panel h3 {
            margin-top: 0;
            margin-bottom: 20px;
            font-size: 17px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 420px;
        }

        th, td {
            text-align: left;
            padding: 12px 10px;
            border-bottom: 1px solid #e2e8f0;
            font-size: 13px;
        }

        th {
            color: #64748b;
            font-size: 12px;
            background: #f8fafc;
        }

        .status {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: bold;
            background: #e2e8f0;
            color: #334155;
        }

        .status-activo,
        .status-confirmado {
            background: #dcfce7;
            color: #166534;
        }

        .status-pendente {
            background: #fef3c7;
            color: #92400e;
        }

        .status-suspenso,
        .status-cancelado,
        .status-inactivo {
            background: #fee2e2;
            color: #991b1b;
        }

        .empty {
            text-align: center;
            color: #94a3b8;
            padding: 25px;
        }

        .footer {
            margin-top: 35px;
            text-align: center;
            color: #94a3b8;
            font-size: 12px;
        }

        @media (max-width: 1100px) {
            .cards {
                grid-template-columns: repeat(2, 1fr);
            }

            .content-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 700px) {

            .sidebar {
                position: relative;
                width: 100%;
                height: auto;
            }

            .main {
                margin-left: 0;
                padding: 18px;
            }

            .cards {
                grid-template-columns: 1fr;
            }

            .topbar h1 {
                font-size: 22px;
            }
        }

    </style>

</head>

<body>

<aside class="sidebar">

    <div class="brand">
        <h2>MAMBO</h2>
        <small>LICENÇAS CENTRAL</small>
    </div>

    <div class="menu">

        <div class="menu-title">Principal</div>

        <a href="dashboard.php" class="active">
            ▦ Dashboard
        </a>

        <div class="menu-title">Gestão</div>

        <a href="empresas.php">▣ Empresas</a>

        <a href="instalacoes.php">▤ Instalações</a>
        <a href="dispositivos_pos.php">▣ Dispositivos POS</a>

        <a href="licencas.php">♧ Licenças</a>

        <a href="planos.php">◇ Planos</a>

        <a href="pagamentos.php">▤ Pagamentos</a>

        <div class="menu-title">Sistema</div>

        <a href="historico.php">◷ Histórico</a>


        <div class="logout">
            <a href="logout.php">↪ Terminar sessão</a>
        </div>

    </div>

</aside>

<main class="main">

    <header class="topbar">

        <div>
            <h1>Dashboard</h1>
            <p>Visão geral do sistema de licenciamento.</p>
        </div>

        <div class="admin-info">
            Administrador:
            <strong><?= h($_SESSION['admin_nome']) ?></strong>
        </div>

    </header>

    <h2 class="section-title">Resumo geral</h2>

    <section class="cards">

        <div class="card gold">
            <div class="card-label">Total de empresas</div>
            <div class="card-value">
                <?= number_format($totalEmpresas) ?>
            </div>
            <div class="card-note">
                <?= number_format($empresasActivas) ?> activas
            </div>
        </div>

        <div class="card blue">
            <div class="card-label">Total de instalações</div>
            <div class="card-value">
                <?= number_format($totalInstalacoes) ?>
            </div>
            <div class="card-note">
                <?= number_format($instalacoesActivas) ?> activas
            </div>
        </div>

        <div class="card green">
            <div class="card-label">Licenças activas</div>
            <div class="card-value">
                <?= number_format($licencasActivas) ?>
            </div>
            <div class="card-note">
                <?= number_format($totalLicencas) ?> no total
            </div>
        </div>

        <div class="card orange">
            <div class="card-label">Licenças pendentes</div>
            <div class="card-value">
                <?= number_format($licencasPendentes) ?>
            </div>
            <div class="card-note">
                Aguardam activação
            </div>
        </div>

    </section>

    <h2 class="section-title">Estado das licenças</h2>

    <section class="cards">

        <div class="card red">
            <div class="card-label">Expiradas</div>
            <div class="card-value">
                <?= number_format($licencasExpiradas) ?>
            </div>
        </div>

        <div class="card red">
            <div class="card-label">Suspensas</div>
            <div class="card-value">
                <?= number_format($licencasSuspensas) ?>
            </div>
        </div>

        <div class="card red">
            <div class="card-label">Canceladas</div>
            <div class="card-value">
                <?= number_format($licencasCanceladas) ?>
            </div>
        </div>

        <div class="card blue">
            <div class="card-label">Planos disponíveis</div>
            <div class="card-value">
                <?= number_format($planosActivos) ?>
            </div>
            <div class="card-note">
                <?= number_format($totalPlanos) ?> registados
            </div>
        </div>

    </section>

    <h2 class="section-title">Resumo financeiro</h2>

    <section class="cards">

        <div class="card green">
            <div class="card-label">Valor confirmado</div>
            <div class="card-value" style="font-size:21px">
                <?= h(formatarMZN($valorConfirmado)) ?>
            </div>
            <div class="card-note">
                Pagamentos confirmados
            </div>
        </div>

        <div class="card blue">
            <div class="card-label">Total de pagamentos</div>
            <div class="card-value">
                <?= number_format($totalPagamentos) ?>
            </div>
        </div>

        <div class="card orange">
            <div class="card-label">Pagamentos pendentes</div>
            <div class="card-value">
                <?= number_format($pagamentosPendentes) ?>
            </div>
        </div>

        <div class="card red">
            <div class="card-label">Pagamentos cancelados</div>
            <div class="card-value">
                <?= number_format($pagamentosCancelados) ?>
            </div>
            <div class="card-note">
                <?= number_format($pagamentosConfirmados) ?> confirmados
            </div>
        </div>

    </section>

    <section class="content-grid">

        <div class="panel">

            <h3>Actividade recente</h3>

            <table>

                <thead>
                    <tr>
                        <th>Evento</th>
                        <th>Instalação</th>
                        <th>Endereço IP</th>
                        <th>Data</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (empty($actividades)): ?>

                    <tr>
                        <td colspan="4" class="empty">
                            Nenhuma actividade registada.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($actividades as $atividade): ?>

                        <tr>
                            <td>
                                <strong>
                                    <?= h($atividade['evento']) ?>
                                </strong>
                                <?php if (!empty($atividade['descricao'])): ?>
                                    <br>
                                    <small>
                                        <?= h($atividade['descricao']) ?>
                                    </small>
                                <?php endif; ?>
                            </td>

                            <td>
                                <?= h($atividade['codigo_instalacao'] ?? 'N/A') ?>
                            </td>

                            <td>
                                <?= h($atividade['endereco_ip'] ?? 'N/A') ?>
                            </td>

                            <td>
                                <?= h($atividade['criado_em']) ?>
                            </td>
                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

        <div class="panel">

            <h3>Empresas recentes</h3>

            <table>

                <thead>
                    <tr>
                        <th>Empresa</th>
                        <th>Estado</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (empty($empresasRecentes)): ?>

                    <tr>
                        <td colspan="2" class="empty">
                            Nenhuma empresa registada.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($empresasRecentes as $empresa): ?>

                        <tr>

                            <td>
                                <strong>
                                    <?= h($empresa['nome_empresa']) ?>
                                </strong>
                                <br>
                                <small><?= h($empresa['email']) ?></small>
                            </td>

                            <td>
                                <span class="status status-<?= h($empresa['estado']) ?>">
                                    <?= h($empresa['estado']) ?>
                                </span>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

    <div class="footer">
        Mambo Licenças Central &copy; <?= date('Y') ?>
        | Painel Administrativo
    </div>

</main>

</body>
</html>
