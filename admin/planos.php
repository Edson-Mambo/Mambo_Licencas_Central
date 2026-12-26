<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

exigirAdmin();

$pdo = Database::conectar();

function ePlanos($valor): string
{
    return htmlspecialchars(
        (string)($valor ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function voltarPlanos(): never
{
    header('Location: planos.php');
    exit;
}

$mensagemSucesso = '';
$mensagemErro = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!validarTokenCSRF($_POST['csrf_token'] ?? '')) {
            throw new RuntimeException(
                'Sessão de segurança inválida. Actualize a página.'
            );
        }

        $planoId = (int)($_POST['plano_id'] ?? 0);
        $nome = trim((string)($_POST['nome'] ?? ''));
        $precoTexto = trim((string)($_POST['preco'] ?? ''));
        $descricao = trim((string)($_POST['descricao'] ?? ''));
        $estado = (string)($_POST['estado'] ?? '');

        if ($planoId <= 0) {
            throw new InvalidArgumentException(
                'Identificador do plano inválido.'
            );
        }

        if ($nome === '' || mb_strlen($nome) > 100) {
            throw new InvalidArgumentException(
                'O nome deve ter entre 1 e 100 caracteres.'
            );
        }

        $precoTexto = str_replace(',', '.', $precoTexto);

        if (
            $precoTexto === '' ||
            !is_numeric($precoTexto) ||
            !is_finite((float)$precoTexto) ||
            (float)$precoTexto < 0 ||
            (float)$precoTexto > 9999999999.99
        ) {
            throw new InvalidArgumentException(
                'Introduza um preço válido.'
            );
        }

        if (!in_array($estado, ['activo', 'inactivo'], true)) {
            throw new InvalidArgumentException(
                'Estado do plano inválido.'
            );
        }

        if (mb_strlen($descricao) > 10000) {
            throw new InvalidArgumentException(
                'A descrição é demasiado longa.'
            );
        }

        $stmt = $pdo->prepare(
            "SELECT id, codigo_tipo, duracao_dias
             FROM planos
             WHERE id = ?
             LIMIT 1"
        );

        $stmt->execute([$planoId]);
        $planoExistente = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$planoExistente) {
            throw new RuntimeException(
                'O plano seleccionado não existe.'
            );
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            "UPDATE planos
             SET nome = ?,
                 preco = ?,
                 descricao = ?,
                 estado = ?
             WHERE id = ?"
        );

        $stmt->execute([
            $nome,
            number_format((float)$precoTexto, 2, '.', ''),
            $descricao !== '' ? $descricao : null,
            $estado,
            $planoId
        ]);

        $pdo->commit();

        $_SESSION['planos_sucesso'] =
            'Plano actualizado com sucesso.';

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $_SESSION['planos_erro'] = $e->getMessage();
    }

    voltarPlanos();
}

$mensagemSucesso = $_SESSION['planos_sucesso'] ?? '';
$mensagemErro = $_SESSION['planos_erro'] ?? '';

unset(
    $_SESSION['planos_sucesso'],
    $_SESSION['planos_erro']
);

$planos = [];
$totalPlanos = 0;
$totalActivos = 0;
$totalInactivos = 0;
$erroCarregamento = '';

