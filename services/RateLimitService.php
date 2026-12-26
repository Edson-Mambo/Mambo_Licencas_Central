
<?php

require_once __DIR__ . '/../config/database.php';

class RateLimitService
{
    private PDO $pdo;

    private const MAX_TENTATIVAS = 10;
    private const JANELA_MINUTOS = 15;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::conectar();
    }

    /**
     * Verifica se a instalação pode efectuar uma tentativa.
     */
    public function verificar(
        string $codigoInstalacao,
        ?string $enderecoIp
    ): bool {

        $codigoInstalacao = trim($codigoInstalacao);

        if ($codigoInstalacao === '') {
            throw new InvalidArgumentException(
                'Código de instalação inválido.'
            );
        }

        if (
            $enderecoIp === null ||
            !filter_var($enderecoIp, FILTER_VALIDATE_IP)
        ) {
            throw new InvalidArgumentException(
                'Endereço IP inválido.'
            );
        }

        $stmt = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM api_tentativas
            WHERE codigo_instalacao = ?
              AND endereco_ip = ?
              AND criado_em >=
                  UTC_TIMESTAMP() - INTERVAL " . self::JANELA_MINUTOS . " MINUTE
        ");

        $stmt->execute([
            $codigoInstalacao,
            $enderecoIp
        ]);

        $total = (int) $stmt->fetchColumn();

        if ($total >= self::MAX_TENTATIVAS) {
            throw new RuntimeException(
                'Limite de tentativas atingido. Tente novamente mais tarde.'
            );
        }

        return true;
    }

    /**
     * Regista uma tentativa de autenticação falhada em UTC.
     */
    public function registarFalha(
        string $codigoInstalacao,
        ?string $enderecoIp
    ): void {

        $codigoInstalacao = trim($codigoInstalacao);

        if ($codigoInstalacao === '') {
            return;
        }

        if (
            $enderecoIp === null ||
            !filter_var($enderecoIp, FILTER_VALIDATE_IP)
        ) {
            return;
        }

        $stmt = $this->pdo->prepare("
            INSERT INTO api_tentativas
            (
                codigo_instalacao,
                endereco_ip,
                criado_em
            )
            VALUES (?, ?, UTC_TIMESTAMP())
        ");

        $stmt->execute([
            $codigoInstalacao,
            $enderecoIp
        ]);
    }

    /**
     * Remove tentativas com mais de um dia.
     */
    public function limparAntigas(): int
    {
        $stmt = $this->pdo->prepare("
            DELETE FROM api_tentativas
            WHERE criado_em < UTC_TIMESTAMP() - INTERVAL 1 DAY
        ");

        $stmt->execute();

        return $stmt->rowCount();
    }
}
