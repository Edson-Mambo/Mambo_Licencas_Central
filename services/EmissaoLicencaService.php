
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

        if (trim($codigoInstalacao) === '' || $planoId <= 0) {
            throw new InvalidArgumentException(
                'Código de instalação ou plano inválido.'
            );
        }

        try {
            $this->pdo->beginTransaction();

            // Bloquear a instalação durante a emissão.
            $stmt = $this->pdo->prepare(
                "SELECT id, codigo_instalacao, estado
                 FROM instalacoes
                 WHERE codigo_instalacao = ?
                 FOR UPDATE"
            );

            $stmt->execute([$codigoInstalacao]);
            $instalacao = $stmt->fetch();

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

            // Consultar plano e respectivo código de tipo.
            $stmt = $this->pdo->prepare(
                "SELECT id, nome, codigo_tipo, duracao_dias, estado
                 FROM planos
                 WHERE id = ?
                 FOR UPDATE"
            );

            $stmt->execute([$planoId]);
            $plano = $stmt->fetch();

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

            $duracao = (int) $plano['duracao_dias'];

            if ($duracao <= 0) {
                throw new RuntimeException(
                    'Duração do plano inválida.'
                );
            }

            // Regras de duração dos planos.
            $duracoesObrigatorias = [
                'teste' => 14,
                'mensal' => 30,
                'anual' => 365
            ];

            if ($duracao !== $duracoesObrigatorias[$tipo]) {
                throw new RuntimeException(
                    'A duração configurada para este plano é inválida.'
                );
            }

            // Impedir segundo período gratuito.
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

                if ($stmt->fetch()) {
                    throw new RuntimeException(
                        'Esta instalação já utilizou o teste gratuito.'
                    );
                }
            }

            // Datas calculadas em UTC.
            $inicio = new DateTimeImmutable(
                'now',
                new DateTimeZone('UTC')
            );

            $validade = $inicio->modify(
                '+' . $duracao . ' days'
            );

            $inicioSQL = $inicio->format('Y-m-d H:i:s');
            $validadeSQL = $validade->format('Y-m-d H:i:s');

            // Gerar código único da licença.
            $codigoLicenca = 'M95-' .
                strtoupper(bin2hex(random_bytes(12)));

            // Criar licença.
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
                ) VALUES (?, ?, ?, ?, ?, ?, 'activa', ?)"
            );

            $stmt->execute([
                $instalacaoId,
                $planoId,
                $codigoLicenca,
                $tipo,
                $inicioSQL,
                $validadeSQL,
                $inicioSQL
            ]);

            $licencaId = (int) $this->pdo->lastInsertId();

            // Dados da licença a assinar.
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
                'issued_at' => $inicio->format('Y-m-d\TH:i:s\Z')
            ];

            // Assinar digitalmente.
            $licencaAssinada = $this->assinaturaService->assinar(
                $dados
            );

            $jsonAssinado = json_encode(
                $licencaAssinada,
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES |
                JSON_THROW_ON_ERROR
            );

            // Guardar assinatura.
            $stmt = $this->pdo->prepare(
                "UPDATE licencas
                 SET licenca_assinada = ?
                 WHERE id = ?"
            );

            $stmt->execute([
                $jsonAssinado,
                $licencaId
            ]);

            $this->pdo->commit();

            return [
                'sucesso' => true,
                'mensagem' => 'Licença emitida e assinada com sucesso.',
                'licenca_id' => $licencaId,
                'codigo_licenca' => $codigoLicenca,
                'codigo_instalacao' => $codigoInstalacao,
                'tipo' => $tipo,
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
