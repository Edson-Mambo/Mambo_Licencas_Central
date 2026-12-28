<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/AssinaturaService.php';

class GestaoLicencaService
{
    private PDO $pdo;
    private AssinaturaService $assinaturaService;

    public function __construct()
    {
        $this->pdo = Database::conectar();
        $this->assinaturaService = new AssinaturaService();
    }

    /**
     * Altera o estado e gera uma nova assinatura RSA.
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

        try {
            $this->pdo->beginTransaction();

            /*
             * 1. Consultar licença, instalação e plano.
             */
            $sql = "
                SELECT
                    l.id,
                    l.instalacao_id,
                    l.plano_id,
                    l.codigo_licenca,
                    l.tipo,
                    l.inicio,
                    l.validade,
                    l.estado,
                    i.codigo_instalacao,
                    p.nome AS plano_nome,
                    p.duracao_dias
                FROM licencas l
                INNER JOIN instalacoes i
                    ON i.id = l.instalacao_id
                INNER JOIN planos p
                    ON p.id = l.plano_id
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
             * 2. Activação comercial exige pagamento confirmado.
             */
            if (
                $novoEstado === 'activa' &&
                $tipoLicenca !== 'teste'
            ) {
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

            /*
             * 3. Preparar datas UTC.
             */
            $fusoUTC = new DateTimeZone('UTC');

            $inicio = new DateTimeImmutable(
                $licenca['inicio'],
                $fusoUTC
            );

            $validade = new DateTimeImmutable(
                $licenca['validade'],
                $fusoUTC
            );

            if ($inicio >= $validade) {
                throw new RuntimeException(
                    'As datas da licença são inválidas.'
                );
            }

            $agora = new DateTimeImmutable('now', $fusoUTC);

            /*
             * 4. Construir novo conteúdo assinado.
             */
            $dados = [
                'schema_version' => 2,
                'licenca_id' => (int) $licenca['id'],
                'codigo_licenca' => $licenca['codigo_licenca'],
                'codigo_instalacao' => $licenca['codigo_instalacao'],
                'plano' => $licenca['plano_nome'],
                'tipo' => $tipoLicenca,
                'estado' => $novoEstado,
                'duracao_dias' => (int) $licenca['duracao_dias'],
                'inicio' => $inicio->format('Y-m-d\TH:i:s\Z'),
                'validade' => $validade->format('Y-m-d\TH:i:s\Z'),
                'issued_at' => $agora->format('Y-m-d\TH:i:s\Z')
            ];

            /*
             * 5. Gerar nova assinatura RSA-SHA256.
             */
            $licencaAssinada = $this->assinaturaService->assinar(
                $dados
            );

            $jsonAssinado = json_encode(
                $licencaAssinada,
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES |
                JSON_THROW_ON_ERROR
            );

            /*
             * 6. Actualizar estado e assinatura juntos.
             */
            $actualizar = $this->pdo->prepare("
                UPDATE licencas
                SET
                    estado = ?,
                    licenca_assinada = ?
                WHERE id = ?
            ");

            $actualizar->execute([
                $novoEstado,
                $jsonAssinado,
                $licencaId
            ]);

            /*
             * 7. Registar auditoria.
             */
            $evento = 'LICENCA_' . strtoupper($novoEstado);

            $detalhes = sprintf(
                'Estado alterado de %s para %s. Nova assinatura RSA gerada (schema_version 2).',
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

            /*
             * 8. Confirmar transacção.
             */
            $this->pdo->commit();

            return [
                'sucesso' => true,
                'licenca_id' => $licencaId,
                'estado_anterior' => $estadoAnterior,
                'estado_actual' => $novoEstado,
                'schema_version' => 2,
                'licenca_assinada' => $licencaAssinada,
                'mensagem' => 'Estado e assinatura da licença actualizados com sucesso.'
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
