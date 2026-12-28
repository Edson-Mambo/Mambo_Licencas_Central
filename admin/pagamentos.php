<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/PagamentoService.php';
require_once __DIR__ . '/../services/ConsultaLicencasService.php';

exigirAdmin();

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$pdo = Database::conectar();

function ePagamentos($valor): string
{
    return htmlspecialchars((string)($valor ?? ''), ENT_QUOTES, 'UTF-8');
}

function voltarPagamentos(): never
{
    header('Location: pagamentos.php');
    exit;
}

function mensagemPagamento(string $tipo, string $mensagem): void
{
    $_SESSION['pagamentos_' . $tipo] = $mensagem;
}

$sucesso = $_SESSION['pagamentos_sucesso'] ?? '';
$erro = $_SESSION['pagamentos_erro'] ?? '';

unset($_SESSION['pagamentos_sucesso'], $_SESSION['pagamentos_erro']);

/*
|--------------------------------------------------------------------------
| PROCESSAMENTO DOS FORMULÁRIOS
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
                if (!validarTokenCSRF($_POST['csrf_token'] ?? null)) {
            throw new RuntimeException(
                'Sessão de segurança inválida. Actualize a página e tente novamente.'
            );
        }

        $servico = new PagamentoService();
        $acao = $_POST['acao'] ?? '';

        if ($acao === 'registar') {
            $licencaId = filter_var(
                $_POST['licenca_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            $valor = filter_var(
                $_POST['valor'] ?? null,
                FILTER_VALIDATE_FLOAT
            );

            $metodo = trim((string)($_POST['metodo'] ?? ''));
            $referencia = trim((string)($_POST['referencia'] ?? ''));
            $observacoes = trim((string)($_POST['observacoes'] ?? ''));

            if (!$licencaId || $licencaId <= 0) {
                throw new InvalidArgumentException('Seleccione uma licença válida.');
            }

            if ($valor === false || $valor <= 0) {
                throw new InvalidArgumentException('Introduza um valor de pagamento válido.');
            }

            if ($metodo === '') {
                throw new InvalidArgumentException('Indique o método de pagamento.');
            }

            $resultado = $servico->registarPagamento(
                $licencaId,
                (float)$valor,
                $metodo,
                $referencia !== '' ? $referencia : null,
                $observacoes !== '' ? $observacoes : null
            );

            mensagemPagamento(
                'sucesso',
                $resultado['mensagem'] ?? 'Pagamento registado com sucesso.'
            );

        } elseif ($acao === 'confirmar') {
            $pagamentoId = filter_var(
                $_POST['pagamento_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            if (!$pagamentoId || $pagamentoId <= 0) {
                throw new InvalidArgumentException('Pagamento inválido.');
            }

            $resultado = $servico->confirmarPagamento(
                $pagamentoId,
                $_SERVER['REMOTE_ADDR'] ?? null
            );

            mensagemPagamento(
                'sucesso',
                $resultado['mensagem'] ?? 'Pagamento confirmado e licença activada.'
            );

        } elseif ($acao === 'cancelar') {
            $pagamentoId = filter_var(
                $_POST['pagamento_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            if (!$pagamentoId || $pagamentoId <= 0) {
                throw new InvalidArgumentException('Pagamento inválido.');
            }

            $resultado = $servico->cancelarPagamento(
                $pagamentoId,
                $_SERVER['REMOTE_ADDR'] ?? null
            );

            mensagemPagamento(
                'sucesso',
                $resultado['mensagem'] ?? 'Pagamento cancelado.'
            );

        } else {
            throw new InvalidArgumentException('Operação não reconhecida.');
        }

    } catch (Throwable $ex) {
        mensagemPagamento('erro', $ex->getMessage());
    }

    voltarPagamentos();
}

/*
|--------------------------------------------------------------------------
| CONSULTA DOS PAGAMENTOS
|--------------------------------------------------------------------------
*/

