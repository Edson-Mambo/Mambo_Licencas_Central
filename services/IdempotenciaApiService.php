<?php

declare(strict_types=1);

class IdempotenciaApiService
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    private function validarUuid(string $uuid): string
    {
        $uuid = strtolower(trim($uuid));

        if (!preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
            $uuid
        )) {
            throw new InvalidArgumentException(
                'UUID da operação inválido.'
            );
        }

        return $uuid;
    }

    private function normalizarPayload(array $payload): string
    {
        $normalizar = function ($valor) use (&$normalizar) {
            if (!is_array($valor)) {
                return $valor;
            }

            if (array_is_list($valor)) {
                return array_map($normalizar, $valor);
            }

            ksort($valor, SORT_STRING);

            foreach ($valor as $chave => $item) {
                $valor[$chave] = $normalizar($item);
            }

            return $valor;
        };

        return json_encode(
            $normalizar($payload),
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES |
            JSON_PRESERVE_ZERO_FRACTION |
            JSON_THROW_ON_ERROR
        );
    }

    /**
     * Deve ser chamado dentro da transacção da operação.
     *
     * Retorna:
     * - nova: operação ainda não registada;
     * - concluida: operação já executada, com dados anteriores;
     * - ocupada: operação existente ainda em processamento.
     * - conflito: UUID reutilizado com conteúdo ou endpoint diferente.
     */
    public function verificarOuReservar(
        int $instalacaoId,
        string $operacaoUuid,
        string $endpoint,
        array $payload
    ): array {
        if (!$this->pdo->inTransaction()) {
            throw new RuntimeException(
                'A idempotência exige uma transacção activa.'
            );
        }

        if ($instalacaoId <= 0) {
            throw new InvalidArgumentException(
                'Identificador da instalação inválido.'
            );
        }

        $operacaoUuid = $this->validarUuid($operacaoUuid);
        $endpoint = trim($endpoint);

        if ($endpoint === '' || strlen($endpoint) > 100) {
            throw new InvalidArgumentException(
                'Endpoint de idempotência inválido.'
            );
        }

        $payloadJson = $this->normalizarPayload($payload);
        $payloadHash = hash('sha256', $payloadJson);

        $inserir = $this->pdo->prepare(
            "INSERT IGNORE INTO api_operacoes_idempotentes
                (
                    instalacao_id,
                    operacao_uuid,
                    endpoint,
                    payload_hash,
                    estado,
                    criado_em
                )
             VALUES
                (
                    :instalacao_id,
                    :operacao_uuid,
                    :endpoint,
                    :payload_hash,
                    'processing',
                    NOW()
                )"
        );

        $inserir->execute([
            ':instalacao_id' => $instalacaoId,
            ':operacao_uuid' => $operacaoUuid,
            ':endpoint' => $endpoint,
            ':payload_hash' => $payloadHash
        ]);

        $nova = $inserir->rowCount() === 1;

        $consultar = $this->pdo->prepare(
            "SELECT
                endpoint,
                payload_hash,
                estado,
                resposta_json
             FROM api_operacoes_idempotentes
             WHERE instalacao_id = :instalacao_id
               AND operacao_uuid = :operacao_uuid
             LIMIT 1
             FOR UPDATE"
        );

        $consultar->execute([
            ':instalacao_id' => $instalacaoId,
            ':operacao_uuid' => $operacaoUuid
        ]);

        $registo = $consultar->fetch(PDO::FETCH_ASSOC);

        if (!$registo) {
            throw new RuntimeException(
                'Não foi possível reservar a operação idempotente.'
            );
        }

        if (
            !hash_equals(
                (string) $registo['payload_hash'],
                $payloadHash
            ) ||
            !hash_equals(
                (string) $registo['endpoint'],
                $endpoint
            )
        ) {
            return [
                'estado' => 'conflito',
                'dados' => null
            ];
        }

        if ($nova) {
            return [
                'estado' => 'nova',
                'dados' => null
            ];
        }

        if ($registo['estado'] === 'completed') {
            $dados = json_decode(
                (string) $registo['resposta_json'],
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            if (!is_array($dados)) {
                throw new RuntimeException(
                    'A resposta idempotente armazenada é inválida.'
                );
            }

            return [
                'estado' => 'concluida',
                'dados' => $dados
            ];
        }

        return [
            'estado' => 'ocupada',
            'dados' => null
        ];
    }

    public function concluir(
        int $instalacaoId,
        string $operacaoUuid,
        array $dados
    ): void {
        if (!$this->pdo->inTransaction()) {
            throw new RuntimeException(
                'A conclusão idempotente exige uma transacção activa.'
            );
        }

        $operacaoUuid = $this->validarUuid($operacaoUuid);

        $resposta = json_encode(
            $dados,
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES |
            JSON_THROW_ON_ERROR
        );

        $stmt = $this->pdo->prepare(
            "UPDATE api_operacoes_idempotentes
             SET estado = 'completed',
                 resposta_json = :resposta_json,
                 processado_em = NOW()
             WHERE instalacao_id = :instalacao_id
               AND operacao_uuid = :operacao_uuid
               AND estado = 'processing'"
        );

        $stmt->execute([
            ':resposta_json' => $resposta,
            ':instalacao_id' => $instalacaoId,
            ':operacao_uuid' => $operacaoUuid
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException(
                'Não foi possível concluir o registo idempotente.'
            );
        }
    }
}