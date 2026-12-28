<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/AssinaturaService.php';

class PagamentoService
{
    private PDO $pdo;
    private AssinaturaService $assinaturaService;

    public function __construct()
    {
        $this->pdo = Database::conectar();
        $this->assinaturaService = new AssinaturaService();
    }

    /**
     * Regista um pagamento pendente.
     * Não activa a licença.
     */
    public function registarPagamento(
        int $licencaId,
        float $valor,
        string $metodo,
        ?string $referencia = null,
        ?string $observacoes = null
    ): array {

        if ($licencaId <= 0 || $valor <= 0) {
            throw new InvalidArgumentException(
                'Licença ou valor do pagamento inválido.'
            );
        }

        $metodo = trim($metodo);

        if ($metodo === '') {
            throw new InvalidArgumentException(
                'Indique o método de pagamento.'
            );
        }

        try {
            $this->pdo->beginTransaction();

            $stmt = $this->pdo->prepare("
                SELECT id, tipo, estado
                FROM licencas
                WHERE id = ?
                FOR UPDATE
            ");

            $stmt->execute([$licencaId]);
            $licenca = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$licenca) {
                throw new RuntimeException(
                    'Licença não encontrada.'
                );
            }

            if (!in_array(
                $licenca['tipo'],
                ['mensal', 'anual'],
                true
            )) {
                throw new RuntimeException(
                    'O pagamento só pode ser registado para licenças comerciais.'
                );
            }

            if ($licenca['estado'] !== 'pendente') {
                throw new RuntimeException(
                    'A licença não está pendente.'
                );
            }

            /*
             * Uma licença terá apenas um registo de pagamento.
             * Evita duplicação de cobranças.
             */
            $stmt = $this->pdo->prepare("
                SELECT id
                FROM pagamentos
                WHERE licenca_id = ?
                  AND estado IN ('pendente', 'confirmado')
                LIMIT 1
                FOR UPDATE
            ");

            $stmt->execute([$licencaId]);

            if ($stmt->fetch(PDO::FETCH_ASSOC)) {
                throw new RuntimeException(
                    'Esta licença já possui um registo de pagamento.'
                );
            }

            $stmt = $this->pdo->prepare("
                INSERT INTO pagamentos (
                    licenca_id,
                    valor,
                    metodo,
                    referencia,
                    estado,
                    observacoes
                )
                VALUES (?, ?, ?, ?, 'pendente', ?)
            ");

            $stmt->execute([
                $licencaId,
                number_format($valor, 2, '.', ''),
                $metodo,
                $referencia,
                $observacoes
            ]);

            $pagamentoId = (int) $this->pdo->lastInsertId();

            $stmt = $this->pdo->prepare("
                SELECT instalacao_id
                FROM licencas
                WHERE id = ?
            ");

            $stmt->execute([$licencaId]);
            $instalacaoId = (int) $stmt->fetchColumn();

            $this->registarLog(
                $instalacaoId,
                $licencaId,
                'PAGAMENTO_REGISTADO',
                'Pagamento registado e aguarda confirmação.'
            );

            $this->pdo->commit();

            return [
                'sucesso' => true,
                'mensagem' => 'Pagamento registado como pendente.',
                'pagamento_id' => $pagamentoId,
                'licenca_id' => $licencaId,
                'estado' => 'pendente'
            ];

        } catch (Throwable $e) {

            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Confirma o pagamento e activa a licença comercial.
     */
    public function confirmarPagamento(
        int $pagamentoId,
        ?string $enderecoIp = null
    ): array {

        if ($pagamentoId <= 0) {
            throw new InvalidArgumentException(
                'Identificador de pagamento inválido.'
            );
        }

        try {
            $this->pdo->beginTransaction();

            /*
             * 1. Bloquear pagamento e consultar licença.
             */
            $stmt = $this->pdo->prepare("
                SELECT
                    p.id AS pagamento_id,
                    p.licenca_id,
                    p.valor,
                    p.estado AS pagamento_estado,

                    l.instalacao_id,
                    l.plano_id,
                    l.codigo_licenca,
                    l.tipo,
                    l.estado AS licenca_estado,

                    i.codigo_instalacao,

                    pl.nome AS plano_nome,
                    pl.duracao_dias

                FROM pagamentos p

                INNER JOIN licencas l
                    ON l.id = p.licenca_id

                INNER JOIN instalacoes i
                    ON i.id = l.instalacao_id

                INNER JOIN planos pl
                    ON pl.id = l.plano_id

                WHERE p.id = ?
                FOR UPDATE
            ");

            $stmt->execute([$pagamentoId]);
            $dados = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$dados) {
                throw new RuntimeException(
                    'Pagamento não encontrado.'
                );
            }

            /*
             * 2. Impedir confirmação duplicada.
             */
            if ($dados['pagamento_estado'] === 'confirmado') {
                throw new RuntimeException(
                    'Este pagamento já foi confirmado anteriormente.'
                );
            }

            if ($dados['pagamento_estado'] !== 'pendente') {
                throw new RuntimeException(
                    'Só é possível confirmar pagamentos pendentes.'
                );
            }

            if (!in_array(
                $dados['tipo'],
                ['mensal', 'anual'],
                true
            )) {
                throw new RuntimeException(
                    'Tipo de licença não permitido para pagamento.'
                );
            }

            if ($dados['licenca_estado'] !== 'pendente') {
                throw new RuntimeException(
                    'A licença não está pendente e não pode ser activada por este pagamento.'
                );
            }

            /*
             * 3. Validar duração do plano.
             */
            $duracoes = [
                'mensal' => 30,
                'anual' => 365
            ];

            $duracao = (int) $dados['duracao_dias'];

            if (
                !isset($duracoes[$dados['tipo']]) ||
                $duracao !== $duracoes[$dados['tipo']]
            ) {
                throw new RuntimeException(
                    'A duração configurada para esta licença é inválida.'
                );
            }

            /*
             * 4. Obter data actual em UTC.
             */
            $agora = new DateTimeImmutable(
                'now',
                new DateTimeZone('UTC')
            );

            $agoraSQL = $agora->format('Y-m-d H:i:s');

            /*
             * 5. Consultar cobertura activa da instalação.
             */
            $stmt = $this->pdo->prepare("
                SELECT
                    id,
                    inicio,
                    validade,
                    estado
                FROM licencas
                WHERE instalacao_id = ?
                  AND id <> ?
                  AND estado IN ('activa', 'suspensa')
                  AND validade > ?
                  AND inicio < validade
                ORDER BY validade DESC
                FOR UPDATE
            ");

            $stmt->execute([
                (int) $dados['instalacao_id'],
                (int) $dados['licenca_id'],
                $agoraSQL
            ]);

            $licencasExistentes = $stmt->fetchAll(
                PDO::FETCH_ASSOC
            );

            /*
             * 6. Uma suspensão impede a activação.
             */
            foreach ($licencasExistentes as $existente) {

                if ($existente['estado'] === 'suspensa') {
                    throw new RuntimeException(
                        'Existe uma licença suspensa nesta instalação. Resolva a suspensão antes de confirmar este pagamento.'
                    );
                }
            }

            /*
             * 7. Calcular início da cobertura.
             *
             * Começa agora ou depois da validade da
             * licença activa mais longa.
             */
            $inicio = $agora;

            foreach ($licencasExistentes as $existente) {

                if ($existente['estado'] !== 'activa') {
                    continue;
                }

                $validadeExistente = new DateTimeImmutable(
                    $existente['validade'],
                    new DateTimeZone('UTC')
                );

                if ($validadeExistente > $inicio) {
                    $inicio = $validadeExistente;
                }
            }

            $validade = $inicio->modify(
                '+' . $duracao . ' days'
            );

            $inicioSQL = $inicio->format('Y-m-d H:i:s');
            $validadeSQL = $validade->format('Y-m-d H:i:s');

            /*
             * 8. Preparar nova assinatura RSA.
             */
            $dadosAssinatura = [
                'schema_version' => 1,
                'licenca_id' => (int) $dados['licenca_id'],
                'codigo_licenca' => $dados['codigo_licenca'],
                'codigo_instalacao' => $dados['codigo_instalacao'],
                'plano' => $dados['plano_nome'],
                'tipo' => $dados['tipo'],
                'duracao_dias' => $duracao,
                'inicio' => $inicio->format('Y-m-d\TH:i:s\Z'),
                'validade' => $validade->format('Y-m-d\TH:i:s\Z'),
                'issued_at' => $agora->format('Y-m-d\TH:i:s\Z')
            ];

            $licencaAssinada = $this->assinaturaService->assinar(
                $dadosAssinatura
            );

            $jsonAssinado = json_encode(
                $licencaAssinada,
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES |
                JSON_THROW_ON_ERROR
            );

            /*
             * 9. Confirmar pagamento.
             */
            $stmt = $this->pdo->prepare("
                UPDATE pagamentos
                SET
                    estado = 'confirmado',
                    data_pagamento = ?
                WHERE id = ?
                  AND estado = 'pendente'
            ");

            $stmt->execute([
                $agoraSQL,
                $pagamentoId
            ]);

            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException(
                    'Não foi possível confirmar o pagamento.'
                );
            }

            /*
             * 10. Activar licença e actualizar assinatura.
             */
            $stmt = $this->pdo->prepare("
                UPDATE licencas
                SET
                    inicio = ?,
                    validade = ?,
                    estado = 'activa',
                    activada_em = ?,
                    licenca_assinada = ?
                WHERE id = ?
                  AND estado = 'pendente'
            ");

            $stmt->execute([
                $inicioSQL,
                $validadeSQL,
                $agoraSQL,
                $jsonAssinado,
                (int) $dados['licenca_id']
            ]);

            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException(
                    'Não foi possível activar a licença.'
                );
            }

            /*
             * 11. Registar auditoria.
             */
            $this->registarLog(
                (int) $dados['instalacao_id'],
                (int) $dados['licenca_id'],
                'PAGAMENTO_CONFIRMADO',
                'Pagamento confirmado. Licença activada. Início: ' .
                $inicioSQL . '. Validade: ' . $validadeSQL . '.',
                $enderecoIp
            );

            $this->pdo->commit();

            return [
                'sucesso' => true,
                'mensagem' => 'Pagamento confirmado e licença activada.',
                'pagamento_id' => $pagamentoId,
                'licenca_id' => (int) $dados['licenca_id'],
                'estado_pagamento' => 'confirmado',
                'estado_licenca' => 'activa',
                'inicio' => $dadosAssinatura['inicio'],
                'validade' => $dadosAssinatura['validade'],
                'licenca_assinada' => $licencaAssinada
            ];

        } catch (Throwable $e) {

            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Cancela um pagamento pendente.
     * Não activa nem altera as datas da licença.
     */
    public function cancelarPagamento(
        int $pagamentoId,
        ?string $enderecoIp = null
    ): array {

        if ($pagamentoId <= 0) {
            throw new InvalidArgumentException(
                'Identificador de pagamento inválido.'
            );
        }

        try {
            $this->pdo->beginTransaction();

            $stmt = $this->pdo->prepare("
                SELECT
                    p.id,
                    p.licenca_id,
                    p.estado,
                    l.instalacao_id
                FROM pagamentos p
                INNER JOIN licencas l
                    ON l.id = p.licenca_id
                WHERE p.id = ?
                FOR UPDATE
            ");

            $stmt->execute([$pagamentoId]);
            $pagamento = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$pagamento) {
                throw new RuntimeException(
                    'Pagamento não encontrado.'
                );
            }

            if ($pagamento['estado'] !== 'pendente') {
                throw new RuntimeException(
                    'Só é possível cancelar pagamentos pendentes.'
                );
            }

            $stmt = $this->pdo->prepare("
                UPDATE pagamentos
                SET estado = 'cancelado'
                WHERE id = ?
                  AND estado = 'pendente'
            ");

            $stmt->execute([$pagamentoId]);

            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException(
                    'Não foi possível cancelar o pagamento.'
                );
            }

            $this->registarLog(
                (int) $pagamento['instalacao_id'],
                (int) $pagamento['licenca_id'],
                'PAGAMENTO_CANCELADO',
                'Pagamento pendente cancelado.',
                $enderecoIp
            );

            $this->pdo->commit();

            return [
                'sucesso' => true,
                'mensagem' => 'Pagamento cancelado.',
                'pagamento_id' => $pagamentoId,
                'estado' => 'cancelado'
            ];

        } catch (Throwable $e) {

            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Regista eventos no histórico de licenciamento.
     */
    private function registarLog(
        int $instalacaoId,
        int $licencaId,
        string $evento,
        string $descricao,
        ?string $enderecoIp = null
    ): void {

        $stmt = $this->pdo->prepare("
            INSERT INTO logs_licenciamento (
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
            $enderecoIp
        ]);
    }
}