$sqlPagamentos = "
    SELECT
        pg.id,
        pg.licenca_id,
        pg.valor,
        pg.metodo,
        pg.referencia,
        pg.data_pagamento,
        pg.estado,
        pg.observacoes,
        pg.criado_em,

        l.codigo_licenca,
        l.tipo AS tipo_licenca,
        l.estado AS estado_licenca,
        l.inicio,
        l.validade,

        e.nome_empresa,
        i.codigo_instalacao,
        i.nome_computador,

        pl.nome AS plano_nome

    FROM pagamentos pg

    INNER JOIN licencas l
        ON l.id = pg.licenca_id

    INNER JOIN instalacoes i
        ON i.id = l.instalacao_id

    INNER JOIN empresas e
        ON e.id = i.empresa_id

    INNER JOIN planos pl
        ON pl.id = l.plano_id

    ORDER BY pg.criado_em DESC, pg.id DESC
";

$pagamentos = $pdo->query($sqlPagamentos)->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| LICENÇAS DISPONÍVEIS PARA REGISTAR PAGAMENTO
|--------------------------------------------------------------------------
*/

$sqlLicencas = "
    SELECT
        l.id,
        l.codigo_licenca,
        l.tipo,
        e.nome_empresa,
        i.nome_computador,
        pl.nome AS plano_nome,
        pl.preco

    FROM licencas l

    INNER JOIN instalacoes i
        ON i.id = l.instalacao_id

    INNER JOIN empresas e
        ON e.id = i.empresa_id

    INNER JOIN planos pl
        ON pl.id = l.plano_id

    WHERE l.estado = 'pendente'
      AND l.tipo IN ('mensal', 'anual')
      AND NOT EXISTS (
          SELECT 1
          FROM pagamentos pg
          WHERE pg.licenca_id = l.id
            AND pg.estado IN ('pendente', 'confirmado')
      )

    ORDER BY l.criado_em DESC
";

$licencasDisponiveis = $pdo->query($sqlLicencas)->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| INDICADORES
|--------------------------------------------------------------------------
*/

$totalPagamentos = count($pagamentos);
$totalPendentes = 0;
$totalConfirmados = 0;
$totalCancelados = 0;
$valorConfirmado = 0.0;

foreach ($pagamentos as $pagamento) {
    if ($pagamento['estado'] === 'pendente') {
        $totalPendentes++;
    }

    if ($pagamento['estado'] === 'confirmado') {
        $totalConfirmados++;
        $valorConfirmado += (float)$pagamento['valor'];
    }

    if ($pagamento['estado'] === 'cancelado') {
        $totalCancelados++;
    }
}

function formatarDataPagamento(?string $data): string
{
    if (!$data) {
        return '—';
    }

    try {
        $dataObj = new DateTime($data, new DateTimeZone('UTC'));
        $dataObj->setTimezone(new DateTimeZone('Africa/Maputo'));

        return $dataObj->format('d/m/Y H:i');
    } catch (Throwable $ex) {
        return $data;
    }
}

$tokenCSRF = gerarTokenCSRF();

