<?php

declare(strict_types=1);

class SincronizacaoDispositivosService
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function sincronizar(int $instalacaoId, array $dispositivos): array
    {
        if ($instalacaoId <= 0) {
            throw new InvalidArgumentException('Instalação inválida.');
        }

        if (count($dispositivos) > 100) {
            throw new InvalidArgumentException('Limite de dispositivos por pedido excedido.');
        }

        $estados = ['pendente', 'activo', 'bloqueado', 'revogado'];
        $validados = [];
        $uuids = [];
        $codigos = [];

        foreach ($dispositivos as $dispositivo) {
            if (!is_array($dispositivo)) {
                throw new InvalidArgumentException('Registo de dispositivo inválido.');
            }

            $uuid = strtolower(trim((string) ($dispositivo['uuid'] ?? '')));
            $nome = trim((string) ($dispositivo['nome_dispositivo'] ?? ''));
            $codigo = trim((string) ($dispositivo['codigo_dispositivo'] ?? ''));
            $estado = (string) ($dispositivo['estado'] ?? '');

            if (!preg_match(
                '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
                $uuid
            )) {
                throw new InvalidArgumentException('UUID de dispositivo inválido.');
            }

            if (
                $nome === '' ||
                mb_strlen($nome, 'UTF-8') > 100 ||
                $codigo === '' ||
                strlen($codigo) > 50 ||
                !in_array($estado, $estados, true)
            ) {
                throw new InvalidArgumentException('Dados de dispositivo inválidos.');
            }

            if (isset($uuids[$uuid]) || isset($codigos[$codigo])) {
                throw new InvalidArgumentException('Existem dispositivos duplicados no pedido.');
            }

            $uuids[$uuid] = true;
            $codigos[$codigo] = true;

            $ultimaConexao = null;
            $data = $dispositivo['ultima_conexao'] ?? null;

            if ($data !== null && $data !== '') {
                if (!is_string($data)) {
                    throw new InvalidArgumentException('Data de última conexão inválida.');
                }

                try {
                    $ultimaConexao = (new DateTimeImmutable(
                        $data,
                        new DateTimeZone('UTC')
                    ))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                } catch (Throwable $e) {
                    throw new InvalidArgumentException('Data de última conexão inválida.');
                }
            }

            $validados[] = [
                'uuid' => $uuid,
                'nome_dispositivo' => $nome,
                'codigo_dispositivo' => $codigo,
                'estado' => $estado,
                'ultima_conexao' => $ultimaConexao
            ];
        }

        $verificar = $this->pdo->prepare(
            'SELECT uuid, codigo_dispositivo
             FROM dispositivos_pos_central
             WHERE instalacao_id = :instalacao_id'
        );

        $verificar->execute([':instalacao_id' => $instalacaoId]);

        $existentes = $verificar->fetchAll(PDO::FETCH_ASSOC);

        $codigosPorUuid = [];

        foreach ($existentes as $existente) {
            $codigosPorUuid[$existente['uuid']] = $existente['codigo_dispositivo'];
        }

        foreach ($validados as $dispositivo) {
            foreach ($existentes as $existente) {
                if (
                    $existente['codigo_dispositivo'] === $dispositivo['codigo_dispositivo'] &&
                    $existente['uuid'] !== $dispositivo['uuid']
                ) {
                    throw new InvalidArgumentException(
                        'Código de dispositivo já associado a outro UUID.'
                    );
                }
            }

            if (
                isset($codigosPorUuid[$dispositivo['uuid']]) &&
                $codigosPorUuid[$dispositivo['uuid']] !== $dispositivo['codigo_dispositivo']
            ) {
                throw new InvalidArgumentException(
                    'O UUID já está associado a outro código de dispositivo.'
                );
            }
        }

        $sql = "
            INSERT INTO dispositivos_pos_central (
                instalacao_id,
                uuid,
                nome_dispositivo,
                codigo_dispositivo,
                estado,
                ultima_conexao,
                sincronizado_em
            ) VALUES (
                :instalacao_id,
                :uuid,
                :nome_dispositivo,
                :codigo_dispositivo,
                :estado,
                :ultima_conexao,
                UTC_TIMESTAMP()
            )
            ON DUPLICATE KEY UPDATE
                nome_dispositivo = VALUES(nome_dispositivo),
                estado = CASE
                    WHEN estado IN ('bloqueado', 'revogado') THEN estado
                    ELSE VALUES(estado)
                END,
                ultima_conexao = CASE
                    WHEN VALUES(ultima_conexao) IS NULL
                        THEN ultima_conexao
                    WHEN ultima_conexao IS NULL
                        THEN VALUES(ultima_conexao)
                    ELSE GREATEST(ultima_conexao, VALUES(ultima_conexao))
                END,
                sincronizado_em = UTC_TIMESTAMP()
        ";

        $stmt = $this->pdo->prepare($sql);

        foreach ($validados as $dispositivo) {
            $stmt->execute([
                ':instalacao_id' => $instalacaoId,
                ':uuid' => $dispositivo['uuid'],
                ':nome_dispositivo' => $dispositivo['nome_dispositivo'],
                ':codigo_dispositivo' => $dispositivo['codigo_dispositivo'],
                ':estado' => $dispositivo['estado'],
                ':ultima_conexao' => $dispositivo['ultima_conexao']
            ]);
        }

        return [
            'total_recebido' => count($validados),
            'sucesso' => true
        ];
    }
}