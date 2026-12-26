<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/EmissaoLicencaService.php';
require_once __DIR__ . '/../services/ConsultaLicencasService.php';
require_once __DIR__ . '/../services/GestaoLicencaService.php';

exigirAdmin();

$pdo = Database::conectar();

function eLicencas($valor): string
{
    return htmlspecialchars(
        (string)($valor ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function dataMaputoLicencas(?string $data): string
{
    if (!$data) {
        return '—';
    }

    try {
        $utc = new DateTimeZone('UTC');
        $maputo = new DateTimeZone('Africa/Maputo');

        return (new DateTimeImmutable($data, $utc))
            ->setTimezone($maputo)
            ->format('d/m/Y H:i');
    } catch (Throwable $e) {
        return $data;
    }
}

function voltarLicencas(): never
{
    header('Location: licencas.php');
    exit;
}

/*
|--------------------------------------------------------------------------
| PROCESSAMENTO DOS FORMULÁRIOS
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!validarTokenCSRF($_POST['csrf_token'] ?? '')) {
            throw new RuntimeException(
                'Sessão de segurança inválida. Actualize a página e tente novamente.'
            );
        }

        $acao = (string)($_POST['acao'] ?? '');

        if ($acao === 'emitir') {
            $codigoInstalacao = trim(
                (string)($_POST['codigo_instalacao'] ?? '')
            );

            $planoId = (int)($_POST['plano_id'] ?? 0);

            if ($codigoInstalacao === '' || $planoId <= 0) {
                throw new InvalidArgumentException(
                    'Seleccione uma instalação e um plano válidos.'
                );
            }

            $servico = new EmissaoLicencaService();

            $resultado = $servico->emitir(
                $codigoInstalacao,
                $planoId
            );

            $_SESSION['licencas_sucesso'] =
                'Licença emitida com sucesso.';

        } elseif ($acao === 'alterar_estado') {
            $licencaId = (int)($_POST['licenca_id'] ?? 0);
            $novoEstado = (string)($_POST['novo_estado'] ?? '');

            if ($licencaId <= 0) {
                throw new InvalidArgumentException(
                    'Identificador de licença inválido.'
                );
            }

            if (!in_array(
                $novoEstado,
                ['activa', 'suspensa', 'cancelada'],
                true
            )) {
                throw new InvalidArgumentException(
                    'Estado solicitado inválido.'
                );
            }

            $gestao = new GestaoLicencaService();

            $gestao->alterarEstado(
                $licencaId,
                $novoEstado,
                'Alteração efectuada através do painel administrativo.',
                $_SERVER['REMOTE_ADDR'] ?? null
            );

            $_SESSION['licencas_sucesso'] =
                'Estado da licença actualizado com sucesso.';

        } else {
            throw new InvalidArgumentException(
                'Operação não reconhecida.'
            );
        }

    } catch (Throwable $e) {
        $_SESSION['licencas_erro'] = $e->getMessage();
    }

    voltarLicencas();
}

/*
|--------------------------------------------------------------------------
| MENSAGENS
|--------------------------------------------------------------------------
*/

$mensagemSucesso = $_SESSION['licencas_sucesso'] ?? '';
$mensagemErro = $_SESSION['licencas_erro'] ?? '';

unset(
    $_SESSION['licencas_sucesso'],
    $_SESSION['licencas_erro']
);

/*
|--------------------------------------------------------------------------
| CARREGAMENTO DOS DADOS
|--------------------------------------------------------------------------
*/

$erroCarregamento = '';

$licencas = [];
$instalacoes = [];
$planos = [];

$totalLicencas = 0;
$totalActivas = 0;
$totalPendentes = 0;
$totalSuspensas = 0;
$totalExpiradas = 0;
$totalCanceladas = 0;

try {
    $consulta = new ConsultaLicencasService($pdo);
    $licencas = $consulta->listar();

    $stmt = $pdo->query(
        "SELECT
            id,
            codigo_instalacao,
            nome_computador
         FROM instalacoes
         WHERE estado = 'activa'
         ORDER BY id DESC"
    );

    $instalacoes = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->query(
        "SELECT
            id,
            nome,
            codigo_tipo,
            duracao_dias,
            preco,
            descricao
         FROM planos
         WHERE estado = 'activo'
         ORDER BY duracao_dias ASC, id ASC"
    );

    $planos = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $totalLicencas = count($licencas);

    foreach ($licencas as $licenca) {
        switch ($licenca['estado']) {
            case 'activa':
                $totalActivas++;
                break;

            case 'pendente':
                $totalPendentes++;
                break;

            case 'suspensa':
                $totalSuspensas++;
                break;

            case 'expirada':
                $totalExpiradas++;
                break;

            case 'cancelada':
                $totalCanceladas++;
                break;
        }
    }

} catch (Throwable $e) {
    $erroCarregamento = $e->getMessage();
}

$tokenCSRF = gerarTokenCSRF();

?>
<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Gestão de Licenças | Mambo</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, Helvetica, sans-serif;
            background: #f3f5f9;
            color: #263449;
        }

        .topbar {
            background: #17243a;
            color: #fff;
            padding: 17px 30px;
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

        .topbar a {
            color: #fff;
            text-decoration: none;
            background: #30435f;
            padding: 9px 14px;
            border-radius: 6px;
            font-size: 13px;
        }

        .container {
            max-width: 1450px;
            margin: 25px auto;
            padding: 0 20px 40px;
        }

        .titulo {
            margin-bottom: 20px;
        }

        .titulo h2 {
            margin: 0 0 7px;
            font-size: 25px;
        }

        .titulo p {
            margin: 0;
            color: #718096;
            font-size: 14px;
        }

        .alerta {
            padding: 13px 16px;
            border-radius: 7px;
            margin-bottom: 17px;
            font-size: 14px;
        }

        .sucesso {
            background: #e6f7ed;
            color: #176b3a;
        }

        .erro {
            background: #fdeaea;
            color: #a52a2a;
        }

        .cards {
            display: grid;
            grid-template-columns: repeat(6, minmax(130px, 1fr));
            gap: 13px;
            margin-bottom: 25px;
        }

        .card {
            background: #fff;
            border-radius: 9px;
            padding: 18px;
            box-shadow: 0 2px 8px rgba(20, 35, 55, .05);
        }

        .card span {
            display: block;
            color: #718096;
            font-size: 12px;
            margin-bottom: 10px;
        }

        .card strong {
            font-size: 25px;
        }

        .painel {
            background: #fff;
            border-radius: 9px;
            padding: 23px;
            margin-bottom: 23px;
            box-shadow: 0 2px 8px rgba(20, 35, 55, .05);
        }

        .painel h3 {
            margin: 0 0 19px;
            font-size: 18px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr auto;
            gap: 15px;
            align-items: end;
        }

        label {
            display: block;
            font-size: 13px;
            font-weight: bold;
            margin-bottom: 7px;
        }

        input,
        select {
            width: 100%;
            padding: 11px;
            border: 1px solid #d8dee8;
            border-radius: 6px;
            background: #fff;
            color: #263449;
            font-size: 14px;
        }

        button,
        .botao {
            border: 0;
            border-radius: 6px;
            padding: 10px 13px;
            cursor: pointer;
            font-size: 13px;
            font-weight: bold;
            text-decoration: none;
            display: inline-block;
        }

        .primario {
            background: #1769aa;
            color: #fff;
        }

        .secundario {
            background: #e9eef5;
            color: #263449;
        }

        .perigo {
            background: #fdeaea;
            color: #a52a2a;
        }

        .tabela-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1050px;
        }

        th,
        td {
            padding: 12px 10px;
            border-bottom: 1px solid #edf0f4;
            text-align: left;
            font-size: 13px;
            vertical-align: middle;
        }

        th {
            color: #65748b;
            background: #f8f9fb;
            font-size: 12px;
        }

        .estado {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: bold;
            text-transform: uppercase;
        }

        .activa {
            background: #e5f6eb;
            color: #19713c;
        }

        .pendente {
            background: #fff4d9;
            color: #936400;
        }

        .suspensa {
            background: #ffeadb;
            color: #a64c13;
        }

        .expirada,
        .cancelada {
            background: #fce8e8;
            color: #a52a2a;
        }

        .acoes {
            display: flex;
            gap: 6px;
            flex-wrap: wrap;
        }

        .acoes form {
            margin: 0;
        }

        .vazio {
            text-align: center;
            padding: 25px;
            color: #718096;
        }

        .nota {
            font-size: 12px;
            color: #718096;
            margin-top: 13px;
        }

        @media (max-width: 1000px) {
            .cards {
                grid-template-columns: repeat(3, 1fr);
            }

            .form-grid {
                grid-template-columns: 1fr 1fr;
            }

            .form-grid button {
                grid-column: 1 / -1;
            }
        }

        @media (max-width: 600px) {
            .cards {
                grid-template-columns: repeat(2, 1fr);
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

            .container {
                padding: 0 12px 30px;
            }

            .painel {
                padding: 16px;
            }
        }
    </style>
</head>

<body>

<header class="topbar">
    <h1>MAMBO LICENÇAS CENTRAL</h1>

    <a href="dashboard.php">Voltar ao painel</a>
</header>

<main class="container">

    <div class="titulo">
        <h2>Gestão de Licenças</h2>
        <p>Emissão, consulta e controlo das licenças das instalações.</p>
    </div>

    <?php if ($mensagemSucesso): ?>
        <div class="alerta sucesso">
            <?= eLicencas($mensagemSucesso) ?>
        </div>
    <?php endif; ?>

    <?php if ($mensagemErro): ?>
        <div class="alerta erro">
            <?= eLicencas($mensagemErro) ?>
        </div>
    <?php endif; ?>

    <?php if ($erroCarregamento): ?>
        <div class="alerta erro">
            Erro ao carregar dados: <?= eLicencas($erroCarregamento) ?>
        </div>
    <?php endif; ?>

    <section class="cards">

        <div class="card">
            <span>Total de licenças</span>
            <strong><?= $totalLicencas ?></strong>
        </div>

        <div class="card">
            <span>Activas</span>
            <strong><?= $totalActivas ?></strong>
        </div>

        <div class="card">
            <span>Pendentes</span>
            <strong><?= $totalPendentes ?></strong>
        </div>

        <div class="card">
            <span>Suspensas</span>
            <strong><?= $totalSuspensas ?></strong>
        </div>

        <div class="card">
            <span>Expiradas</span>
            <strong><?= $totalExpiradas ?></strong>
        </div>

        <div class="card">
            <span>Canceladas</span>
            <strong><?= $totalCanceladas ?></strong>
        </div>

    </section>

    <section class="painel">

        <h3>Emitir nova licença</h3>

        <?php if (!$instalacoes): ?>

            <div class="alerta erro">
                Não existem instalações activas disponíveis para emissão.
            </div>

        <?php elseif (!$planos): ?>

            <div class="alerta erro">
                Não existem planos activos disponíveis.
            </div>

        <?php else: ?>

            <form method="POST" action="licencas.php">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= eLicencas($tokenCSRF) ?>"
                >

                <input
                    type="hidden"
                    name="acao"
                    value="emitir"
                >

                <div class="form-grid">

                    <div>
                        <label for="codigo_instalacao">
                            Instalação
                        </label>

                        <select
                            name="codigo_instalacao"
                            id="codigo_instalacao"
                            required
                        >
                            <option value="">Seleccione a instalação</option>

                            <?php foreach ($instalacoes as $instalacao): ?>
                                <option value="<?= eLicencas($instalacao['codigo_instalacao']) ?>">
                                    <?= eLicencas($instalacao['codigo_instalacao']) ?>
                                    — <?= eLicencas($instalacao['nome_computador']) ?>
                                </option>
                            <?php endforeach; ?>

                        </select>
                    </div>

                    <div>
                        <label for="plano_id">
                            Plano
                        </label>

                        <select
                            name="plano_id"
                            id="plano_id"
                            required
                        >
                            <option value="">Seleccione o plano</option>

                            <?php foreach ($planos as $plano): ?>
                                <option value="<?= (int)$plano['id'] ?>">
                                    <?= eLicencas($plano['nome']) ?>
                                    — <?= (int)$plano['duracao_dias'] ?> dias
                                    — <?= number_format((float)$plano['preco'], 2, ',', '.') ?> MZN
                                </option>
                            <?php endforeach; ?>

                        </select>
                    </div>

                    <button
                        type="submit"
                        class="primario"
                        onclick="return confirm('Confirma a emissão desta licença?');"
                    >
                        Emitir licença
                    </button>

                </div>

                <p class="nota">
                    A emissão utiliza o serviço central existente, incluindo
                    as regras de teste gratuito, renovação acumulada e assinatura digital.
                </p>

            </form>

        <?php endif; ?>

    </section>

    <section class="painel">

        <h3>Licenças registadas</h3>

        <div class="tabela-wrapper">

            <table>

                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Código da licença</th>
                        <th>Empresa</th>
                        <th>Instalação</th>
                        <th>Plano</th>
                        <th>Início</th>
                        <th>Validade</th>
                        <th>Estado</th>
                        <th>Acções</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if (!$licencas): ?>

                        <tr>
                            <td colspan="9" class="vazio">
                                Ainda não existem licenças registadas.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($licencas as $licenca): ?>

                            <?php
                                $estado = (string)$licenca['estado'];
                            ?>

                            <tr>

                                <td>
                                    <?= (int)$licenca['id'] ?>
                                </td>

                                <td>
                                    <strong>
                                        <?= eLicencas($licenca['codigo_licenca']) ?>
                                    </strong>
                                </td>

                                <td>
                                    <?= eLicencas($licenca['empresa_nome']) ?>
                                </td>

                                <td>
                                    <?= eLicencas($licenca['codigo_instalacao']) ?>
                                    <br>
                                    <small>
                                        <?= eLicencas($licenca['nome_computador']) ?>
                                    </small>
                                </td>

                                <td>
                                    <?= eLicencas($licenca['plano_nome']) ?>
                                    <br>
                                    <small>
                                        <?= eLicencas($licenca['tipo']) ?>
                                    </small>
                                </td>

                                <td>
                                    <?= eLicencas(dataMaputoLicencas($licenca['inicio'])) ?>
                                </td>

                                <td>
                                    <?= eLicencas(dataMaputoLicencas($licenca['validade'])) ?>
                                </td>

                                <td>
                                    <span class="estado <?= eLicencas($estado) ?>">
                                        <?= eLicencas($estado) ?>
                                    </span>
                                </td>

                                <td>

                                    <div class="acoes">

                                        <?php if ($estado === 'activa'): ?>

                                            <form method="POST" action="licencas.php"
                                                  onsubmit="return confirm('Confirma a suspensão desta licença?');">

                                                <input type="hidden" name="csrf_token"
                                                       value="<?= eLicencas($tokenCSRF) ?>">

                                                <input type="hidden" name="acao"
                                                       value="alterar_estado">

                                                <input type="hidden" name="licenca_id"
                                                       value="<?= (int)$licenca['id'] ?>">

                                                <input type="hidden" name="novo_estado"
                                                       value="suspensa">

                                                <button type="submit" class="secundario">
                                                    Suspender
                                                </button>

                                            </form>

                                            <form method="POST" action="licencas.php"
                                                  onsubmit="return confirm('ATENÇÃO: o cancelamento é definitivo. Confirma?');">

                                                <input type="hidden" name="csrf_token"
                                                       value="<?= eLicencas($tokenCSRF) ?>">

                                                <input type="hidden" name="acao"
                                                       value="alterar_estado">

                                                <input type="hidden" name="licenca_id"
                                                       value="<?= (int)$licenca['id'] ?>">

                                                <input type="hidden" name="novo_estado"
                                                       value="cancelada">

                                                <button type="submit" class="perigo">
                                                    Cancelar
                                                </button>

                                            </form>

                                        <?php elseif ($estado === 'suspensa'): ?>

                                            <form method="POST" action="licencas.php"
                                                  onsubmit="return confirm('Confirma a activação desta licença?');">

                                                <input type="hidden" name="csrf_token"
                                                       value="<?= eLicencas($tokenCSRF) ?>">

                                                <input type="hidden" name="acao"
                                                       value="alterar_estado">

                                                <input type="hidden" name="licenca_id"
                                                       value="<?= (int)$licenca['id'] ?>">

                                                <input type="hidden" name="novo_estado"
                                                       value="activa">

                                                <button type="submit" class="primario">
                                                    Activar
                                                </button>

                                            </form>

                                        <?php else: ?>

                                            <span class="nota">
                                                Sem acções disponíveis
                                            </span>

                                        <?php endif; ?>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

        <p class="nota">
            As licenças pendentes, expiradas e canceladas não podem ser alteradas
            através desta tabela. O histórico de alterações é registado pelo serviço central.
        </p>

    </section>

</main>

</body>
</html>
