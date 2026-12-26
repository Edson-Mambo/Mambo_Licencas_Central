
<?php

class Database
{
    private static $host = '127.0.0.1';
    private static $dbname = 'mambo_licencas_central';
    private static $username = 'root';
    private static $password = '';

    public static function conectar()
    {
        try {
            return new PDO(
                "mysql:host=" . self::$host .
                ";dbname=" . self::$dbname .
                ";charset=utf8mb4",
                self::$username,
                self::$password,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false
                ]
            );

        } catch (PDOException $e) {
            error_log($e->getMessage());
            throw new RuntimeException(
                'Erro ao ligar à base de dados.'
            );
        }
    }
}
