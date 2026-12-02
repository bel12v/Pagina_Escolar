<?php
// api/materias_global.php
// Consulta global: une las materias (MySQL) con su oferta (MongoDB) por clave.
// Correspondencia: materias.clave (MySQL) = clave_materia (MongoDB).

header("Content-Type: application/json; charset=UTF-8");
header("X-Content-Type-Options: nosniff");

require_once __DIR__ . '/../db.php';                 // conexión MySQL ($conn)
require_once __DIR__ . '/../models/materia.php';     // modelo existente (Fuente A)
require_once __DIR__ . '/../models/OfertaMongo.php'; // Fuente B

$estado = 'completo';
$fuentesFallidas = [];

// Fuente A: MySQL, con el modelo que ya usa la API.
try {
    $materias = (new Materia($conn))->obtenerTodas();
} catch (Throwable $e) {
    error_log('materias_global (MySQL): ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['estado' => 'error', 'fuentes_fallidas' => [['fuente' => 'mysql', 'error' => 'MySQL no está disponible']], 'data' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

// Fuente B: MongoDB. Si no responde, el resultado queda "parcial".
try {
    $oferta = (new OfertaMongo())->obtenerTodas();
} catch (Throwable $e) { // Throwable: también cubre la falta de la extensión mongodb (XAMPP)
    $oferta = null;   // null = no se sabe (nunca 0)
    $estado = 'parcial';
    // El detalle técnico va al log del servidor; al cliente solo un mensaje genérico.
    error_log('materias_global (MongoDB): ' . $e->getMessage());
    $fuentesFallidas[] = ['fuente' => 'mongodb', 'error' => 'MongoDB no está disponible'];
}

$resultado = [];

// 1. Cada materia de MySQL, con su oferta de MongoDB si existe.
foreach ($materias as $m) {
    $o = $oferta[$m['clave']] ?? null;
    $resultado[] = [
        'clave'           => $m['clave'],
        'nombre'          => $m['nombre'],
        'creditos'        => $m['creditos'],
        'periodo'         => $o['periodo'] ?? null,
        'cupo'            => $o['cupo'] ?? null,
        'inscritos'       => $o['inscritos'] ?? null,
        'correspondencia' => $oferta === null ? 'no_verificable' : ($o ? 'completa' : 'sin_correspondencia'),
    ];
}

// 2. Ofertas de MongoDB cuya clave no existe en MySQL.
$clavesMysql = array_column($materias, 'clave');
foreach ($oferta ?? [] as $clave => $o) {
    if (!in_array($clave, $clavesMysql, true)) {
        $resultado[] = [
            'clave' => $clave, 'nombre' => null, 'creditos' => null,
            'periodo' => $o['periodo'], 'cupo' => $o['cupo'], 'inscritos' => $o['inscritos'],
            'correspondencia' => 'sin_correspondencia',
        ];
    }
}

echo json_encode([
    'estado'           => $estado,
    'fuentes_fallidas' => $fuentesFallidas,
    'data'             => $resultado,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
