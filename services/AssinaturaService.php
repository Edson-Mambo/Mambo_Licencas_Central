
<?php

class AssinaturaService
{
    private string $caminhoChavePrivada =
        'C:/xampp/licencas_private/chave_privada.pem';

    public function assinar(array $dados): array
    {
        if (!file_exists($this->caminhoChavePrivada)) {
            throw new RuntimeException(
                'Chave privada não encontrada.'
            );
        }

        $conteudo = json_encode(
            $dados,
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES |
            JSON_THROW_ON_ERROR
        );

        $chave = openssl_pkey_get_private(
            file_get_contents($this->caminhoChavePrivada)
        );

        if ($chave === false) {
            throw new RuntimeException(
                'Não foi possível carregar a chave privada.'
            );
        }

        $assinatura = '';

        $sucesso = openssl_sign(
            $conteudo,
            $assinatura,
            $chave,
            OPENSSL_ALGO_SHA256
        );

        openssl_free_key($chave);

        if (!$sucesso) {
            throw new RuntimeException(
                'Erro ao assinar a licença.'
            );
        }

        return [
            'dados' => base64_encode($conteudo),
            'assinatura' => base64_encode($assinatura),
            'algoritmo' => 'RSA-SHA256'
        ];
    }
}
