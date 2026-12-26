<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

class GestaoLicencaService
{
    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::conectar();
    }

    /**
     * Altera o estado de uma licença e regista a operação.
     */
    public function alterarEstado(
        int $licencaId,
        string $novoEstado,
        ?string $descricao = null,
        ?string $enderecoIp = null
    ): array {

        $estadosPermitidos = [
            'activa',
            'suspensa',
            'cancelada'
        ];

        $novoEstado = strtolower(trim($novoEstado));

        if (!in_array($novoEstado, $estadosPermitidos, true)) {
            throw new InvalidArgumentException(
                'Estado de licença inválido.'
            );
        }

        if ($licencaId <= 0) {
            throw new InvalidArgumentException(
                'ID de licença inválido.'
            );
        }

        $this->pdo->beginTransaction();

        try {

            $sql = "
                SELECT
                    l.id,
                    l.instalacao_id,
                    l.estado,
                    l.tipo
                FROM licencas l
                WHERE l.id = ?
                FOR UPDATE
            ";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$licencaId]);

            $licenca = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$licenca) {
                throw new RuntimeException(
                    'Licença não encontrada.'
                );
            }

            $estadoAnterior = $licenca['estado'];
            $tipoLicenca = $licenca['tipo'];

            if ($estadoAnterior === $novoEstado) {
                throw new RuntimeException(
                    'A licença já possui este estado.'
                );
            }

            if ($estadoAnterior === 'expirada') {
                throw new RuntimeException(
                    'Uma licença expirada não pode ser alterada directamente.'
                );
            }

            if ($estadoAnterior === 'cancelada') {
                throw new RuntimeException(
                    'Uma licença cancelada não pode ser reactivada.'
                );
            }

            /*
             * ACTIVACAO COMERCIAL EXIGE PAGAMENTO CONFIRMADO.
             */
            if ($novoEstado === 'activa' && $tipoLicenca !== 'teste') {

                $pagamento = $this->pdo->prepare("
                    SELECT id
                    FROM pagamentos
                    WHERE licenca_id = ?
                      AND estado = 'confirmado'
                    LIMIT 1
                    FOR UPDATE
                ");

                $pagamento->execute([$licencaId]);

                if (!$pagamento->fetch(PDO::FETCH_ASSOC)) {
                    throw new RuntimeException(
                        'Activação bloqueada: esta licença comercial ainda não possui pagamento confirmado.'
                    );
                }
            }

            $actualizar = $this->pdo->prepare("
                UPDATE licencas
                SET estado = ?
                WHERE id = ?
            ");

            $actualizar->execute([
                $novoEstado,
                $licencaId
            ]);

            $evento = 'LICENCA_' . strtoupper($novoEstado);

            $detalhes = sprintf(
                'Estado alterado de %s para %s.',
                $estadoAnterior,
                $novoEstado
            );

            if ($descricao !== null && trim($descricao) !== '') {
                $detalhes .= ' ' . trim($descricao);
            }

            $registar = $this->pdo->prepare("
                INSERT INTO logs_licenciamento
                (
                    instalacao_id,
                    licenca_id,
                    evento,
                    descricao,
                    endereco_ip
                )
                VALUES (?, ?, ?, ?, ?)
            ");

            $registar->execute([
                $licenca['instalacao_id'],
                $licencaId,
                $evento,
                $detalhes,
                $enderecoIp
            ]);

            $this->pdo->commit();

            return [
                'sucesso' => true,
                'licenca_id' => $licencaId,
                'estado_anterior' => $estadoAnterior,
                'estado_actual' => $novoEstado,
                'mensagem' => 'Estado da licença actualizado com sucesso.'
            ];

        } catch (Throwable $e) {

            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Activa uma licença.
     */
    public function activar(
        int $licencaId,
        ?string $descricao = null,
        ?string $enderecoIp = null
    ): array {

        return $this->alterarEstado(
            $licencaId,
            'activa',
            $descricao,
            $enderecoIp
        );
    }

    /**
     * Suspende uma licença.
     */
    public function suspender(
        int $licencaId,
        ?string $descricao = null,
        ?string $enderecoIp = null
    ): array {

        return $this->alterarEstado(
            $licencaId,
            'suspensa',
            $descricao,
            $enderecoIp
        );
    }

    /**
     * Cancela uma licença.
     */
    public function cancelar(
        int $licencaId,
        ?string $descricao = null,
        ?string $enderecoIp = null
    ): array {

        return $this->alterarEstado(
            $licencaId,
            'cancelada',
            $descricao,
            $enderecoIp
        );
    }
}
