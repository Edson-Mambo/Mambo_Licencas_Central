
<?php

require_once __DIR__ . '/config/database.php';

try {
    $pdo = Database::conectar();

    echo "<h2>Servidor de Licenciamento</h2>";
    echo "<p style='color:green;'>Ligação à base de dados estabelecida!</p>";

    $stmt = $pdo->query("SELECT COUNT(*) AS total FROM planos");
    $resultado = $stmt->fetch();

    echo "<p>Planos registados: " . $resultado['total'] . "</p>";

} catch (Throwable $e) {
    echo "<p style='color:red;'>Erro: " .
         htmlspecialchars($e->getMessage()) . "</p>";
}
