
<?php

require_once __DIR__ . '/../config/database.php';

class ConsultaLicencasService
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
{
    $this->pdo = $pdo ?? Database::conectar();
}

    /**
     * Lista todas as licenças com os dados
     * da empresa, instalação e plano.
     */
    public function listar(): array
    {
        $sql = "
            SELECT
                l.id,
                l.codigo_licenca,
                l.tipo,
                l.inicio,
                l.validade,
                l.estado,
                l.activada_em,
                l.criado_em,

                e.id AS empresa_id,
                e.nome_empresa AS empresa_nome,
                e.contacto AS empresa_contacto,
                e.email AS empresa_email,

                i.id AS instalacao_id,
                i.codigo_instalacao,
                i.nome_computador,
                i.sistema_operativo,
                i.versao_sistema,

                p.id AS plano_id,
                p.nome AS plano_nome,
                p.duracao_dias

            FROM licencas l

            INNER JOIN instalacoes i
                ON i.id = l.instalacao_id

            INNER JOIN empresas e
                ON e.id = i.empresa_id

            INNER JOIN planos p
                ON p.id = l.plano_id

            ORDER BY l.criado_em DESC, l.id DESC
        ";

        $stmt = $this->pdo->query($sql);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    /**
     * Lista exclusivamente as licenças de uma instalação.
     * Inclui a assinatura digital para validação no cliente.
     */
    public function listarPorInstalacao(int $instalacaoId): array
    {
        if ($instalacaoId <= 0) {
            throw new InvalidArgumentException(
                'Identificação da instalação inválida.'
            );
        }

        $sql = "
            SELECT
                l.id,
                l.codigo_licenca,
                l.tipo,
                l.inicio,
                l.validade,
                l.estado,
                l.activada_em,
                l.criado_em,
                l.licenca_assinada,

                p.id AS plano_id,
                p.nome AS plano_nome,
                p.duracao_dias

            FROM licencas l

            INNER JOIN planos p
                ON p.id = l.plano_id

            WHERE l.instalacao_id = ?

            ORDER BY
                l.inicio ASC,
                l.id ASC
        ";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$instalacaoId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
