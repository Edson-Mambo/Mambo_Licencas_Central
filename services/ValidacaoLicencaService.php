
<?php

class ValidacaoLicencaService
{
    private string $caminhoChavePublica =
        __DIR__ . '/../security/chave_publica.pem';

    public function validar(
        array $licencaAssinada,
        string $codigoInstalacao
    ): array {

        if (
            empty($licencaAssinada['dados']) ||
            empty($licencaAssinada['assinatura']) ||
            ($licencaAssinada['algoritmo'] ?? '') !== 'RSA-SHA256'
        ) {
            return [
                'valida' => false,
                'motivo' => 'Formato de licença inválido.'
            ];
        }

        $dados = base64_decode(
            $licencaAssinada['dados'],
            true
        );

        $assinatura = base64_decode(
            $licencaAssinada['assinatura'],
            true
        );

        if ($dados === false || $assinatura === false) {
            return [
                'valida' => false,
                'motivo' => 'Dados ou assinatura inválidos.'
            ];
        }

        if (!file_exists($this->caminhoChavePublica)) {
            return [
                'valida' => false,
                'motivo' => 'Chave pública não encontrada.'
            ];
        }

        $chavePublica = openssl_pkey_get_public(
            file_get_contents($this->caminhoChavePublica)
        );

        if ($chavePublica === false) {
            return [
                'valida' => false,
                'motivo' => 'Não foi possível carregar a chave pública.'
            ];
        }

        $resultado = openssl_verify(
            $dados,
            $assinatura,
            $chavePublica,
            OPENSSL_ALGO_SHA256
        );

        if ($resultado !== 1) {
            return [
                'valida' => false,
                'motivo' => 'Assinatura digital não reconhecida.'
            ];
        }

        try {
            $dadosLicenca = json_decode(
                $dados,
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $e) {
            return [
                'valida' => false,
                'motivo' => 'Conteúdo da licença inválido.'
            ];
        }

        if (!is_array($dadosLicenca)) {
            return [
                'valida' => false,
                'motivo' => 'Estrutura da licença inválida.'
            ];
        }

        if (
            ($dadosLicenca['codigo_instalacao'] ?? '') !==
            $codigoInstalacao
        ) {
            return [
                'valida' => false,
                'motivo' => 'Licença pertence a outra instalação.'
            ];
        }

        if (
            empty($dadosLicenca['inicio']) ||
            empty($dadosLicenca['validade'])
        ) {
            return [
                'valida' => false,
                'motivo' => 'Datas da licença em falta.'
            ];
        }

        try {
            $agora = new DateTimeImmutable(
                'now',
                new DateTimeZone('UTC')
            );

            $inicio = new DateTimeImmutable(
                $dadosLicenca['inicio']
            );

            $validade = new DateTimeImmutable(
                $dadosLicenca['validade']
            );
        } catch (Exception $e) {
            return [
                'valida' => false,
                'motivo' => 'Datas da licença inválidas.'
            ];
        }

        if ($validade <= $inicio) {
            return [
                'valida' => false,
                'motivo' => 'Período de validade inválido.'
            ];
        }

        if ($agora < $inicio) {
            return [
                'valida' => false,
                'motivo' => 'Licença ainda não começou.'
            ];
        }

        if ($agora >= $validade) {
            return [
                'valida' => false,
                'motivo' => 'Licença expirada.'
            ];
        }

        return [
            'valida' => true,
            'motivo' => 'Licença válida.',
            'dados' => $dadosLicenca
        ];
    }
}
