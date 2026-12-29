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

if (
    !is_string($codigoInstalacao) ||
    trim($codigoInstalacao) === '' ||
    !is_string($chaveApi) ||
    $chaveApi === '' ||
    !is_int($timestamp) ||
    !is_string($nonce)
) {
    respostaJson(false, 'Dados de autenticação inválidos.', [], 400);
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

    $resultado = $servico->obterPendentes(
        (int) $instalacao['instalacao_id']
    );

    respostaJson(
        true,
        'Consulta de comandos concluída.',
        [
            'instalacao_id' => (int) $instalacao['instalacao_id'],
            'total' => $resultado['total'],
            'comandos' => $resultado['comandos']
        ]
    );

} catch (InvalidArgumentException $e) {

    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    respostaJson(false, $e->getMessage(), [], 400);

} catch (RuntimeException $e) {

    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    if (!$autenticacaoConcluida && $rateLimit instanceof RateLimitService) {
        try {
            $rateLimit->registarFalha($codigoInstalacao, $ip);
        } catch (Throwable $erro) {
            error_log($erro->getMessage());
        }
    }

    respostaJson(
        false,
        'Autenticação recusada, pedido inválido ou limite de tentativas atingido.',
        [],
        401
    );

} catch (Throwable $e) {

    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'Erro ao consultar comandos de dispositivos: ' .
        $e->getMessage()
    );

    respostaJson(false, 'Erro interno do servidor.', [], 500);
}