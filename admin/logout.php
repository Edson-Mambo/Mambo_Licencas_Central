
<?php

require_once __DIR__ . '/auth.php';

// Encerrar sessão administrativa.
terminarSessaoAdmin();

// Voltar ao login.
header('Location: login.php');
exit;
