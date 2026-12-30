<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

class SincronizacaoInstalacaoService
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::conectar();
    }

    public function sincronizar(
        int $instalacaoId,
        array $metadados,
        ?string $enderecoIp = null
    ): array {
        if ($instalacaoId <= 0) {
            throw new InvalidArgumentException('Instalacao invalida.');
        }

        $nome = trim((string)($metadados['nome_computador'] ?? ''));
        $sistema = trim((string)($metadados['sistema_operativo'] ?? ''));
        $versao = trim((string)($metadados['versao_sistema'] ?? ''));

        if ($nome === '' || strlen($nome) > 150) {
            throw new InvalidArgumentException('Nome do computador invalido.');
        }

        if ($sistema === '' || strlen($sistema) > 100) {
            throw new InvalidArgumentException('Sistema operativo invalido.');
        }

        if ($versao === '' || strlen($versao) > 50) {
            throw new InvalidArgumentException('Versao do sistema invalida.');
        }

        $ip = $metadados['ip_tailscale'] ?? null;

        if ($ip !== null) {
            if (!is_string($ip)) {
                throw new InvalidArgumentException('IP Tailscale invalido.');
            }

            $ip = trim($ip);

            if ($ip === '') {
                $ip = null;
            } elseif (
                strlen($ip) > 45 ||
                !filter_var($ip, FILTER_VALIDATE_IP)
            ) {
                throw new InvalidArgumentException('IP Tailscale invalido.');
            }
        }

        if (
            $enderecoIp !== null &&
            !filter_var($enderecoIp, FILTER_VALIDATE_IP)
        ) {
            $enderecoIp = null;
        }

        $stmt = $this->pdo->prepare("
            SELECT id
            FROM instalacoes
            WHERE id = ?
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->execute([$instalacaoId]);

        if (!$stmt->fetchColumn()) {
            throw new RuntimeException('Instalacao nao encontrada.');
        }

        if ($ip !== null) {
            $stmt = $this->pdo->prepare("
                UPDATE instalacoes
                SET nome_computador = ?,
                    sistema_operativo = ?,
                    versao_sistema = ?,
                    ip_tailscale = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $nome, $sistema, $versao, $ip, $instalacaoId
            ]);
        } else {
            $stmt = $this->pdo->prepare("
                UPDATE instalacoes
                SET nome_computador = ?,
                    sistema_operativo = ?,
                    versao_sistema = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $nome, $sistema, $versao, $instalacaoId
            ]);
        }

        $descricao = json_encode([
            'nome_computador' => $nome,
            'sistema_operativo' => $sistema,
            'versao_sistema' => $versao,
            'ip_tailscale_actualizado' => $ip !== null
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $log = $this->pdo->prepare("
            INSERT INTO logs_licenciamento
                (instalacao_id, evento, descricao, endereco_ip, criado_em)
            VALUES
                (?, 'INSTALACAO_METADADOS_ACTUALIZADOS', ?, ?, UTC_TIMESTAMP())
        ");

        $log->execute([$instalacaoId, $descricao, $enderecoIp]);

        return [
            'instalacao_id' => $instalacaoId,
            'sincronizado' => true,
            'ip_tailscale_actualizado' => $ip !== null
        ];
    }
}