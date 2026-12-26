
<?php

require_once __DIR__ . '/../config/database.php';

class HistoricoLicencasService
{
    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::conectar();
    }

    /**
     * Lista todo o histórico de licenciamento.
     */
    public function listar(): array
    {
        $sql = "
            SELECT
                log.id,
                log.instalacao_id,
                log.licenca_id,
                log.evento,
                log.descricao,
                log.endereco_ip,
                log.criado_em,

                l.codigo_licenca,
                l.tipo AS tipo_licenca,

                i.codigo_instalacao,
                i.nome_computador,

                e.nome_empresa

            FROM logs_licenciamento log

            LEFT JOIN licencas l
                ON l.id = log.licenca_id

            LEFT JOIN instalacoes i
                ON i.id = log.instalacao_id

            LEFT JOIN empresas e
                ON e.id = i.empresa_id

            ORDER BY log.criado_em DESC, log.id DESC
        ";

        $stmt = $this->pdo->query($sql);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Consulta o histórico de uma licença específica.
     */
    public function buscarPorLicenca(int $licencaId): array
    {
        if ($licencaId <= 0) {
            throw new InvalidArgumentException(
                'ID de licença inválido.'
            );
        }

        $sql = "
            SELECT
                log.id,
                log.instalacao_id,
                log.licenca_id,
                log.evento,
                log.descricao,
                log.endereco_ip,
                log.criado_em,

                l.codigo_licenca,
                l.tipo AS tipo_licenca,

                i.codigo_instalacao,
                i.nome_computador,

                e.nome_empresa

            FROM logs_licenciamento log

            LEFT JOIN licencas l
                ON l.id = log.licenca_id

            LEFT JOIN instalacoes i
                ON i.id = log.instalacao_id

            LEFT JOIN empresas e
                ON e.id = i.empresa_id

            WHERE log.licenca_id = ?

            ORDER BY log.criado_em DESC, log.id DESC
        ";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$licencaId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
