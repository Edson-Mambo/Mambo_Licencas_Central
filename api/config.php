<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate');

date_default_timezone_set('UTC');

function respostaJson(
    bool $sucesso,
    string $mensagem,
    array $dados = [],
    int $codigoHttp = 200
): void {
    http_response_code($codigoHttp);

    echo json_encode(
        [
            'sucesso' => $sucesso,
            'mensagem' => $mensagem,
            'dados' => $dados
        ],
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES
    );

    exit;
}

function exigirMetodo(string $metodo): void
{
    $metodoActual = $_SERVER['REQUEST_METHOD'] ?? '';

    if ($metodoActual !== strtoupper($metodo)) {
        header('Allow: ' . strtoupper($metodo));

        respostaJson(
            false,
            'Método HTTP não permitido.',
            [],
            405
        );
    }
}


function receberJson(): array
{
    $limiteBytes = 16384;

    // Verificar Content-Length antes de ler o corpo.
    $contentLength = $_SERVER['CONTENT_LENGTH'] ?? null;

    if (
        $contentLength !== null &&
        ctype_digit((string) $contentLength) &&
        (int) $contentLength > $limiteBytes
    ) {
        respostaJson(false, 'O pedido excede o tamanho máximo permitido.', [], 413);
    }

    // Ler no máximo 16 KB + 1 byte.
    $stream = fopen('php://input', 'rb');

    if ($stream === false) {
        respostaJson(false, 'Não foi possível ler o pedido.', [], 400);
    }

    $conteudo = fread($stream, $limiteBytes + 1);
    fclose($stream);

    if ($conteudo === false) {
        respostaJson(false, 'Não foi possível ler o pedido.', [], 400);
    }

    // Detectar excesso mesmo sem Content-Length válido.
    if (strlen($conteudo) > $limiteBytes) {
        respostaJson(false, 'O pedido excede o tamanho máximo permitido.', [], 413);
    }

    if (trim($conteudo) === '') {
        respostaJson(false, 'O corpo do pedido está vazio.', [], 400);
    }

    try {
        $dados = json_decode(
            $conteudo,
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    } catch (JsonException $e) {
        respostaJson(false, 'JSON inválido.', [], 400);
    }

    if (!is_array($dados)) {
        respostaJson(false, 'Formato JSON inválido.', [], 400);
    }

    return $dados;
}


function obterEnderecoIp(): ?string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;

    if ($ip === null || !filter_var($ip, FILTER_VALIDATE_IP)) {
        return null;
    }

    return $ip;
}

function obterLigacaoApi(): PDO
{
    return Database::conectar();
}