?>
<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pagamentos | Mambo Licenças Central</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 25px;
            background: #f1f5f9;
            color: #1e293b;
            font-family: Arial, sans-serif;
        }

        .container {
            max-width: 1500px;
            margin: auto;
        }

        .topo {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 25px;
        }

        h1 {
            margin: 0 0 8px;
            color: #0f172a;
        }

        .subtitulo {
            color: #64748b;
            margin: 0;
        }

        .voltar {
            display: inline-block;
            padding: 11px 17px;
            background: #1e293b;
            color: white;
            text-decoration: none;
            border-radius: 7px;
        }

        .resumo {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 15px;
            margin-bottom: 25px;
        }

        .cartao {
            background: white;
            padding: 20px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0,0,0,.05);
        }

        .cartao small {
            color: #64748b;
        }

        .cartao h2 {
            margin: 10px 0 0;
            font-size: 25px;
        }

        .secao {
            background: white;
            padding: 22px;
            border-radius: 10px;
            margin-bottom: 25px;
            box-shadow: 0 2px 8px rgba(0,0,0,.05);
        }

        .secao h2 {
            margin-top: 0;
            font-size: 19px;
        }

        .formulario {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
            gap: 15px;
            align-items: end;
        }

        label {
            display: block;
            margin-bottom: 7px;
            font-weight: bold;
            font-size: 13px;
        }

        input, select, textarea {
            width: 100%;
            padding: 11px;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            background: white;
        }

        textarea {
            resize: vertical;
            min-height: 42px;
        }

        button {
            border: 0;
            padding: 11px 15px;
            border-radius: 6px;
            cursor: pointer;
            font-weight: bold;
        }

        .btn-principal {
            background: #1d4ed8;
            color: white;
        }

        .btn-confirmar {
            background: #15803d;
            color: white;
        }

        .btn-cancelar {
            background: #b91c1c;
            color: white;
        }

        .alerta {
            padding: 13px 16px;
            border-radius: 7px;
            margin-bottom: 18px;
        }

        .alerta.sucesso {
            background: #dcfce7;
            color: #166534;
        }

        .alerta.erro {
            background: #fee2e2;
            color: #991b1b;
        }

        .tabela-container {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1100px;
        }

        th, td {
            padding: 12px;
            border-bottom: 1px solid #e2e8f0;
            text-align: left;
            font-size: 13px;
            vertical-align: top;
        }

        th {
            background: #f8fafc;
            color: #475569;
        }

        .estado {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: bold;
        }

        .pendente {
            background: #fef3c7;
            color: #92400e;
        }

        .confirmado {
            background: #dcfce7;
            color: #166534;
        }

        .cancelado {
            background: #fee2e2;
            color: #991b1b;
        }

        .acoes {
            display: flex;
            gap: 7px;
            flex-wrap: wrap;
        }

        .acoes form {
            margin: 0;
        }

        .vazio {
            padding: 20px;
            text-align: center;
            color: #64748b;
        }

        @media(max-width: 600px) {
            body {
                padding: 12px;
            }

            .secao {
                padding: 15px;
            }
        }
    </style>
</head>

<body>

