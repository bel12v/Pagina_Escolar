<?php
/**
 * Conexión PDO a MariaDB/MySQL. Define $pdo (y $conn como alias para los modelos).
 *
 * Las credenciales por defecto son las del entorno local (XAMPP). Para otro equipo o
 * servidor, crea config/db.local.php (no se sube a git) con:
 *
 *   <?php return ['host' => '...', 'port' => 3306, 'dbname' => '...', 'user' => '...', 'pass' => '...'];
 */

$config = [
    'host'   => 'localhost',
    'port'   => 3306,
    'dbname' => 'pagina_escolar',
    'user'   => 'root',
    'pass'   => 'root',
];

$local = __DIR__ . '/db.local.php';
if (is_file($local)) {
    $config = array_merge($config, (array)require $local);
}

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $config['host'], (int)$config['port'], $config['dbname']),
        $config['user'],
        $config['pass'],
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
    $conn = $pdo;
} catch (PDOException $e) {
    error_log('Error de conexión a la base de datos: ' . $e->getMessage());
    http_response_code(503);
    exit('El sistema no está disponible en este momento. Intenta más tarde.');
}
unset($config, $local);
