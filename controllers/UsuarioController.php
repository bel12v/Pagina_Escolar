<?php
// controllers/UsuarioController.php
// Traduce las peticiones de api/usuarios.php a llamadas del modelo y responde en JSON.
// Requiere includes/bootstrap.php cargado (usa json_response()).

require_once __DIR__ . '/../models/usuario.php';

class UsuarioController {
    private Usuario $usuarioModel;

    public function __construct(PDO $db) {
        $this->usuarioModel = new Usuario($db);
    }

    // GET /api/usuarios.php[?id=N]
    public function get(?int $id = null): never {
        if ($id) {
            $usuario = $this->usuarioModel->obtenerPorId($id);
            if (!$usuario) {
                json_response(['status' => 'error', 'message' => 'Usuario no encontrado'], 404);
            }
            json_response(['status' => 'success', 'data' => $usuario]);
        }
        json_response(['status' => 'success', 'data' => $this->usuarioModel->obtenerTodos()]);
    }

    // POST: crear
    public function post(array $datos): never {
        try {
            $nuevoId = $this->usuarioModel->crear($datos);
        } catch (DomainException $e) {          // duplicado (clave o correo)
            json_response(['status' => 'error', 'message' => $e->getMessage()], 409);
        } catch (InvalidArgumentException $e) {  // datos inválidos
            json_response(['status' => 'error', 'message' => $e->getMessage()], 422);
        } catch (PDOException $e) {
            error_log('api/usuarios: ' . $e->getMessage());
            if ($e->getCode() === '23000') {
                json_response(['status' => 'error', 'message' => 'El correo o la matrícula ya están registrados.'], 409);
            }
            json_response(['status' => 'error', 'message' => 'Error interno al crear el usuario.'], 500);
        }
        json_response(['status' => 'success', 'message' => 'Usuario creado', 'data' => $this->usuarioModel->obtenerPorId($nuevoId)], 201);
    }
}
