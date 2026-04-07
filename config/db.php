<?php
// config/db.php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Dotenv\Dotenv;

// Carica le variabili d'ambiente dal file .env (una volta sola)
if (!isset($_ENV['DB_HOST'])) {
    $dotenv = Dotenv::createImmutable(__DIR__ . '/../');
    $dotenv->load();

    // Valida che le variabili obbligatorie siano presenti
    $dotenv->required(['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'JWT_SECRET'])
           ->notEmpty();
}

class Database
{
    private static ?PDO $conn = null;

    /**
     * Restituisce la connessione PDO singleton.
     * La connessione viene creata solo alla prima chiamata.
     */
    public static function connect(): PDO
    {
        if (self::$conn === null) {
            $dsn = sprintf(
                'mysql:host=%s;dbname=%s;charset=%s',
                $_ENV['DB_HOST'],
                $_ENV['DB_NAME'],
                $_ENV['DB_CHARSET'] ?? 'utf8mb4'
            );

            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::MYSQL_ATTR_FOUND_ROWS   => true, // UPDATE restituisce righe trovate, non solo modificate
            ];

            try {
                self::$conn = new PDO($dsn, $_ENV['DB_USER'], $_ENV['DB_PASS'], $options);
            } catch (PDOException $e) {
                // In produzione non esporre mai il messaggio reale
                $isDebug = ($_ENV['APP_DEBUG'] ?? 'false') === 'true';
                $message = $isDebug
                    ? 'Connessione DB fallita: ' . $e->getMessage()
                    : 'Errore di connessione al database';

                http_response_code(503);
                header('Content-Type: application/json');
                echo json_encode(['error' => $message]);
                exit;
            }
        }

        return self::$conn;
    }

    /**
     * Chiude esplicitamente la connessione (utile per script long-running).
     */
    public static function disconnect(): void
    {
        self::$conn = null;
    }

    // Impedisce clonazione e deserializzazione dell'istanza singleton
    private function __clone() {}
    public function __wakeup(): void
    {
        throw new \RuntimeException('Impossibile deserializzare il singleton Database.');
    }
}