try {
    $stmt = $pdo->query(
        "SELECT
            id,
            nome,
            codigo_tipo,
            duracao_dias,
            preco,
            descricao,
            estado,
            criado_em
         FROM planos
         ORDER BY duracao_dias ASC, id ASC"
    );

    $planos = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $totalPlanos = count($planos);

    foreach ($planos as $plano) {
        if ($plano['estado'] === 'activo') {
            $totalActivos++;
        } else {
            $totalInactivos++;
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

    <title>Gestão de Planos | Mambo</title>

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
            max-width: 1250px;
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
            grid-template-columns: repeat(3, 1fr);
            gap: 15px;
            margin-bottom: 24px;
        }

        .card {
            background: #fff;
            border-radius: 9px;
            padding: 19px;
            box-shadow: 0 2px 8px rgba(20, 35, 55, .05);
        }

        .card span {
            display: block;
            color: #718096;
            font-size: 13px;
            margin-bottom: 9px;
        }

        .card strong {
            font-size: 27px;
        }

        .painel {
            background: #fff;
            border-radius: 9px;
            padding: 23px;
            margin-bottom: 22px;
            box-shadow: 0 2px 8px rgba(20, 35, 55, .05);
        }

        .painel h3 {
            margin: 0 0 8px;
            font-size: 18px;
        }

        .subtitulo {
            color: #718096;
            font-size: 13px;
            margin-bottom: 20px;
        }

        .plano {
            border: 1px solid #e4e9f0;
            border-radius: 8px;
            padding: 20px;
            margin-bottom: 18px;
        }

        .plano:last-child {
            margin-bottom: 0;
        }

        .plano-topo {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 18px;
        }

        .plano-topo h4 {
            margin: 0 0 5px;
            font-size: 17px;
        }

        .codigo {
            color: #718096;
            font-size: 12px;
        }

        .estado {
            display: inline-block;
            padding: 5px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: bold;
            text-transform: uppercase;
        }

        .activo {
            background: #e5f6eb;
            color: #19713c;
        }

        .inactivo {
            background: #fce8e8;
            color: #a52a2a;
        }

        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 15px;
        }

        .campo {
            margin-bottom: 5px;
        }

        .campo-completo {
            grid-column: 1 / -1;
        }

        label {
            display: block;
            font-size: 13px;
            font-weight: bold;
            margin-bottom: 7px;
        }

        input,
        select,
        textarea {
            width: 100%;
            padding: 11px;
            border: 1px solid #d8dee8;
            border-radius: 6px;
            font-family: inherit;
            font-size: 14px;
            color: #263449;
            background: #fff;
        }

        input[readonly] {
            background: #f3f5f9;
            color: #718096;
        }

        textarea {
            min-height: 75px;
            resize: vertical;
        }

        .rodape-form {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            flex-wrap: wrap;
            margin-top: 17px;
        }

        button {
            border: 0;
            border-radius: 6px;
            padding: 11px 17px;
            cursor: pointer;
            font-size: 13px;
            font-weight: bold;
            background: #1769aa;
            color: #fff;
        }

        .nota {
            color: #718096;
            font-size: 12px;
        }

        @media (max-width: 650px) {
            .cards {
                grid-template-columns: 1fr;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

            .campo-completo {
                grid-column: auto;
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
        <h2>Gestão de Planos</h2>
        <p>Configuração dos planos comerciais e respectivos preços.</p>
    </div>

    <?php if ($mensagemSucesso): ?>
        <div class="alerta sucesso">
            <?= ePlanos($mensagemSucesso) ?>
        </div>
    <?php endif; ?>

    <?php if ($mensagemErro): ?>
        <div class="alerta erro">
            <?= ePlanos($mensagemErro) ?>
        </div>
    <?php endif; ?>

    <?php if ($erroCarregamento): ?>
        <div class="alerta erro">
            Erro ao carregar planos:
            <?= ePlanos($erroCarregamento) ?>
        </div>
    <?php endif; ?>

    <section class="cards">

        <div class="card">
            <span>Total de planos</span>
            <strong><?= $totalPlanos ?></strong>
        </div>

        <div class="card">
            <span>Planos activos</span>
            <strong><?= $totalActivos ?></strong>
        </div>

        <div class="card">
            <span>Planos inactivos</span>
            <strong><?= $totalInactivos ?></strong>
        </div>

    </section>

    <section class="painel">

        <h3>Planos disponíveis</h3>

        <p class="subtitulo">
            Edite o nome, preço, descrição e disponibilidade de cada plano.
        </p>

        <?php if (!$planos): ?>

            <div class="alerta erro">
                Não existem planos registados.
            </div>

        <?php else: ?>

            <?php foreach ($planos as $plano): ?>

                <article class="plano">

                    <div class="plano-topo">

                        <div>
                            <h4><?= ePlanos($plano['nome']) ?></h4>

                            <span class="codigo">
                                Código: <?= ePlanos($plano['codigo_tipo']) ?>
                                | ID: <?= (int)$plano['id'] ?>
                            </span>
                        </div>

                        <span class="estado <?= ePlanos($plano['estado']) ?>">
                            <?= ePlanos($plano['estado']) ?>
                        </span>

                    </div>

                    <form method="POST" action="planos.php">

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= ePlanos($tokenCSRF) ?>"
                        >

                        <input
                            type="hidden"
                            name="plano_id"
                            value="<?= (int)$plano['id'] ?>"
                        >

                        <div class="form-grid">

                            <div class="campo">
                                <label>Nome do plano</label>

                                <input
                                    type="text"
                                    name="nome"
                                    maxlength="100"
                                    required
                                    value="<?= ePlanos($plano['nome']) ?>"
                                >
                            </div>

                            <div class="campo">
                                <label>Preço (MZN)</label>

                                <input
                                    type="number"
                                    name="preco"
                                    min="0"
                                    max="9999999999.99"
                                    step="0.01"
                                    required
                                    value="<?= ePlanos($plano['preco']) ?>"
                                >
                            </div>

                            <div class="campo">
                                <label>Código do plano (protegido)</label>

                                <input
                                    type="text"
                                    readonly
                                    value="<?= ePlanos($plano['codigo_tipo']) ?>"
                                >
                            </div>

                            <div class="campo">
                                <label>Duração (protegida)</label>

                                <input
                                    type="text"
                                    readonly
                                    value="<?= (int)$plano['duracao_dias'] ?> dias"
                                >
                            </div>

                            <div class="campo campo-completo">
                                <label>Descrição</label>

                                <textarea
                                    name="descricao"
                                    maxlength="10000"
                                ><?= ePlanos($plano['descricao']) ?></textarea>
                            </div>

                            <div class="campo">
                                <label>Estado do plano</label>

                                <select name="estado" required>
                                    <option
                                        value="activo"
                                        <?= $plano['estado'] === 'activo' ? 'selected' : '' ?>
                                    >
                                        Activo
                                    </option>

                                    <option
                                        value="inactivo"
                                        <?= $plano['estado'] === 'inactivo' ? 'selected' : '' ?>
                                    >
                                        Inactivo
                                    </option>
                                </select>
                            </div>

                        </div>

                        <div class="rodape-form">

                            <span class="nota">
                                Criado em:
                                <?= ePlanos($plano['criado_em']) ?>
                            </span>

                            <button type="submit">
                                Guardar alterações
                            </button>

                        </div>

                    </form>

                </article>

            <?php endforeach; ?>

        <?php endif; ?>

    </section>

    <section class="painel">

        <h3>Regras de gestão</h3>

        <p class="nota">
            Os códigos técnicos e as durações dos planos estão protegidos
            para preservar a compatibilidade com o serviço de emissão.
            Desactivar um plano impede novas emissões desse plano, mas não
            apaga nem altera as licenças já emitidas.
        </p>

    </section>

</main>

</body>
</html>
