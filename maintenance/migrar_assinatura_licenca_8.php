
<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/AssinaturaService.php';

date_default_timezone_set('UTC');

$pdo = Database::conectar();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$licencaId = 8;
$evento = 'LICENCA_ASSINATURA_ATUALIZADA';

try {
    $pdo->beginTransaction();

    $sql = "
        SELECT
            l.id,
            l.instalacao_id,
            l.codigo_licenca,
            l.tipo,
            l.inicio,
            l.validade,
            l.estado,
            l.licenca_assinada,
            i.codigo_instalacao,
            i.estado AS estado_instalacao,
            p.nome AS plano,
            p.duracao_dias
        FROM licencas l
        INNER JOIN instalacoes i ON i.id = l.instalacao_id
        INNER JOIN planos p ON p.id = l.plano_id
        WHERE l.id = :id
        FOR UPDATE
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute(['id' => $licencaId]);
    $licenca = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$licenca) {
        throw new RuntimeException('Licença não encontrada.');
    }

    if ($licenca['estado'] !== 'activa') {
        throw new RuntimeException('A licença não está activa.');
    }

    if ($licenca['estado_instalacao'] !== 'activa') {
        throw new RuntimeException('A instalação não está activa.');
    }

    if (strtotime($licenca['validade'] . ' UTC') <= time()) {
        throw new RuntimeException('A licença está expirada.');
    }

    if ($licenca['tipo'] !== 'teste' ||
        (int)$licenca['duracao_dias'] !== 14) {
        throw new RuntimeException('Plano ou duração inesperados.');
    }

    $assinaturaAntiga = json_decode(
        $licenca['licenca_assinada'],
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (
        !isset($assinaturaAntiga['dados']) ||
        !isset($assinaturaAntiga['assinatura']) ||
        $assinaturaAntiga['algoritmo'] !== 'RSA-SHA256'
    ) {
        throw new RuntimeException('Assinatura antiga inválida.');
    }

    $jsonAntigo = base64_decode($assinaturaAntiga['dados'], true);

    if ($jsonAntigo === false) {
        throw new RuntimeException('Dados antigos em Base64 inválidos.');
    }

    $dadosAntigos = json_decode(
        $jsonAntigo,
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (
        ($dadosAntigos['schema_version'] ?? null) !== 1 ||
        (int)($dadosAntigos['licenca_id'] ?? 0) !== $licencaId ||
        ($dadosAntigos['codigo_licenca'] ?? '') !== $licenca['codigo_licenca'] ||
        ($dadosAntigos['codigo_instalacao'] ?? '') !== $licenca['codigo_instalacao']
    ) {
        throw new RuntimeException('Os dados antigos não correspondem à licença.');
    }

    $chavePublicaPath = __DIR__ . '/../security/chave_publica.pem';
    $chavePublica = openssl_pkey_get_public(
        file_get_contents($chavePublicaPath)
    );

    if ($chavePublica === false) {
        throw new RuntimeException('Não foi possível carregar a chave pública.');
    }

    $assinaturaBinaria = base64_decode(
        $assinaturaAntiga['assinatura'],
        true
    );

    $verificacao = openssl_verify(
        $jsonAntigo,
        $assinaturaBinaria,
        $chavePublica,
        OPENSSL_ALGO_SHA256
    );

    openssl_free_key($chavePublica);

    if ($verificacao !== 1) {
        throw new RuntimeException('A assinatura antiga não é válida.');
    }

    $dadosNovos = [
        'schema_version' => 2,
        'licenca_id' => $licencaId,
        'codigo_licenca' => $licenca['codigo_licenca'],
        'codigo_instalacao' => $licenca['codigo_instalacao'],
        'plano' => $licenca['plano'],
        'tipo' => $licenca['tipo'],
        'estado' => $licenca['estado'],
        'duracao_dias' => (int)$licenca['duracao_dias'],
        'inicio' => $dadosAntigos['inicio'],
        'validade' => $dadosAntigos['validade'],
        'issued_at' => gmdate('Y-m-d\TH:i:s\Z')
    ];

    if (
        $dadosNovos['inicio'] !== gmdate('Y-m-d\TH:i:s\Z', strtotime($licenca['inicio'] . ' UTC')) ||
        $dadosNovos['validade'] !== gmdate('Y-m-d\TH:i:s\Z', strtotime($licenca['validade'] . ' UTC'))
    ) {
        throw new RuntimeException('As datas da assinatura antiga não correspondem à base de dados.');
    }

    $assinaturaService = new AssinaturaService();
    $novaAssinatura = $assinaturaService->assinar($dadosNovos);

    $jsonNovaAssinatura = json_encode(
        $novaAssinatura,
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES |
        JSON_THROW_ON_ERROR
    );

    $update = $pdo->prepare("
        UPDATE licencas
        SET licenca_assinada = :assinatura
        WHERE id = :id
          AND estado = 'activa'
    ");

    $update->execute([
        'assinatura' => $jsonNovaAssinatura,
        'id' => $licencaId
    ]);

    if ($update->rowCount() !== 1) {
        throw new RuntimeException('Não foi possível actualizar a assinatura.');
    }

    $log = $pdo->prepare("
        INSERT INTO logs_licenciamento
        (instalacao_id, licenca_id, evento, descricao, endereco_ip, criado_em)
        VALUES
        (:instalacao, :licenca, :evento, :descricao, :ip, UTC_TIMESTAMP())
    ");

    $log->execute([
        'instalacao' => $licenca['instalacao_id'],
        'licenca' => $licencaId,
        'evento' => $evento,
        'descricao' => 'Migração controlada da assinatura da licença schema v1 para schema v2. Estado e validade preservados.',
        'ip' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
    ]);

    $pdo->commit();

    echo "MIGRACAO CONCLUIDA COM SUCESSO" . PHP_EOL;
    echo "Licença: " . $licencaId . PHP_EOL;
    echo "Schema: 2" . PHP_EOL;
    echo "Estado preservado: activa" . PHP_EOL;
    echo "Validade preservada: " . $licenca['validade'] . PHP_EOL;

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    echo "MIGRACAO NAO CONCLUIDA" . PHP_EOL;
    echo "Motivo: " . $e->getMessage() . PHP_EOL;
    exit(1);
}
