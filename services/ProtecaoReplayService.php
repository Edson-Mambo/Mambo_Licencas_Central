<?php

require_once __DIR__ . '/../config/database.php';

class ProtecaoReplayService
{
    private PDO $pdo;

    // Tolerância máxima: 5 minutos.
    private const TOLERANCIA_SEGUNDOS = 300;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::conectar();
    }

    public function validar(
        int $instalacaoId,
        int $timestamp,
        string $nonce
    ): bool {

        if ($instalacaoId <= 0) {
            throw new InvalidArgumentException(
                'Identificação da instalação inválida.'
            );
        }

        if (abs(time() - $timestamp) > self::TOLERANCIA_SEGUNDOS) {
            throw new RuntimeException(
                'Pedido expirado ou timestamp inválido.'
            );
        }

        if (!preg_match('/^[a-f0-9]{64}$/', $nonce)) {
            throw new InvalidArgumentException(
                'Identificador do pedido inválido.'
            );
        }

        try {
            $stmt = $this->pdo->prepare("
                INSERT INTO api_pedidos
                (
                    instalacao_id,
                    nonce,
                    timestamp_pedido
                )
                VALUES (?, ?, ?)
            ");

            $stmt->execute([
                $instalacaoId,
                $nonce,
                $timestamp
            ]);

            return true;

        } catch (PDOException $e) {

            if ($e->getCode() === '23000') {
                throw new RuntimeException(
                    'Pedido repetido. Acesso recusado.'
                );
            }

            throw $e;
        }
    }

    public function limparAntigos(): int
    {
        $stmt = $this->pdo->prepare("
            DELETE FROM api_pedidos
            WHERE criado_em < UTC_TIMESTAMP() - INTERVAL 1 DAY
        ");

        $stmt->execute();

        return $stmt->rowCount();
    }
}