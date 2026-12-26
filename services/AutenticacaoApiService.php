<?php

require_once __DIR__ . '/../config/database.php';

class AutenticacaoApiService
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::conectar();
    }

    public function autenticar(
        string $codigoInstalacao,
        string $chaveApi,
        ?string $enderecoIp = null
    ): array {

        $codigoInstalacao = trim($codigoInstalacao);

        if ($codigoInstalacao === '' || $chaveApi === '') {
            throw new InvalidArgumentException(
                'Código de instalação e chave API são obrigatórios.'
            );
        }

        if (strlen($chaveApi) < 32 || strlen($chaveApi) > 128) {
            throw new InvalidArgumentException(
                'Formato da chave API inválido.'
            );
        }

        $sql = "
            SELECT
                id,
                empresa_id,
                codigo_instalacao,
                chave_api_hash,
                estado
            FROM instalacoes
            WHERE codigo_instalacao = ?
            LIMIT 1
        ";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$codigoInstalacao]);

        $instalacao = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$instalacao) {
            throw new RuntimeException(
                'Instalação não encontrada.'
            );
        }

        if (
            empty($instalacao['chave_api_hash']) ||
            !hash_equals(
                $instalacao['chave_api_hash'],
                hash('sha256', $chaveApi)
            )
        ) {
            throw new RuntimeException(
                'Autenticação recusada.'
            );
        }

        if ($instalacao['estado'] !== 'activa') {
            throw new RuntimeException(
                'Esta instalação está suspensa ou bloqueada.'
            );
        }

        if (
            $enderecoIp !== null &&
            !filter_var($enderecoIp, FILTER_VALIDATE_IP)
        ) {
            $enderecoIp = null;
        }

        $iniciouTransacao = !$this->pdo->inTransaction();

        if ($iniciouTransacao) {
            $this->pdo->beginTransaction();
        }

        try {

            $actualizar = $this->pdo->prepare("
                UPDATE instalacoes
                SET ultima_conexao = UTC_TIMESTAMP()
                WHERE id = ?
            ");

            $actualizar->execute([
                $instalacao['id']
            ]);

            $log = $this->pdo->prepare("
                INSERT INTO logs_licenciamento
                (
                    instalacao_id,
                    evento,
                    descricao,
                    endereco_ip
                )
                VALUES (?, ?, ?, ?)
            ");

            $log->execute([
                $instalacao['id'],
                'API_AUTENTICACAO',
                'Autenticação da instalação realizada com sucesso.',
                $enderecoIp
            ]);

            if ($iniciouTransacao) {
                $this->pdo->commit();
            }

        } catch (Throwable $e) {

            if (
                $iniciouTransacao &&
                $this->pdo->inTransaction()
            ) {
                $this->pdo->rollBack();
            }

            throw $e;
        }

        return [
            'sucesso' => true,
            'instalacao_id' => (int) $instalacao['id'],
            'empresa_id' => (int) $instalacao['empresa_id'],
            'codigo_instalacao' => $instalacao['codigo_instalacao'],
            'estado' => $instalacao['estado'],
            'mensagem' => 'Instalação autenticada com sucesso.'
        ];
    }
}