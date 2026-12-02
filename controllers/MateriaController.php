<?php
// controllers/MateriaController.php
// Traduce las peticiones de api/materias.php a llamadas del modelo y responde en JSON.
// Requiere includes/bootstrap.php cargado (usa json_response()).

require_once __DIR__ . '/../models/materia.php';

class MateriaController {
    private Materia $materiaModel;

    public function __construct(PDO $db) {
        $this->materiaModel = new Materia($db);
    }

    // GET /api/materias.php[?id=N][&activas=1]
    public function get(?int $id = null, bool $soloActivas = false): never {
        if ($id) {
            $materia = $this->materiaModel->obtenerPorId($id);
            if (!$materia) {
                json_response(['status' => 'error', 'message' => 'Materia no encontrada'], 404);
            }
            json_response(['status' => 'success', 'data' => $materia]);
        }
        json_response(['status' => 'success', 'data' => $this->materiaModel->obtenerTodas($soloActivas)]);
    }

    // POST: crear
    public function post(array $datos): never {
        try {
            $nuevoId = $this->materiaModel->crear($datos);
        } catch (DomainException $e) {          // duplicado (clave o correo)
            json_response(['status' => 'error', 'message' => $e->getMessage()], 409);
        } catch (InvalidArgumentException $e) {  // datos inválidos
            json_response(['status' => 'error', 'message' => $e->getMessage()], 422);
        } catch (PDOException $e) {
            $this->errorBd($e);
        }
        json_response(['status' => 'success', 'message' => 'Materia creada correctamente', 'id' => $nuevoId], 201);
    }

    // PUT: actualizar datos y/o estado. Con solo {"estado":0|1} cambia el estado.
    public function put(?int $id, array $datos): never {
        if (!$id || !$this->materiaModel->obtenerPorId($id)) {
            json_response(['status' => 'error', 'message' => 'Materia no encontrada'], 404);
        }
        try {
            $soloEstado = array_key_exists('estado', $datos) && !isset($datos['nombre']) && !isset($datos['clave']);
            if (!$soloEstado) {
                $this->materiaModel->actualizar($id, $datos);
            }
            if (array_key_exists('estado', $datos)) {
                if (!in_array((string)$datos['estado'], ['0', '1'], true)) {
                    throw new InvalidArgumentException('El estado debe ser 0 (inactiva) o 1 (activa).');
                }
                $this->materiaModel->cambiarEstado($id, (string)$datos['estado'] === '1');
            }
        } catch (DomainException $e) {          // duplicado (clave o correo)
            json_response(['status' => 'error', 'message' => $e->getMessage()], 409);
        } catch (InvalidArgumentException $e) {  // datos inválidos
            json_response(['status' => 'error', 'message' => $e->getMessage()], 422);
        } catch (PDOException $e) {
            $this->errorBd($e);
        }
        json_response(['status' => 'success', 'message' => 'Materia actualizada', 'data' => $this->materiaModel->obtenerPorId($id)]);
    }

    // DELETE: solo si la materia no tiene uso; si lo tiene, se sugiere desactivarla.
    public function delete(?int $id): never {
        if (!$id) {
            json_response(['status' => 'error', 'message' => 'Materia no encontrada'], 404);
        }
        try {
            $usos = $this->materiaModel->usos($id);
            $resultado = $this->materiaModel->eliminar($id);
        } catch (PDOException $e) {
            $this->errorBd($e);
        }
        if ($resultado === 'no_existe') {
            json_response(['status' => 'error', 'message' => 'Materia no encontrada'], 404);
        }
        if ($resultado === 'en_uso') {
            json_response([
                'status'  => 'error',
                'message' => 'No se puede eliminar: la materia tiene ' . Materia::describirUsos($usos) . '. Desactívala para que ya no se ofrezca.',
                'en_uso'  => true,
                'usos'    => $usos,
            ], 409);
        }
        json_response(['status' => 'success', 'message' => 'Materia eliminada']);
    }

    private function errorBd(PDOException $e): never {
        error_log('api/materias: ' . $e->getMessage());
        if ($e->getCode() === '23000') {
            json_response(['status' => 'error', 'message' => 'La operación entra en conflicto con datos existentes (clave duplicada o registros relacionados).'], 409);
        }
        json_response(['status' => 'error', 'message' => 'Error interno al procesar la materia.'], 500);
    }
}
