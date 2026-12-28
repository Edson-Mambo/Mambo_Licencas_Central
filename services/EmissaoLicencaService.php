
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
             *
             * Consultar também o histórico, porque a licença
             * pode ter sido apagada da tabela licencas.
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

                $licencaTesteExistente = $stmt->fetch(
                    PDO::FETCH_ASSOC
                );

                $stmt = $this->pdo->prepare("
                    SELECT id
                    FROM logs_licenciamento
                    WHERE instalacao_id = ?
                      AND (
                          evento = 'TESTE_GRATUITO_EMITIDO'
                          OR (
                              evento = 'LICENCA_EMITIDA'
                              AND descricao = ?
                          )
                      )
                    LIMIT 1
                    FOR UPDATE
                ");

                $stmt->execute([
                    $instalacaoId,
                    'Teste gratuito emitido e activado automaticamente.'
                ]);

                $historicoTeste = $stmt->fetch(
                    PDO::FETCH_ASSOC
                );

                if ($licencaTesteExistente || $historicoTeste) {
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
             * 5. Consultar licenças existentes.
             *
             * Apenas licenças activas e válidas contam
             * como cobertura.
             * Licenças pendentes não reservam dias.
             */
            $stmt = $this->pdo->prepare("
                SELECT
                    id,
                    inicio,
                    validade,
                    estado,
                    tipo
                FROM licencas
                WHERE instalacao_id = ?
                  AND estado IN ('activa', 'suspensa')
                  AND validade > ?
                  AND inicio < validade
                ORDER BY validade DESC
                FOR UPDATE
            ");

            $stmt->execute([
                $instalacaoId,
                $agoraSQL
            ]);

            $licencasExistentes = $stmt->fetchAll(
                PDO::FETCH_ASSOC
            );

            /*
             * 6. Bloquear emissão se houver suspensão.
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
             *
             * Utilizar apenas licenças activas válidas.
             * Não utilizar a coluna inexistente conta_cobertura.
             */
            $inicio = $agora;

            foreach ($licencasExistentes as $licencaExistente) {

                if ($licencaExistente['estado'] !== 'activa') {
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
             * 8. Criar licença.
             *
             * Teste: activação imediata.
             * Comercial: aguarda confirmação do pagamento.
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
             * 9. Gerar código único.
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
    'schema_version' => 2,
    'licenca_id' => $licencaId,
    'codigo_licenca' => $codigoLicenca,
    'codigo_instalacao' => $codigoInstalacao,
    'plano' => $plano['nome'],
    'tipo' => $tipo,
    'estado' => $estado,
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
             * 14. Registar auditoria.
             */
            $evento = $tipo === 'teste'
                ? 'TESTE_GRATUITO_EMITIDO'
                : 'LICENCA_EMITIDA';

            $descricao = $tipo === 'teste'
                ? 'Teste gratuito emitido e activado automaticamente.'
                : 'Licença comercial emitida. Aguarda confirmação do pagamento.';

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
                $evento,
                $descricao,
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
