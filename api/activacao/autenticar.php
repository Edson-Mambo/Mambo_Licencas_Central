
<?php

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../../services/AutenticacaoApiService.php';
require_once __DIR__ . '/../../services/ProtecaoReplayService.php';
require_once __DIR__ . '/../../services/RateLimitService.php';

exigirMetodo('POST');

$dados = receberJson();

$codigoInstalacao = $dados['codigo_instalacao'] ?? null;
$chaveApi = $dados['chave_api'] ?? null;
$timestamp = $dados['timestamp'] ?? null;
$nonce = $dados['nonce'] ?? null;

// Validar estrutura básica do pedido.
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
        'Dados de autenticação inválidos.',
        [],
        400
    );
}

$pdo = null;
$rateLimit = null;
$autenticacaoConcluida = false;

$ip = obterEnderecoIp();

try {

    // 1. Obter ligação partilhada.
    $pdo = obterLigacaoApi();

    // 2. Verificar limite de tentativas.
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
        'Erro no Rate Limiting: ' . $e->getMessage()
    );

    respostaJson(
        false,
        'Erro interno do servidor.',
        [],
        500
    );
}

// 3. Validar formato da chave.
// Chaves com formato incorrecto também contam como falha.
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

    // 4. Iniciar transacção única.
    $pdo->beginTransaction();

    // 5. Autenticar instalação.
    $autenticacao = new AutenticacaoApiService($pdo);

    $resultado = $autenticacao->autenticar(
        $codigoInstalacao,
        $chaveApi,
        $ip
    );

    $autenticacaoConcluida = true;

    // 6. Validar timestamp e nonce.
    $protecao = new ProtecaoReplayService($pdo);

    $protecao->validar(
        $resultado['instalacao_id'],
        $timestamp,
        $nonce
    );

    // 7. Confirmar transacção.
    $pdo->commit();

    // 8. Responder sucesso.
    respostaJson(
        true,
        'Instalação autenticada com sucesso.',
        [
            'instalacao_id' => $resultado['instalacao_id'],
            'empresa_id' => $resultado['empresa_id'],
            'codigo_instalacao' => $resultado['codigo_instalacao'],
            'estado' => $resultado['estado']
        ]
    );

} catch (InvalidArgumentException $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    respostaJson(
        false,
        'Dados de autenticação inválidos.',
        [],
        400
    );

} catch (RuntimeException $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // Não contar pedidos autenticados que falharam
    // apenas na protecção anti-replay.
    if (!$autenticacaoConcluida) {

        try {

            $rateLimit->registarFalha(
                $codigoInstalacao,
                $ip
            );

        } catch (Throwable $erroRateLimit) {

            error_log(
                'Erro ao registar tentativa falhada: ' .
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
        'Erro interno na API de autenticação: ' .
        $e->getMessage()
    );

    respostaJson(
        false,
        'Erro interno do servidor.',
        [],
        500
    );
}
