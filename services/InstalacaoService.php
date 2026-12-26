
<?php

require_once __DIR__ . '/../config/database.php';

class InstalacaoService
{
    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::conectar();
    }

    public function registar(
        int $empresaId,
        string $codigo,
        string $computador,
        string $sistemaOperativo,
        string $versao
    ): int {

        $sql = "INSERT INTO instalacoes
                (
                    empresa_id,
                    codigo_instalacao,
                    nome_computador,
                    sistema_operativo,
                    versao_sistema
                )
                VALUES (?, ?, ?, ?, ?)";

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute([
            $empresaId,
            $codigo,
            $computador,
            $sistemaOperativo,
            $versao
        ]);

        return (int) $this->pdo->lastInsertId();
    }
}
