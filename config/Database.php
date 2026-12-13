<?php
namespace Config;

use PDO;
use PDOException;
use RuntimeException;

class Database {
    // No Docker, o host deve ser o nome do serviço definido no YAML (ex: 'db')
    // No Laragon, continua sendo 'localhost'
    private $host;
    private $port;
    private $db_name;
    private $username;
    private $password;
    private $conn;

    public function __construct() {
        $this->host     = getenv('DB_HOST')     ?: "localhost";
        $this->port     = (int) (getenv('DB_PORT') ?: 3306);
        $this->db_name  = getenv('DB_DATABASE') ?: "parking";
        $this->username = getenv('DB_USERNAME') ?: "root";
        $this->password = getenv('DB_PASSWORD') ?: "";
    }

    public function connect() {
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            // Prepared statements reais no servidor: parâmetros nunca são
            // interpolados no SQL, nem mesmo pelo driver.
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        // Bloqueia "stacked queries" (ex.: "1; DROP TABLE ...") no protocolo.
        $multiStatements = defined('Pdo\\Mysql::ATTR_MULTI_STATEMENTS')
            ? constant('Pdo\\Mysql::ATTR_MULTI_STATEMENTS')
            : (defined('PDO::MYSQL_ATTR_MULTI_STATEMENTS') ? PDO::MYSQL_ATTR_MULTI_STATEMENTS : null);
        if ($multiStatements !== null) {
            $options[$multiStatements] = false;
        }

        try {
            $this->conn = new PDO(
                "mysql:host={$this->host};port={$this->port};dbname={$this->db_name};charset=utf8mb4",
                $this->username,
                $this->password,
                $options
            );
            return $this->conn;
        } catch (PDOException $e) {
            // O detalhe (host, usuário, código) vai só para o log do servidor.
            error_log('[database] Falha de conexão: ' . $e->getMessage());

            throw new RuntimeException('Não foi possível conectar ao banco de dados.', 0, $e);
        }
    }
}
