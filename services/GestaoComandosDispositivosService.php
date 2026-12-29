<?php

declare(strict_types=1);

class GestaoComandosDispositivosService
{
    private PDO $pdo;

    private const MAX_COMANDOS = 20;
    private const MAX_TENTATIVAS = 10;
    private const LEASE_MINUTOS = 5;

    public function __construct(?PDO $pdo = null)
    {
        if ($pdo === null) {
            require_once __DIR__ . '/../config/database.php';
            $pdo = Database::conectar();
        }

        $this->pdo = $pdo;
    }

    /**
     * Reserva comandos disponíveis para uma instalação.
     *
     * Cada reserva tem validade de cinco minutos.
     * Reservas expiradas podem ser recuperadas.
     */
    public function obterPendentes(int $instalacaoId): array
    {
        if ($instalacaoId <= 0) {
            throw new InvalidArgumentException(
                'Identificador da instalação inválido.'
            );
        }

        if ($this->pdo->inTransaction()) {
            throw new RuntimeException(
                'Não é possível reservar comandos dentro de outra transacção.'
            );
        }

        $this->pdo->beginTransaction();

        try {
            // Terminar comandos que esgotaram as tentativas.
            $expirados = $this->pdo->prepare("
                UPDATE comandos_dispositivos_pos
                SET
                    estado = 'falhou',
                    erro = 'Limite de tentativas de execução atingido.',
                    lease_ate = NULL,
                    actualizado_em = UTC_TIMESTAMP()
                WHERE instalacao_id = :instalacao_id
                  AND estado = 'processando'
                  AND lease_ate <= UTC_TIMESTAMP()
                  AND tentativas >= :max_tentativas
            ");

            $expirados->execute([
                ':instalacao_id' => $instalacaoId,
                ':max_tentativas' => self::MAX_TENTATIVAS
            ]);

            // Seleccionar comandos novos ou reservas expiradas.
            $stmt = $this->pdo->prepare("
                SELECT
                    id,
                    uuid,
                    dispositivo_uuid,
                    acao,
                    tentativas
                FROM comandos_dispositivos_pos
                WHERE instalacao_id = :instalacao_id
                  AND tentativas < :max_tentativas
                  AND (
                        (
                            estado = 'pendente'
                            AND disponivel_em <= UTC_TIMESTAMP()
                        )
                        OR
                        (
                            estado = 'processando'
                            AND lease_ate <= UTC_TIMESTAMP()
                        )
                  )
                ORDER BY criado_em ASC, id ASC
                LIMIT " . self::MAX_COMANDOS . "
                FOR UPDATE
            ");

            $stmt->execute([
                ':instalacao_id' => $instalacaoId,
                ':max_tentativas' => self::MAX_TENTATIVAS
            ]);

            $comandos = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (!$comandos) {
                $this->pdo->commit();

                return [
                    'total' => 0,
                    'comandos' => []
                ];
            }

            $actualizar = $this->pdo->prepare("
                UPDATE comandos_dispositivos_pos
                SET
                    estado = 'processando',
                    tentativas = tentativas + 1,
                    reservado_em = UTC_TIMESTAMP(),
                    ultima_tentativa_em = UTC_TIMESTAMP(),
                    lease_ate = DATE_ADD(
                        UTC_TIMESTAMP(),
                        INTERVAL " . self::LEASE_MINUTOS . " MINUTE
                    ),
                    erro = NULL
                WHERE id = :id
                  AND instalacao_id = :instalacao_id
            ");

            $reservados = [];

            foreach ($comandos as $comando) {
                $actualizar->execute([
                    ':id' => (int) $comando['id'],
                    ':instalacao_id' => $instalacaoId
                ]);

                $reservados[] = [
                    'uuid' => (string) $comando['uuid'],
                    'dispositivo_uuid' => (string) $comando['dispositivo_uuid'],
                    'acao' => (string) $comando['acao'],
                    'tentativas' => (int) $comando['tentativas'] + 1
                ];
            }

            $this->pdo->commit();

            return [
                'total' => count($reservados),
                'comandos' => $reservados
            ];

        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Confirma a execução de um comando pelo Back Office.
     *
     * O estado central do dispositivo só é alterado
     * depois de uma confirmação de sucesso.
     */
    public function confirmar(
        int $instalacaoId,
        string $comandoUuid,
        bool $sucesso,
        ?string $resultado = null,
        ?string $erro = null
    ): array {

        $comandoUuid = trim($comandoUuid);

        if ($instalacaoId <= 0) {
            throw new InvalidArgumentException(
                'Identificador da instalação inválido.'
            );
        }

        if (!preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $comandoUuid
        )) {
            throw new InvalidArgumentException(
                'UUID do comando inválido.'
            );
        }

        $resultado = $resultado !== null
            ? mb_substr($resultado, 0, 5000, 'UTF-8')
            : null;

        $erro = $erro !== null
            ? mb_substr($erro, 0, 5000, 'UTF-8')
            : null;

        if (!$sucesso && ($erro === null || trim($erro) === '')) {
            $erro = 'O Back Office informou que a execução falhou.';
        }

        if ($this->pdo->inTransaction()) {
            throw new RuntimeException(
                'Não é possível confirmar comandos dentro de outra transacção.'
            );
        }

        $this->pdo->beginTransaction();

        try {
            $stmt = $this->pdo->prepare("
                SELECT
                    id,
                    uuid,
                    dispositivo_uuid,
                    acao,
                    estado,
                    resultado,
                    erro
                FROM comandos_dispositivos_pos
                WHERE uuid = :uuid
                  AND instalacao_id = :instalacao_id
                LIMIT 1
                FOR UPDATE
            ");

            $stmt->execute([
                ':uuid' => $comandoUuid,
                ':instalacao_id' => $instalacaoId
            ]);

            $comando = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$comando) {
                throw new RuntimeException(
                    'Comando não encontrado para esta instalação.'
                );
            }

            // Confirmações repetidas não executam novamente a operação.
            if (in_array(
                $comando['estado'],
                ['concluido', 'falhou'],
                true
            )) {
                $this->pdo->commit();

                return [
                    'confirmado' => true,
                    'repetido' => true,
                    'estado' => (string) $comando['estado']
                ];
            }

            if ($comando['estado'] !== 'processando') {
                throw new RuntimeException(
                    'O comando não está reservado para execução.'
                );
            }

            if (!$sucesso) {
                $actualizar = $this->pdo->prepare("
                    UPDATE comandos_dispositivos_pos
                    SET
                        estado = 'falhou',
                        erro = :erro,
                        resultado = :resultado,
                        concluido_em = UTC_TIMESTAMP(),
                        lease_ate = NULL
                    WHERE id = :id
                ");

                $actualizar->execute([
                    ':erro' => $erro,
                    ':resultado' => $resultado,
                    ':id' => (int) $comando['id']
                ]);

                $this->registarHistorico(
                    $instalacaoId,
                    'COMANDO_DISPOSITIVO_FALHOU',
                    $comando,
                    $erro
                );

                $this->pdo->commit();

                return [
                    'confirmado' => true,
                    'repetido' => false,
                    'estado' => 'falhou'
                ];
            }

            $estados = [
                'bloquear' => 'bloqueado',
                'desbloquear' => 'activo',
                'revogar' => 'revogado'
            ];

            $acao = (string) $comando['acao'];

            if (!isset($estados[$acao])) {
                throw new RuntimeException(
                    'Acção do comando não reconhecida.'
                );
            }

            $estadoDestino = $estados[$acao];

            // Confirmar que o dispositivo pertence à instalação.
            $dispositivo = $this->pdo->prepare("
                SELECT id, estado
                FROM dispositivos_pos_central
                WHERE instalacao_id = :instalacao_id
                  AND uuid = :uuid
                LIMIT 1
                FOR UPDATE
            ");

            $dispositivo->execute([
                ':instalacao_id' => $instalacaoId,
                ':uuid' => $comando['dispositivo_uuid']
            ]);

            $registo = $dispositivo->fetch(PDO::FETCH_ASSOC);

            if (!$registo) {
                throw new RuntimeException(
                    'Dispositivo não encontrado na instalação indicada.'
                );
            }

            // Actualizar o espelho central apenas após sucesso local.
            $actualizarDispositivo = $this->pdo->prepare("
                UPDATE dispositivos_pos_central
                SET
                    estado = :estado,
                    sincronizado_em = UTC_TIMESTAMP()
                WHERE id = :id
            ");

            $actualizarDispositivo->execute([
                ':estado' => $estadoDestino,
                ':id' => (int) $registo['id']
            ]);

            $actualizarComando = $this->pdo->prepare("
                UPDATE comandos_dispositivos_pos
                SET
                    estado = 'concluido',
                    resultado = :resultado,
                    erro = NULL,
                    concluido_em = UTC_TIMESTAMP(),
                    lease_ate = NULL
                WHERE id = :id
            ");

            $actualizarComando->execute([
                ':resultado' => $resultado,
                ':id' => (int) $comando['id']
            ]);

            $this->registarHistorico(
                $instalacaoId,
                'COMANDO_DISPOSITIVO_CONCLUIDO',
                $comando,
                'Acção ' . $acao .
                ' confirmada. Estado central actualizado para ' .
                $estadoDestino . '.'
            );

            $this->pdo->commit();

            return [
                'confirmado' => true,
                'repetido' => false,
                'estado' => 'concluido',
                'estado_dispositivo' => $estadoDestino
            ];

        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Regista operações no histórico geral de licenciamento.
     */
    private function registarHistorico(
        int $instalacaoId,
        string $evento,
        array $comando,
        ?string $descricao
    ): void {

        $stmt = $this->pdo->prepare("
            INSERT INTO logs_licenciamento
            (
                instalacao_id,
                evento,
                descricao,
                criado_em
            )
            VALUES
            (
                :instalacao_id,
                :evento,
                :descricao,
                UTC_TIMESTAMP()
            )
        ");

        $stmt->execute([
            ':instalacao_id' => $instalacaoId,
            ':evento' => $evento,
            ':descricao' =>
                'Comando: ' . (string) $comando['uuid'] .
                '; Dispositivo: ' . (string) $comando['dispositivo_uuid'] .
                '; Acção: ' . (string) $comando['acao'] .
                '; ' . (string) $descricao
        ]);
    }
}