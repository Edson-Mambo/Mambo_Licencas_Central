<?php

declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../../services/AutenticacaoApiService.php';
require_once __DIR__ . '/../../services/ProtecaoReplayService.php';
require_once __DIR__ . '/../../services/RateLimitService.php';
require_once __DIR__ . '/../../services/GestaoComandosDispositivosService.php';

exigirMetodo('POST');

$dados = receberJson();

$codigoInstalacao = $dados['codigo_instalacao'] ?? null;
$chaveApi = $dados['chave_api'] ?? null;
$timestamp = $dados['timestamp'] ?? null;
$nonce = $dados['nonce'] ?? null;

$comandoUuid = $dados['comando_uuid'] ?? null;
$sucesso = $dados['sucesso'] ?? null;
$resultado = $dados['resultado'] ?? null;
$erro = $dados['erro'] ?? null;

if (
    !is_string($codigoInstalacao) ||
    trim($codigoInstalacao) === '' ||
    !is_string($chaveApi) ||
    $chaveApi === '' ||
    !is_int($timestamp) ||
    !is_string($nonce) ||
    !is_string($comandoUuid) ||
    !is_bool($sucesso) ||
    ($resultado !== null && !is_string($resultado)) ||
    ($erro !== null && !is_string($erro))
) {
    respostaJson(false, 'Dados de confirmação inválidos.', [], 400);
}

$pdo = null;
$rateLimit = null;
$autenticacaoConcluida = false;
$ip = obterEnderecoIp();

try {
    $pdo = obterLigacaoApi();
    $rateLimit = new RateLimitService($pdo);

    $rateLimit->verificar($codigoInstalacao, $ip);

    if (strlen($chaveApi) < 32 || strlen($chaveApi) > 128) {
        $rateLimit->registarFalha($codigoInstalacao, $ip);

        respostaJson(
            false,
            'Autenticação recusada ou pedido inválido.',
            [],
            401
        );
    }

    $pdo->beginTransaction();

    $autenticacao = new AutenticacaoApiService($pdo);

    $instalacao = $autenticacao->autenticar(
        $codigoInstalacao,
        $chaveApi,
        $ip
    );

    $autenticacaoConcluida = true;

    $protecao = new ProtecaoReplayService($pdo);

    $protecao->validar(
        (int) $instalacao['instalacao_id'],
        $timestamp,
        $nonce
    );

    $pdo->commit();

    $servico = new GestaoComandosDispositivosService($pdo);

    $confirmacao = $servico->confirmar(
        (int) $instalacao['instalacao_id'],
        $comandoUuid,
        $sucesso,
        $resultado,
        $erro
    );

    respostaJson(
        true,
        'Confirmação do comando processada.',
        [
            'instalacao_id' => (int) $instalacao['instalacao_id'],
            'comando_uuid' => $comandoUuid,
            'confirmado' => $confirmacao['confirmado'],
            'repetido' => $confirmacao['repetido'],
            'estado' => $confirmacao['estado'],
            'estado_dispositivo' =>
                $confirmacao['estado_dispositivo'] ?? null
        ]
    );

} catch (InvalidArgumentException $e) {

    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    respostaJson(false, $e->getMessage(), [], 400);

} catch (PDOException $e) {

    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'Erro de base de dados na confirmação de comando: ' .
        $e->getMessage()
    );

    respostaJson(false, 'Erro interno do servidor.', [], 500);

} catch (RuntimeException $e) {

    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    if (!$autenticacaoConcluida && $rateLimit instanceof RateLimitService) {
        try {
            $rateLimit->registarFalha($codigoInstalacao, $ip);
        } catch (Throwable $erroRateLimit) {
            error_log($erroRateLimit->getMessage());
        }
    }

    $http = $autenticacaoConcluida ? 409 : 401;

    respostaJson(
        false,
        $autenticacaoConcluida
            ? $e->getMessage()
            : 'Autenticação recusada ou pedido inválido.',
        [],
        $http
    );

} catch (Throwable $e) {

    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'Erro interno na confirmação de comando: ' .
        $e->getMessage()
    );

    respostaJson(false, 'Erro interno do servidor.', [], 500);
}