<div class="container">

    <div class="topo">
        <div>
            <h1>Gestão de Pagamentos</h1>
            <p class="subtitulo">
                Registo, confirmação e histórico financeiro das licenças.
            </p>
        </div>

        <a href="dashboard.php" class="voltar">Voltar ao painel</a>
    </div>

    <?php if ($sucesso): ?>
        <div class="alerta sucesso">
            <?= ePagamentos($sucesso) ?>
        </div>
    <?php endif; ?>

    <?php if ($erro): ?>
        <div class="alerta erro">
            <?= ePagamentos($erro) ?>
        </div>
    <?php endif; ?>

    <div class="resumo">

        <div class="cartao">
            <small>Total de pagamentos</small>
            <h2><?= $totalPagamentos ?></h2>
        </div>

        <div class="cartao">
            <small>Pagamentos pendentes</small>
            <h2><?= $totalPendentes ?></h2>
        </div>

        <div class="cartao">
            <small>Pagamentos confirmados</small>
            <h2><?= $totalConfirmados ?></h2>
        </div>

        <div class="cartao">
            <small>Pagamentos cancelados</small>
            <h2><?= $totalCancelados ?></h2>
        </div>

        <div class="cartao">
            <small>Valor confirmado</small>
            <h2><?= number_format($valorConfirmado, 2, ',', '.') ?> MZN</h2>
        </div>

    </div>

    <div class="secao">

        <h2>Registar novo pagamento</h2>

        <?php if (count($licencasDisponiveis) > 0): ?>

            <form method="POST" class="formulario">

                <input type="hidden" name="csrf_token"
                       value="<?= ePagamentos($tokenCSRF) ?>">

                <input type="hidden" name="acao" value="registar">

                <div>
                    <label>Licença comercial</label>

                    <select name="licenca_id" required>
                        <option value="">Seleccione uma licença</option>

                        <?php foreach ($licencasDisponiveis as $licenca): ?>
                            <option value="<?= (int)$licenca['id'] ?>">
                                <?= ePagamentos($licenca['nome_empresa']) ?>
                                -
                                <?= ePagamentos($licenca['plano_nome']) ?>
                                -
                                <?= ePagamentos($licenca['codigo_licenca']) ?>
                            </option>
                        <?php endforeach; ?>

                    </select>
                </div>

                <div>
                    <label>Valor recebido (MZN)</label>
                    <input type="number" name="valor"
                           min="0.01" step="0.01" required>
                </div>

                <div>
                    <label>Método de pagamento</label>
                    <select name="metodo" required>
                        <option value="">Seleccione</option>
                        <option value="M-Pesa">M-Pesa</option>
                        <option value="e-Mola">e-Mola</option>
                        <option value="Transferência bancária">Transferência bancária</option>
                        <option value="Depósito bancário">Depósito bancário</option>
                        <option value="Numerário">Numerário</option>
                        <option value="Outro">Outro</option>
                    </select>
                </div>

                <div>
                    <label>Referência</label>
                    <input type="text" name="referencia"
                           maxlength="120"
                           placeholder="Referência da transacção">
                </div>

                <div>
                    <label>Observações</label>
                    <input type="text" name="observacoes"
                           placeholder="Observações adicionais">
                </div>

                <div>
                    <button type="submit" class="btn-principal">
                        Registar pagamento
                    </button>
                </div>

            </form>

        <?php else: ?>

            <p class="vazio">
                Não existem licenças comerciais pendentes disponíveis
                para registar pagamento.
            </p>

        <?php endif; ?>

    </div>

    <div class="secao">

        <h2>Histórico de pagamentos</h2>

        <div class="tabela-container">

            <table>

                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Empresa</th>
                        <th>Plano</th>
                        <th>Licença</th>
                        <th>Valor</th>
                        <th>Método</th>
                        <th>Referência</th>
                        <th>Data</th>
                        <th>Estado</th>
                        <th>Acções</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (count($pagamentos) === 0): ?>

                    <tr>
                        <td colspan="10" class="vazio">
                            Ainda não existem pagamentos registados.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($pagamentos as $pagamento): ?>

                        <tr>

                            <td>#<?= (int)$pagamento['id'] ?></td>

                            <td>
                                <strong><?= ePagamentos($pagamento['nome_empresa']) ?></strong>
                                <br>
                                <small><?= ePagamentos($pagamento['nome_computador']) ?></small>
                            </td>

                            <td><?= ePagamentos($pagamento['plano_nome']) ?></td>

                            <td>
                                <?= ePagamentos($pagamento['codigo_licenca']) ?>
                                <br>
                                <small>
                                    Estado da licença:
                                    <?= ePagamentos($pagamento['estado_licenca']) ?>
                                </small>
                            </td>

                            <td>
                                <strong>
                                    <?= number_format((float)$pagamento['valor'], 2, ',', '.') ?>
                                    MZN
                                </strong>
                            </td>

                            <td><?= ePagamentos($pagamento['metodo']) ?></td>

                            <td><?= ePagamentos($pagamento['referencia'] ?: '—') ?></td>

                            <td>
                                <?= ePagamentos(
                                    formatarDataPagamento(
                                        $pagamento['data_pagamento'] ?: $pagamento['criado_em']
                                    )
                                ) ?>
                            </td>

                            <td>
                                <span class="estado <?= ePagamentos($pagamento['estado']) ?>">
                                    <?= ePagamentos(ucfirst($pagamento['estado'])) ?>
                                </span>
                            </td>

                            <td>

                                <div class="acoes">

                                    <?php if ($pagamento['estado'] === 'pendente'): ?>

                                        <form method="POST"
                                              onsubmit="return confirm('Confirma que recebeu este pagamento? A licença será activada.');">

                                            <input type="hidden" name="csrf_token"
                                                   value="<?= ePagamentos($tokenCSRF) ?>">

                                            <input type="hidden" name="acao"
                                                   value="confirmar">

                                            <input type="hidden" name="pagamento_id"
                                                   value="<?= (int)$pagamento['id'] ?>">

                                            <button type="submit" class="btn-confirmar">
                                                Confirmar
                                            </button>

                                        </form>

                                        <form method="POST"
                                              onsubmit="return confirm('Tem a certeza de que pretende cancelar este pagamento?');">

                                            <input type="hidden" name="csrf_token"
                                                   value="<?= ePagamentos($tokenCSRF) ?>">

                                            <input type="hidden" name="acao"
                                                   value="cancelar">

                                            <input type="hidden" name="pagamento_id"
                                                   value="<?= (int)$pagamento['id'] ?>">

                                            <button type="submit" class="btn-cancelar">
                                                Cancelar
                                            </button>

                                        </form>

                                    <?php else: ?>

                                        <span>Sem acções</span>

                                    <?php endif; ?>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</div>

</body>
</html>
