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
             * 1. Bloquear a instalação.
             *
             * Este bloqueio impede duas emissões simultâneas
             * para a mesma instalação.
             */
            $stmt = $this->pdo->prepare(
                "SELECT id, codigo_instalacao, estado
                 FROM instalacoes
                 WHERE codigo_instalacao = ?
                 FOR UPDATE"
            );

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
             * 2. Consultar e bloquear o plano.
             */
            $stmt = $this->pdo->prepare(
                "SELECT id, nome, codigo_tipo, duracao_dias, estado
                 FROM planos
                 WHERE id = ?
                 FOR UPDATE"
            );

            $stmt->execute([$planoId]);
            $plano = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$plano || $plano['estado'] !== 'activo') {
                throw new RuntimeException(
                    'Plano inexistente ou inactivo.'
                );
            }

            $tipo = strtolower(trim($plano['codigo_tipo'] ?? ''));

            $tiposPermitidos = [
                'teste',
                'mensal',
                'anual'
            ];

            if (!in_array($tipo, $tiposPermitidos, true)) {
                throw new RuntimeException(
                    'Código de tipo de plano inválido ou não configurado.'
                );
            }

            /*
             * 3. Validar duração do plano.
             */
            $duracao = (int) $plano['duracao_dias'];

            $duracoesObrigatorias = [
                'teste' => 14,
                'mensal' => 30,
                'anual' => 365
            ];

            if (
                !isset($duracoesObrigatorias[$tipo]) ||
                $duracao !== $duracoesObrigatorias[$tipo]
            ) {
                throw new RuntimeException(
                    'A duração configurada para este plano é inválida.'
                );
            }

            /*
             * 4. Impedir a utilização repetida do trial.
             *
             * O histórico é preservado.
             * Mesmo uma licença de teste cancelada ou expirada
             * impede a emissão de outro teste gratuito.
             */
            if ($tipo === 'teste') {

                $stmt = $this->pdo->prepare(
                    "SELECT id
                     FROM licencas
                     WHERE instalacao_id = ?
                       AND tipo = 'teste'
                     LIMIT 1
                     FOR UPDATE"
                );

                $stmt->execute([$instalacaoId]);

                if ($stmt->fetch(PDO::FETCH_ASSOC)) {
                    throw new RuntimeException(
                        'Esta instalação já utilizou o teste gratuito.'
                    );
                }
            }

            /*
             * 5. Obter a data actual em UTC.
             */
            $agora = new DateTimeImmutable(
                'now',
                new DateTimeZone('UTC')
            );

            $agoraSQL = $agora->format('Y-m-d H:i:s');

            /*
             * 6. Consultar licenças com cobertura futura
             * ou ainda válida.
             *
             * São consideradas:
             * - activa
             * - pendente
             * - suspensa
             *
             * As licenças canceladas e expiradas não prolongam
             * a cobertura.
             */
            $stmt = $this->pdo->prepare(
                "SELECT
                    id,
                    inicio,
                    validade,
                    estado
                 FROM licencas
                 WHERE instalacao_id = ?
                   AND estado IN ('activa', 'pendente', 'suspensa')
                   AND validade > ?
                   AND inicio < validade
                 ORDER BY validade DESC
                 FOR UPDATE"
            );

            $stmt->execute([
                $instalacaoId,
                $agoraSQL
            ]);

            $licencasExistentes = $stmt->fetchAll(PDO::FETCH_ASSOC);

            /*
             * 7. Impedir que uma nova emissão contorne
             * uma licença suspensa ainda dentro do período.
             */
            foreach ($licencasExistentes as $licencaExistente) {

                if ($licencaExistente['estado'] === 'suspensa') {
                    throw new RuntimeException(
                        'Existe uma licença suspensa nesta instalação. ' .
                        'A suspensão deve ser resolvida antes de emitir ' .
                        'uma nova licença.'
                    );
                }
            }

            /*
             * 8. Calcular o início da nova licença.
             *
             * Sem cobertura anterior:
             * começa agora.
             *
             * Com cobertura activa ou agendada:
             * começa na maior data de validade registada.
             *
             * Isto também protege os registos antigos
             * que possuem períodos sobrepostos.
             */
            $inicio = $agora;

            foreach ($licencasExistentes as $licencaExistente) {

                $validadeExistente = new DateTimeImmutable(
                    $licencaExistente['validade'],
                    new DateTimeZone('UTC')
                );

                if ($validadeExistente > $inicio) {
                    $inicio = $validadeExistente;
                }
            }

            /*
             * 9. Calcular a validade da nova licença.
             */
            $validade = $inicio->modify(
                '+' . $duracao . ' days'
            );

            $inicioSQL = $inicio->format('Y-m-d H:i:s');
            $validadeSQL = $validade->format('Y-m-d H:i:s');

            /*
             * 10. Determinar o estado da licença.
             *
             * Se começar agora: activa.
             * Se começar no futuro: pendente.
             */
            $estado = ($inicio <= $agora)
                ? 'activa'
                : 'pendente';

            $activadaEm = ($estado === 'activa')
                ? $agoraSQL
                : null;

            /*
             * 11. Gerar código único.
             */
            $codigoLicenca = 'M95-' .
                strtoupper(bin2hex(random_bytes(12)));

            /*
             * 12. Criar a licença.
             */
            $stmt = $this->pdo->prepare(
                "INSERT INTO licencas (
                    instalacao_id,
                    plano_id,
                    codigo_licenca,
                    tipo,
                    inicio,
                    validade,
                    estado,
                    activada_em
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            );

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
             * 13. Preparar os dados para assinatura RSA.
             *
             * O estado administrativo não é incluído
             * na assinatura.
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
             * 14. Assinar digitalmente.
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
             * 15. Guardar assinatura.
             */
            $stmt = $this->pdo->prepare(
                "UPDATE licencas
                 SET licenca_assinada = ?
                 WHERE id = ?"
            );

            $stmt->execute([
                $jsonAssinado,
                $licencaId
            ]);

            /*
             * 16. Confirmar transacção.
             */
            $this->pdo->commit();

            return [
                'sucesso' => true,
                'mensagem' => ($estado === 'pendente')
                    ? 'Licença emitida e agendada com sucesso.'
                    : 'Licença emitida e assinada com sucesso.',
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