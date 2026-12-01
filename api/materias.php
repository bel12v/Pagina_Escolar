<?php
// api/materias.php
// GET: cualquier usuario autenticado.  POST/PUT/DELETE: solo administrador + token CSRF (cabecera X-CSRF-Token).
//   GET    api/materias.php[?id=N][&activas=1]
//   POST   api/materias.php                 {"nombre","clave","creditos"}
//   PUT    api/materias.php?id=N            {"nombre","clave","creditos"} o {"estado":0|1}
//   DELETE api/materias.php?id=N            (409 si la materia tiene uso: desactívala)

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../controllers/MateriaController.php';

header('X-Content-Type-Options: nosniff');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$id     = input_int('id', null, $_GET);

/** Cuerpo JSON (o formulario como respaldo). */
function leer_cuerpo(): array {
    $raw = file_get_contents('php://input');
    $json = $raw !== '' ? json_decode($raw, true) : null;
    if (is_array($json)) return $json;
    if ($raw !== '' && $json === null && empty($_POST)) {
        json_response(['status' => 'error', 'message' => 'El cuerpo de la petición no es JSON válido.'], 400);
    }
    $datos = $_POST;
    unset($datos['csrf']);
    return $datos;
}

try {
    if ($method === 'GET') {
        require_role(['admin', 'docente', 'alumno'], true);
        (new MateriaController($pdo))->get($id, ($_GET['activas'] ?? '') === '1');
    }

    if (!in_array($method, ['POST', 'PUT', 'DELETE'], true)) {
        header('Allow: GET, POST, PUT, DELETE');
        json_response(['status' => 'error', 'message' => 'Método no permitido'], 405);
    }

    require_role('admin', true);
    csrf_verify(true);
    $controller = new MateriaController($pdo);

    match ($method) {
        'POST'   => $controller->post(leer_cuerpo()),
        'PUT'    => $controller->put($id, leer_cuerpo()),
        'DELETE' => $controller->delete($id),
    };
} catch (Throwable $e) {
    error_log('api/materias.php: ' . $e->getMessage());
    json_response(['status' => 'error', 'message' => 'Error interno del servidor.'], 500);
}
