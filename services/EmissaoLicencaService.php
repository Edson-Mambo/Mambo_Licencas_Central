<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/AssinaturaService.php';

class EmissaoLicencaService
{
    private PDO $pdo;
    private AssinaturaService $assinaturaService;

    public function __construct()
    {
        $this->pdo = Database::conectar();
        $this->assinaturaService = new AssinaturaService();
    }

    public function emitir(
        string $codigoInstalacao,
        int $planoId
    ): array {

        $codigoInstalacao = trim($codigoInstalacao);

        if ($codigoInstalacao === '' || $planoId <= 0) {
            throw new InvalidArgumentException(
                'Código de instalação ou plano inválido.'
            );
        }

        try {
            $this->pdo->beginTransaction();

            /*
             * 1. Bloquear instalação.
             */
            $stmt = $this->pdo->prepare("
                SELECT id, codigo_instalacao, estado
                FROM instalacoes
                WHERE codigo_instalacao = ?
                FOR UPDATE
            ");

            $stmt->execute([$codigoInstalacao]);
            $instalacao = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$instalacao) {
                throw new RuntimeException(
                    'Instalação não encontrada.'
                );
            }

            if ($instalacao['estado'] !== 'activa') {
                throw new RuntimeException(
                    'Esta instalação não está activa.'
                );
            }

            $instalacaoId = (int) $instalacao['id'];

            /*
             * 2. Consultar plano.
             */
            $stmt = $this->pdo->prepare("
                SELECT id, nome, codigo_tipo, duracao_dias, estado
                FROM planos
                WHERE id = ?
                FOR UPDATE
            ");

            $stmt->execute([$planoId]);
            $plano = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$plano || $plano['estado'] !== 'activo') {
                throw new RuntimeException(
                    'Plano inexistente ou inactivo.'
                );
            }

            $tipo = strtolower(trim($plano['codigo_tipo'] ?? ''));

            $duracoesObrigatorias = [
                'teste' => 14,
                'mensal' => 30,
                'anual' => 365
            ];

            if (!isset($duracoesObrigatorias[$tipo])) {
                throw new RuntimeException(
                    'Tipo de plano inválido.'
                );
            }

            $duracao = (int) $plano['duracao_dias'];

            if ($duracao !== $duracoesObrigatorias[$tipo]) {
                throw new RuntimeException(
                    'A duração configurada para este plano é inválida.'
                );
            }

            /*
             * 3. Impedir utilização repetida do teste gratuito.
             */
            if ($tipo === 'teste') {

                $stmt = $this->pdo->prepare("
                    SELECT id
                    FROM licencas
                    WHERE instalacao_id = ?
                      AND tipo = 'teste'
                    LIMIT 1
                    FOR UPDATE
                ");

                $stmt->execute([$instalacaoId]);

                if ($stmt->fetch(PDO::FETCH_ASSOC)) {
                    throw new RuntimeException(
                        'Esta instalação já utilizou o teste gratuito.'
                    );
                }
            }

            /*
             * 4. Data actual UTC.
             */
            $agora = new DateTimeImmutable(
                'now',
                new DateTimeZone('UTC')
            );

            $agoraSQL = $agora->format('Y-m-d H:i:s');

            /*
             * 5. Consultar licenças com cobertura válida.
             *
             * As licenças comerciais pendentes NÃO prolongam
             * a cobertura antes da confirmação do pagamento.
             *
             * Excepção: os registos pendentes antigos continuam
             * a ser considerados para preservar os agendamentos
             * já existentes.
             */
            $stmt = $this->pdo->prepare("
                SELECT
                    l.id,
                    l.inicio,
                    l.validade,
                    l.estado,
                    l.tipo,
                    CASE
                        WHEN l.estado = 'pendente'
                             AND l.tipo <> 'teste'
                             AND EXISTS (
                                 SELECT 1
                                 FROM pagamentos pg
                                 WHERE pg.licenca_id = l.id
                                   AND pg.estado = 'confirmado'
                             )
                        THEN 1

                        WHEN l.estado = 'pendente'
                             AND l.tipo <> 'teste'
                             AND l.criado_em < '2026-12-26 14:00:00'
                        THEN 1

                        WHEN l.estado = 'activa'
                        THEN 1

                        WHEN l.estado = 'pendente'
                             AND l.tipo = 'teste'
                        THEN 1

                        ELSE 0
                    END AS conta_cobertura
                FROM licencas l
                WHERE l.instalacao_id = ?
                  AND l.estado IN ('activa', 'pendente', 'suspensa')
                  AND l.validade > ?
                  AND l.inicio < l.validade
                ORDER BY l.validade DESC
                FOR UPDATE
            ");

            $stmt->execute([
                $instalacaoId,
                $agoraSQL
            ]);

            $licencasExistentes = $stmt->fetchAll(PDO::FETCH_ASSOC);

            /*
             * 6. Bloquear nova emissão se houver suspensão.
             */
            foreach ($licencasExistentes as $licencaExistente) {

                if ($licencaExistente['estado'] === 'suspensa') {
                    throw new RuntimeException(
                        'Existe uma licença suspensa nesta instalação. ' .
                        'Resolva a suspensão antes de emitir outra licença.'
                    );
                }
            }

            /*
             * 7. Calcular início.
             */
            $inicio = $agora;

            foreach ($licencasExistentes as $licencaExistente) {

                if ((int) $licencaExistente['conta_cobertura'] !== 1) {
                    continue;
                }

                $validadeExistente = new DateTimeImmutable(
                    $licencaExistente['validade'],
                    new DateTimeZone('UTC')
                );

                if ($validadeExistente > $inicio) {
                    $inicio = $validadeExistente;
                }
            }

            /*
             * 8. Licença comercial aguarda pagamento.
             *
             * A data provisória não começa a consumir dias:
             * será recalculada no momento da confirmação.
             */
            if ($tipo === 'teste') {

                $validade = $inicio->modify(
                    '+' . $duracao . ' days'
                );

                $estado = 'activa';
                $activadaEm = $agoraSQL;

            } else {

                $inicio = $agora;

                $validade = $agora->modify(
                    '+' . $duracao . ' days'
                );

                $estado = 'pendente';
                $activadaEm = null;
            }

            $inicioSQL = $inicio->format('Y-m-d H:i:s');
            $validadeSQL = $validade->format('Y-m-d H:i:s');

            /*
             * 9. Código único.
             */
            $codigoLicenca = 'M95-' .
                strtoupper(bin2hex(random_bytes(12)));

            /*
             * 10. Criar licença.
             */
            $stmt = $this->pdo->prepare("
                INSERT INTO licencas (
                    instalacao_id,
                    plano_id,
                    codigo_licenca,
                    tipo,
                    inicio,
                    validade,
                    estado,
                    activada_em
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->execute([
                $instalacaoId,
                $planoId,
                $codigoLicenca,
                $tipo,
                $inicioSQL,
                $validadeSQL,
                $estado,
                $activadaEm
            ]);

            $licencaId = (int) $this->pdo->lastInsertId();

            /*
             * 11. Preparar dados da assinatura RSA.
             */
            $dados = [
                'schema_version' => 1,
                'licenca_id' => $licencaId,
                'codigo_licenca' => $codigoLicenca,
                'codigo_instalacao' => $codigoInstalacao,
                'plano' => $plano['nome'],
                'tipo' => $tipo,
                'duracao_dias' => $duracao,
                'inicio' => $inicio->format('Y-m-d\TH:i:s\Z'),
                'validade' => $validade->format('Y-m-d\TH:i:s\Z'),
                'issued_at' => $agora->format('Y-m-d\TH:i:s\Z')
            ];

            /*
             * 12. Assinar digitalmente.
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
             * 13. Guardar assinatura.
             */
            $stmt = $this->pdo->prepare("
                UPDATE licencas
                SET licenca_assinada = ?
                WHERE id = ?
            ");

            $stmt->execute([
                $jsonAssinado,
                $licencaId
            ]);

            /*
             * 14. Auditoria.
             */
            $stmt = $this->pdo->prepare("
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

            $stmt->execute([
                $instalacaoId,
                $licencaId,
                'LICENCA_EMITIDA',
                $tipo === 'teste'
                    ? 'Teste gratuito emitido e activado automaticamente.'
                    : 'Licença comercial emitida. Aguarda confirmação do pagamento.',
                null
            ]);

            $this->pdo->commit();

            return [
                'sucesso' => true,
                'mensagem' => $estado === 'pendente'
                    ? 'Licença emitida. Aguarda confirmação do pagamento.'
                    : 'Licença de teste emitida e activada com sucesso.',
                'licenca_id' => $licencaId,
                'codigo_licenca' => $codigoLicenca,
                'codigo_instalacao' => $codigoInstalacao,
                'tipo' => $tipo,
                'estado' => $estado,
                'inicio' => $dados['inicio'],
                'validade' => $dados['validade'],
                'licenca_assinada' => $licencaAssinada
            ];

        } catch (Throwable $e) {

            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }
}
