<?php
// models/materia.php
// Modelo de la tabla materias (MySQL). Lo usan api/materias.php (vía MateriaController),
// api/materias_global.php (práctica multibase) y admin/materias.php.

class Materia {
    private PDO $conn;

    public function __construct(PDO $db) {
        $this->conn = $db;
    }

    // Obtener todas las materias (opcionalmente solo las activas)
    public function obtenerTodas(bool $soloActivas = false): array {
        $query = "SELECT id, nombre, clave, creditos, estado FROM materias"
               . ($soloActivas ? " WHERE estado = 1" : "")
               . " ORDER BY nombre";
        return $this->conn->query($query)->fetchAll(PDO::FETCH_ASSOC);
    }

    // Obtener una materia por ID (false si no existe)
    public function obtenerPorId(int $id): array|false {
        $stmt = $this->conn->prepare("SELECT id, nombre, clave, creditos, estado FROM materias WHERE id = :id");
        $stmt->execute([':id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * Valida y normaliza los datos de una materia.
     * Lanza InvalidArgumentException con un mensaje para el usuario si algo está mal.
     */
    public static function validar(array $datos): array {
        $nombre   = trim((string)($datos['nombre'] ?? ''));
        $clave    = strtoupper(trim((string)($datos['clave'] ?? '')));
        $creditos = $datos['creditos'] ?? 5;

        if ($nombre === '' || mb_strlen($nombre) > 100) {
            throw new InvalidArgumentException('El nombre es obligatorio (máximo 100 caracteres).');
        }
        if ($clave === '' || mb_strlen($clave) > 20 || !preg_match('/^[A-Z0-9\-_]+$/u', $clave)) {
            throw new InvalidArgumentException('La clave es obligatoria: hasta 20 letras, números o guiones, sin espacios.');
        }
        if (filter_var($creditos, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]) === false) {
            throw new InvalidArgumentException('Los créditos deben ser un número entero entre 1 y 20.');
        }
        return ['nombre' => $nombre, 'clave' => $clave, 'creditos' => (int)$creditos];
    }

    /** ¿Existe otra materia con esa clave? */
    public function claveEnUso(string $clave, ?int $excluirId = null): bool {
        $stmt = $this->conn->prepare("SELECT COUNT(*) FROM materias WHERE clave = ? AND id <> ?");
        $stmt->execute([$clave, $excluirId ?? 0]);
        return (int)$stmt->fetchColumn() > 0;
    }

    // Crear una nueva materia. Devuelve el ID.
    public function crear(array $datos): int {
        $d = self::validar($datos);
        if ($this->claveEnUso($d['clave'])) {
            throw new DomainException('Ya existe una materia con la clave ' . $d['clave'] . '.');
        }
        $stmt = $this->conn->prepare("INSERT INTO materias (nombre, clave, creditos, estado) VALUES (:nombre, :clave, :creditos, 1)");
        $stmt->execute([':nombre' => $d['nombre'], ':clave' => $d['clave'], ':creditos' => $d['creditos']]);
        return (int)$this->conn->lastInsertId();
    }

    // Actualizar nombre, clave y créditos.
    // Transacción local de MySQL: si algo falla, rollBack deja la materia como estaba.
    public function actualizar(int $id, array $datos): bool {
        $d = self::validar($datos);
        if ($this->claveEnUso($d['clave'], $id)) {
            throw new DomainException('Ya existe otra materia con la clave ' . $d['clave'] . '.');
        }
        try {
            $this->conn->beginTransaction();
            $stmt = $this->conn->prepare("UPDATE materias SET nombre = :nombre, clave = :clave, creditos = :creditos WHERE id = :id");
            $stmt->execute([':nombre' => $d['nombre'], ':clave' => $d['clave'], ':creditos' => $d['creditos'], ':id' => $id]);
            $this->conn->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            throw $e;
        }
    }

    // Activar (1) o desactivar (0) una materia. Devuelve false si no existe.
    public function cambiarEstado(int $id, bool $activa): bool {
        if (!$this->obtenerPorId($id)) {
            return false;
        }
        $stmt = $this->conn->prepare("UPDATE materias SET estado = ? WHERE id = ?");
        $stmt->execute([$activa ? 1 : 0, $id]);
        return true;
    }

    /** Cuántos registros dependen de la materia (si hay alguno, no se puede borrar). */
    public function usos(int $id): array {
        $tablas = [
            'calificaciones'       => 'calificaciones',
            'inscripciones'        => 'alumno_materias',
            'horarios de grupo'    => 'grupo_materias',
            'ofertas de reinscripción' => 'materias_disponibles',
            'horarios'             => 'horarios',
            'asignaciones docentes' => 'docente_materias',
        ];
        $usos = [];
        foreach ($tablas as $etiqueta => $tabla) {
            $stmt = $this->conn->prepare("SELECT COUNT(*) FROM `$tabla` WHERE materia_id = ?");
            $stmt->execute([$id]);
            $n = (int)$stmt->fetchColumn();
            if ($n > 0) {
                $usos[$etiqueta] = $n;
            }
        }
        return $usos;
    }

    /** Texto legible de los usos: "3 calificaciones, 2 inscripciones". */
    public static function describirUsos(array $usos): string {
        $partes = [];
        foreach ($usos as $etiqueta => $n) {
            $partes[] = $n . ' ' . $etiqueta;
        }
        return implode(', ', $partes);
    }

    /**
     * Elimina la materia solo si no tiene uso.
     * Devuelve 'eliminada', 'no_existe' o 'en_uso'.
     */
    public function eliminar(int $id): string {
        if (!$this->obtenerPorId($id)) {
            return 'no_existe';
        }
        if ($this->usos($id)) {
            return 'en_uso';
        }
        $stmt = $this->conn->prepare("DELETE FROM materias WHERE id = :id");
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0 ? 'eliminada' : 'no_existe';
    }
}
