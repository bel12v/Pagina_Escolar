<?php
// models/usuario.php
// Modelo de la tabla usuarios para la API (api/usuarios.php). Nunca devuelve la contraseña.

class Usuario {
    private PDO $conn;

    private const CAMPOS = "id, nombre, apellido, email, telefono, rol, estado, fecha_registro";

    public function __construct(PDO $db) {
        $this->conn = $db;
    }

    // Obtener todos los usuarios
    public function obtenerTodos(): array {
        return $this->conn->query("SELECT " . self::CAMPOS . " FROM usuarios ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    }

    // Obtener un usuario por ID (false si no existe)
    public function obtenerPorId(int $id): array|false {
        $stmt = $this->conn->prepare("SELECT " . self::CAMPOS . " FROM usuarios WHERE id = :id");
        $stmt->execute([':id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /** Valida y normaliza. Lanza InvalidArgumentException con un mensaje para el usuario. */
    public static function validar(array $datos): array {
        $d = [
            'nombre'   => trim((string)($datos['nombre'] ?? '')),
            'apellido' => trim((string)($datos['apellido'] ?? '')),
            'email'    => strtolower(trim((string)($datos['email'] ?? ''))),
            'password' => (string)($datos['password'] ?? ''),
            'telefono' => trim((string)($datos['telefono'] ?? '')),
            'rol'      => (string)($datos['rol'] ?? ''),
            'estado'   => (string)($datos['estado'] ?? 'vigente'),
        ];
        $faltan = [];
        foreach (['nombre', 'apellido', 'email', 'password', 'rol'] as $campo) {
            if ($d[$campo] === '') $faltan[] = $campo;
        }
        if ($faltan) {
            throw new InvalidArgumentException('Faltan datos obligatorios: ' . implode(', ', $faltan) . '.');
        }
        if (mb_strlen($d['nombre']) > 100 || mb_strlen($d['apellido']) > 100) {
            throw new InvalidArgumentException('Nombre y apellido admiten hasta 100 caracteres.');
        }
        if (!filter_var($d['email'], FILTER_VALIDATE_EMAIL) || strlen($d['email']) > 100) {
            throw new InvalidArgumentException('El correo electrónico no es válido.');
        }
        if (strlen($d['password']) < 8) {
            throw new InvalidArgumentException('La contraseña debe tener al menos 8 caracteres.');
        }
        if (!in_array($d['rol'], ['admin', 'docente', 'alumno'], true)) {
            throw new InvalidArgumentException('Rol no válido (admin, docente o alumno).');
        }
        if (!in_array($d['estado'], ['vigente', 'inactivo'], true)) {
            throw new InvalidArgumentException('Estado no válido (vigente o inactivo).');
        }
        if (mb_strlen($d['telefono']) > 20) {
            throw new InvalidArgumentException('El teléfono admite hasta 20 caracteres.');
        }
        return $d;
    }

    public function emailEnUso(string $email): bool {
        $stmt = $this->conn->prepare("SELECT COUNT(*) FROM usuarios WHERE email = ?");
        $stmt->execute([$email]);
        return (int)$stmt->fetchColumn() > 0;
    }

    // Crear un nuevo usuario (con su fila en alumnos/maestros). Devuelve el ID.
    public function crear(array $datos): int {
        $d = self::validar($datos);
        if ($this->emailEnUso($d['email'])) {
            throw new DomainException('Ya existe un usuario con ese correo.');
        }

        $this->conn->beginTransaction();
        try {
            $stmt = $this->conn->prepare(
                "INSERT INTO usuarios (nombre, apellido, email, password, telefono, rol, estado)
                 VALUES (:nombre, :apellido, :email, :password, :telefono, :rol, :estado)"
            );
            $stmt->execute([
                ':nombre'   => $d['nombre'],
                ':apellido' => $d['apellido'],
                ':email'    => $d['email'],
                ':password' => function_exists('hash_password') ? hash_password($d['password']) : password_hash($d['password'], PASSWORD_DEFAULT),
                ':telefono' => $d['telefono'] !== '' ? $d['telefono'] : null,
                ':rol'      => $d['rol'],
                ':estado'   => $d['estado'],
            ]);
            $id = (int)$this->conn->lastInsertId();

            if ($d['rol'] === 'alumno') {
                $this->conn->prepare("INSERT INTO alumnos (id, matricula, grado, grupo_id) VALUES (?, ?, '1er Semestre', NULL)")
                    ->execute([$id, 'COB' . date('Y') . str_pad((string)$id, 4, '0', STR_PAD_LEFT)]);
            } elseif ($d['rol'] === 'docente') {
                $this->conn->prepare("INSERT INTO maestros (id, especialidad) VALUES (?, NULL)")->execute([$id]);
            }
            $this->conn->commit();
            return $id;
        } catch (Throwable $e) {
            $this->conn->rollBack();
            throw $e;
        }
    }
}
