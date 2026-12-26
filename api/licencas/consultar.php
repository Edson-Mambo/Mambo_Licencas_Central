
<?php

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../../services/AutenticacaoApiService.php';
require_once __DIR__ . '/../../services/ProtecaoReplayService.php';
require_once __DIR__ . '/../../services/RateLimitService.php';
require_once __DIR__ . '/../../services/ConsultaLicencasService.php';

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
    respostaJson(
        false,
        'Dados de consulta inválidos.',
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
        'Erro no Rate Limiting da consulta: ' .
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
            'Erro ao registar chave inválida: ' .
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

    $consulta = new ConsultaLicencasService($pdo);

    $licencas = $consulta->listarPorInstalacao(
        $resultado['instalacao_id']
    );

    $pdo->commit();

    respostaJson(
        true,
        'Licenças consultadas com sucesso.',
        [
            'instalacao_id' => $resultado['instalacao_id'],
            'codigo_instalacao' => $resultado['codigo_instalacao'],
            'total_licencas' => count($licencas),
            'licencas' => $licencas
        ]
    );

} catch (InvalidArgumentException $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    respostaJson(
        false,
        'Dados de consulta inválidos.',
        [],
        400
    );

} catch (RuntimeException $e) {

    if ($pdo->inTransaction()) {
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
        'Erro interno na consulta de licenças: ' .
        $e->getMessage()
    );

    respostaJson(
        false,
        'Erro interno do servidor.',
        [],
        500
    );
}
