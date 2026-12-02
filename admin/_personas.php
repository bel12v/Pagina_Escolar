<?php
/**
 * Utilidades del módulo "Personas" (usuarios, alumnos, maestros).
 * Lo incluyen: gestion_usuarios.php, gestion_alumnos.php, gestion_maestros.php,
 * crear_usuario.php, editar_alumno.php, editar_maestro.php y subir_foto.php.
 * No es una página: si se abre directamente responde 404.
 */

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/layout.php';

const PERSONAS_GRADOS = ['1er Semestre', '2do Semestre', '3er Semestre', '4to Semestre', '5to Semestre', '6to Semestre'];
const PERSONAS_MIN_PASSWORD = 8;

/** Valida los datos generales del usuario. Devuelve [datos, errores]. */
function personas_validar_basicos(array $src): array
{
    $d = [
        'nombre'           => input_str('nombre', '', $src),
        'apellido'         => input_str('apellido', '', $src),
        'email'            => mb_strtolower(input_str('email', '', $src)),
        'telefono'         => input_str('telefono', '', $src),
        'fecha_nacimiento' => input_str('fecha_nacimiento', '', $src),
    ];
    $err = [];
    if ($d['nombre'] === '' || mb_strlen($d['nombre']) > 100) $err[] = 'El nombre es obligatorio (máximo 100 caracteres).';
    if ($d['apellido'] === '' || mb_strlen($d['apellido']) > 100) $err[] = 'El apellido es obligatorio (máximo 100 caracteres).';
    if (!filter_var($d['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($d['email']) > 100) $err[] = 'Escribe un correo electrónico válido.';
    if ($d['telefono'] !== '' && !preg_match('/^[0-9 +()\-]{7,20}$/', $d['telefono'])) $err[] = 'El teléfono solo puede tener números, espacios y + ( ) - (7 a 20 caracteres).';
    if ($d['fecha_nacimiento'] !== '') {
        $f = DateTime::createFromFormat('!Y-m-d', $d['fecha_nacimiento']);
        if (!$f || $f->format('Y-m-d') !== $d['fecha_nacimiento'] || $f > new DateTime() || (int)$f->format('Y') < 1900) {
            $err[] = 'La fecha de nacimiento no es válida.';
        }
    }
    $d['telefono'] = $d['telefono'] === '' ? null : $d['telefono'];
    $d['fecha_nacimiento'] = $d['fecha_nacimiento'] === '' ? null : $d['fecha_nacimiento'];
    return [$d, $err];
}

/** Valida contraseña + confirmación. Si $obligatoria es false y ambas vienen vacías devuelve null sin error. */
function personas_validar_password(string $pass, string $conf, bool $obligatoria, array &$err): ?string
{
    if ($pass === '' && $conf === '' && !$obligatoria) return null;
    if (mb_strlen($pass) < PERSONAS_MIN_PASSWORD) {
        $err[] = 'La contraseña debe tener al menos ' . PERSONAS_MIN_PASSWORD . ' caracteres.';
        return null;
    }
    if (mb_strlen($pass) > 72) {
        $err[] = 'La contraseña no puede tener más de 72 caracteres.';
        return null;
    }
    if ($pass !== $conf) {
        $err[] = 'La contraseña y su confirmación no coinciden.';
        return null;
    }
    return $pass;
}

function personas_email_existe(PDO $pdo, string $email, int $excluirId = 0): bool
{
    $st = $pdo->prepare('SELECT 1 FROM usuarios WHERE email = ? AND id <> ? LIMIT 1');
    $st->execute([$email, $excluirId]);
    return (bool)$st->fetchColumn();
}

function personas_matricula_existe(PDO $pdo, string $matricula, int $excluirId = 0): bool
{
    $st = $pdo->prepare('SELECT 1 FROM alumnos WHERE matricula = ? AND id <> ? LIMIT 1');
    $st->execute([$matricula, $excluirId]);
    return (bool)$st->fetchColumn();
}

function personas_matricula_valida(string $m): bool
{
    return (bool)preg_match('/^[A-Za-z0-9\-]{3,20}$/', $m);
}

/** Matrícula automática única: COB{año}{id a 4 dígitos} (con sufijo si ya existiera). */
function personas_generar_matricula(PDO $pdo, int $id): string
{
    $base = 'COB' . date('Y') . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
    $m = $base;
    for ($i = 1; personas_matricula_existe($pdo, $m, $id); $i++) {
        $m = substr($base, 0, 17) . '-' . $i;
    }
    return $m;
}

/** Devuelve [id => "6to A (6to Semestre)"] para los <select>. */
function personas_grupos(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SELECT id, nombre, grado FROM grupos ORDER BY grado, nombre') as $g) {
        $out[(int)$g['id']] = $g['nombre'] . ($g['grado'] ? ' (' . $g['grado'] . ')' : '');
    }
    return $out;
}

/** Crea la fila complementaria (alumnos / maestros) si el rol la necesita y no existe. */
function personas_sincronizar_rol(PDO $pdo, int $id, string $rol): void
{
    if ($rol === 'alumno') {
        $st = $pdo->prepare('SELECT 1 FROM alumnos WHERE id = ?');
        $st->execute([$id]);
        if (!$st->fetchColumn()) {
            $pdo->prepare("INSERT INTO alumnos (id, matricula, grado, grupo_id) VALUES (?, ?, '1er Semestre', NULL)")
                ->execute([$id, personas_generar_matricula($pdo, $id)]);
        }
    } elseif ($rol === 'docente') {
        $pdo->prepare('INSERT IGNORE INTO maestros (id, especialidad) VALUES (?, NULL)')->execute([$id]);
    }
}

/** Número de sesiones de clase (filas de grupo_materias + horarios) asignadas a un docente. */
function personas_asignaciones_docente(PDO $pdo, int $id): int
{
    $st = $pdo->prepare('SELECT (SELECT COUNT(*) FROM grupo_materias WHERE maestro_id = ?) + (SELECT COUNT(*) FROM horarios WHERE maestro_id = ?)');
    $st->execute([$id, $id]);
    return (int)$st->fetchColumn();
}

/** Administradores vigentes distintos de $excluirId. */
function personas_otros_admins_vigentes(PDO $pdo, int $excluirId): int
{
    $st = $pdo->prepare("SELECT COUNT(*) FROM usuarios WHERE rol = 'admin' AND estado = 'vigente' AND id <> ?");
    $st->execute([$excluirId]);
    return (int)$st->fetchColumn();
}

function personas_buscar(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT id, nombre, apellido, email, telefono, fecha_nacimiento, foto, rol, estado, fecha_registro FROM usuarios WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/**
 * Comprueba si el cambio de rol/estado de $u deja el sistema en un estado válido.
 * Devuelve un mensaje de error o null si se permite.
 */
function personas_validar_cambio(PDO $pdo, array $u, string $nuevoRol, string $nuevoEstado, int $adminId): ?string
{
    $esAdminVigente = $u['rol'] === 'admin' && $u['estado'] === 'vigente';
    $sigueAdminVigente = $nuevoRol === 'admin' && $nuevoEstado === 'vigente';
    if ((int)$u['id'] === $adminId) {
        if ($nuevoRol !== 'admin') return 'No puedes quitarte a ti mismo el rol de administrador.';
        if ($nuevoEstado !== 'vigente') return 'No puedes desactivar tu propia cuenta.';
    }
    if ($esAdminVigente && !$sigueAdminVigente && personas_otros_admins_vigentes($pdo, (int)$u['id']) === 0) {
        return 'Debe quedar al menos un administrador vigente en el sistema.';
    }
    if ($u['rol'] === 'docente' && $nuevoRol !== 'docente') {
        $n = personas_asignaciones_docente($pdo, (int)$u['id']);
        if ($n > 0) return "No se puede cambiar el rol: el docente tiene $n " . ($n === 1 ? 'clase asignada' : 'clases asignadas') . '. Reasígnalas primero en "Asignar materias".';
    }
    return null;
}

function personas_no_encontrado(?string $rol): string
{
    return match ($rol) { 'alumno' => 'El alumno no existe.', 'docente' => 'El docente no existe.', default => 'El usuario no existe.' };
}

/** Activa o desactiva un usuario. Devuelve [ok, mensaje]. */
function personas_cambiar_estado(PDO $pdo, int $id, int $adminId, ?string $rolEsperado = null): array
{
    $u = personas_buscar($pdo, $id);
    if (!$u || ($rolEsperado && $u['rol'] !== $rolEsperado)) return [false, personas_no_encontrado($rolEsperado)];
    $nuevo = $u['estado'] === 'vigente' ? 'inactivo' : 'vigente';
    if ($error = personas_validar_cambio($pdo, $u, $u['rol'], $nuevo, $adminId)) return [false, $error];
    $pdo->prepare('UPDATE usuarios SET estado = ? WHERE id = ?')->execute([$nuevo, $id]);
    $nombre = $u['nombre'] . ' ' . $u['apellido'];
    return [true, $nuevo === 'vigente' ? "Se activó la cuenta de $nombre." : "Se desactivó la cuenta de $nombre. Ya no podrá iniciar sesión."];
}

/** Elimina un usuario con todas las validaciones. Devuelve [ok, mensaje]. */
function personas_eliminar(PDO $pdo, int $id, int $adminId, ?string $rolEsperado = null): array
{
    $u = personas_buscar($pdo, $id);
    if (!$u || ($rolEsperado && $u['rol'] !== $rolEsperado)) return [false, personas_no_encontrado($rolEsperado)];
    if ($id === $adminId) return [false, 'No puedes eliminar tu propia cuenta.'];
    if ($u['rol'] === 'admin' && $u['estado'] === 'vigente' && personas_otros_admins_vigentes($pdo, $id) === 0) {
        return [false, 'Debe quedar al menos un administrador vigente en el sistema.'];
    }
    if ($u['rol'] === 'docente') {
        $n = personas_asignaciones_docente($pdo, $id);
        if ($n > 0) {
            return [false, "No se puede eliminar a {$u['nombre']} {$u['apellido']}: tiene $n " . ($n === 1 ? 'clase asignada' : 'clases asignadas')
                . ' en los horarios. Desactívalo o reasigna sus materias en "Asignar materias" antes de eliminarlo.'];
        }
    }
    try {
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$id]);
        $pdo->commit();
    } catch (PDOException $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($ex->getCode() === '23000') {
            return [false, 'No se puede eliminar: el usuario tiene registros relacionados. Desactívalo en su lugar.'];
        }
        throw $ex;
    }
    personas_borrar_foto($pdo, $u['foto'], $id);
    return [true, "Se eliminó a {$u['nombre']} {$u['apellido']}."];
}

/** Borra del disco una foto subida si ya no la usa ningún otro usuario. */
function personas_borrar_foto(PDO $pdo, ?string $foto, int $idDueno): void
{
    $foto = basename((string)$foto);
    if ($foto === '' || $foto === 'default.jpg') return;
    $st = $pdo->prepare('SELECT COUNT(*) FROM usuarios WHERE foto = ? AND id <> ?');
    $st->execute([$foto, $idDueno]);
    if ((int)$st->fetchColumn() > 0) return;
    $ruta = APP_ROOT . '/assets/uploads/' . $foto;
    if (is_file($ruta)) @unlink($ruta);
}

function personas_es_duplicado(PDOException $ex): bool
{
    return $ex->getCode() === '23000' && (int)($ex->errorInfo[1] ?? 0) === 1062;
}

/** Bloque HTML de errores de validación. */
function personas_errores(array $errores): string
{
    if (!$errores) return '';
    $li = '';
    foreach ($errores as $m) $li .= '<li>' . e($m) . '</li>';
    return '<div class="alert alert-error" role="alert">' . icon('alert-circle') . '<div><strong>Revisa los datos:</strong><ul class="mt">' . $li . '</ul></div></div>';
}

/** <option> de un select con el valor marcado. */
function personas_options(array $opciones, string|int|null $actual, string $vacio = ''): string
{
    $html = $vacio !== '' ? '<option value="">' . e($vacio) . '</option>' : '';
    foreach ($opciones as $valor => $texto) {
        $sel = (string)$valor === (string)$actual ? ' selected' : '';
        $html .= '<option value="' . e($valor) . '"' . $sel . '>' . e($texto) . '</option>';
    }
    return $html;
}

/** Opciones de grado, incluyendo el valor actual si no es uno de los estándar. */
function personas_opciones_grado(?string $actual): array
{
    $op = array_combine(PERSONAS_GRADOS, PERSONAS_GRADOS);
    if ($actual !== null && $actual !== '' && !isset($op[$actual])) $op = [$actual => $actual] + $op;
    return $op;
}

/** Formulario de restablecer contraseña (campos) para las páginas de edición. */
function personas_campos_password(): string
{
    return '<div class="field"><label for="password">Nueva contraseña</label>'
        . '<input class="input" type="password" id="password" name="password" minlength="' . PERSONAS_MIN_PASSWORD . '" maxlength="72" autocomplete="new-password">'
        . '<span class="hint">Déjala en blanco para conservar la actual. Mínimo ' . PERSONAS_MIN_PASSWORD . ' caracteres.</span></div>'
        . '<div class="field"><label for="password_confirm">Confirmar contraseña</label>'
        . '<input class="input" type="password" id="password_confirm" name="password_confirm" minlength="' . PERSONAS_MIN_PASSWORD . '" maxlength="72" autocomplete="new-password"></div>';
}

/** Formulario (tarjeta) para cambiar la foto de un usuario. $volver: usuarios|alumno|maestro. */
function personas_form_foto(array $u, string $volver): string
{
    return '<form method="post" action="' . e(base_url('admin/subir_foto.php')) . '" enctype="multipart/form-data">'
        . csrf_field()
        . '<input type="hidden" name="id" value="' . (int)$u['id'] . '">'
        . '<input type="hidden" name="volver" value="' . e($volver) . '">'
        . '<div class="field"><label for="foto">Nueva foto</label>'
        . '<input class="input" type="file" id="foto" name="foto" accept="image/jpeg,image/png,image/webp" required>'
        . '<span class="hint">JPG, PNG o WebP de hasta 2 MB.</span></div>'
        . '<button type="submit" class="btn btn-secondary btn-sm">' . icon('upload') . 'Subir foto</button>'
        . '</form>';
}
