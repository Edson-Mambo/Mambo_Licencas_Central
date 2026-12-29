<?php

declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../../services/AutenticacaoApiService.php';
require_once __DIR__ . '/../../services/ProtecaoReplayService.php';
require_once __DIR__ . '/../../services/RateLimitService.php';
require_once __DIR__ . '/../../services/SincronizacaoDispositivosService.php';

exigirMetodo('POST');

$dados = receberJson();

$codigoInstalacao = $dados['codigo_instalacao'] ?? null;
$chaveApi = $dados['chave_api'] ?? null;
$timestamp = $dados['timestamp'] ?? null;
$nonce = $dados['nonce'] ?? null;
$dispositivos = $dados['dispositivos'] ?? null;

if (
    !is_string($codigoInstalacao) ||
    trim($codigoInstalacao) === '' ||
    !is_string($chaveApi) ||
    $chaveApi === '' ||
    !is_int($timestamp) ||
    !is_string($nonce) ||
    !is_array($dispositivos) ||
    !array_is_list($dispositivos) ||
    count($dispositivos) > 100
) {
    respostaJson(
        false,
        'Dados de sincronização inválidos.',
        [],
        400
    );
}

$pdo = null;
$rateLimit = null;
$autenticacaoConcluida = false;

$ip = obterEnderecoIp();

try {
    $pdo = obterLigacaoApi();

    $rateLimit = new RateLimitService($pdo);

    $rateLimit->verificar(
        $codigoInstalacao,
        $ip
    );

} catch (RuntimeException $e) {

    respostaJson(
        false,
        'Limite de tentativas atingido. Tente novamente mais tarde.',
        [],
        429
    );

} catch (Throwable $e) {

    error_log(
        'Erro no Rate Limiting da sincronização de dispositivos: ' .
        $e->getMessage()
    );

    respostaJson(
        false,
        'Erro interno do servidor.',
        [],
        500
    );
}

if (strlen($chaveApi) < 32 || strlen($chaveApi) > 128) {

    try {
        $rateLimit->registarFalha(
            $codigoInstalacao,
            $ip
        );
    } catch (Throwable $e) {
        error_log(
            'Erro ao registar chave inválida na sincronização: ' .
            $e->getMessage()
        );
    }

    respostaJson(
        false,
        'Autenticação recusada ou pedido inválido.',
        [],
        401
    );
}

try {
    $pdo->beginTransaction();

    $autenticacao = new AutenticacaoApiService($pdo);

    $resultado = $autenticacao->autenticar(
        $codigoInstalacao,
        $chaveApi,
        $ip
    );

    $autenticacaoConcluida = true;

    $protecao = new ProtecaoReplayService($pdo);

    $protecao->validar(
        $resultado['instalacao_id'],
        $timestamp,
        $nonce
    );

    $servico = new SincronizacaoDispositivosService($pdo);

    $sincronizacao = $servico->sincronizar(
        (int) $resultado['instalacao_id'],
        $dispositivos
    );

    $pdo->commit();

    respostaJson(
        true,
        'Dispositivos sincronizados com sucesso.',
        [
            'instalacao_id' => (int) $resultado['instalacao_id'],
            'codigo_instalacao' => $resultado['codigo_instalacao'],
            'total_recebido' => $sincronizacao['total_recebido'],
            'sincronizado' => true
        ]
    );

} catch (InvalidArgumentException $e) {

    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    respostaJson(
        false,
        $e->getMessage(),
        [],
        400
    );

} catch (RuntimeException $e) {

    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    if (!$autenticacaoConcluida) {
        try {
            $rateLimit->registarFalha(
                $codigoInstalacao,
                $ip
            );
        } catch (Throwable $erroRateLimit) {
            error_log(
                'Erro ao registar falha de autenticação: ' .
                $erroRateLimit->getMessage()
            );
        }
    }

    respostaJson(
        false,
        'Autenticação recusada ou pedido inválido.',
        [],
        401
    );

} catch (Throwable $e) {

    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'Erro interno na sincronização de dispositivos: ' .
        $e->getMessage()
    );

    respostaJson(
        false,
        'Erro interno do servidor.',
        [],
        500
    );
}