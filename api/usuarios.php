<?php
// api/usuarios.php
// Solo administrador. Las escrituras requieren el token CSRF (cabecera X-CSRF-Token).
//   GET  api/usuarios.php[?id=N]
//   POST api/usuarios.php   {"nombre","apellido","email","password","rol","estado"?,"telefono"?}

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../controllers/UsuarioController.php';

header('X-Content-Type-Options: nosniff');

require_role('admin', true);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    $controller = new UsuarioController($pdo);

    if ($method === 'GET') {
        $controller->get(input_int('id', null, $_GET));
    }
    if ($method === 'POST') {
        csrf_verify(true);
        $raw = file_get_contents('php://input');
        $input = $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($input)) {
            $input = $_POST;
            unset($input['csrf']);
        }
        $controller->post($input);
    }

    header('Allow: GET, POST');
    json_response(['status' => 'error', 'message' => 'Método no permitido'], 405);
} catch (Throwable $e) {
    error_log('api/usuarios.php: ' . $e->getMessage());
    json_response(['status' => 'error', 'message' => 'Error interno del servidor.'], 500);
}
