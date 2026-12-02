<?php
require_once __DIR__ . '/_personas.php';
$admin = require_role('admin');

$id = input_int('id', 0, $_GET) ?? 0;
$cargar = static function (PDO $pdo, int $id): ?array {
    $st = $pdo->prepare("SELECT u.id, u.nombre, u.apellido, u.email, u.telefono, u.fecha_nacimiento, u.foto, u.estado, u.fecha_registro,
                                a.matricula, a.grado, a.grupo_id
                         FROM usuarios u LEFT JOIN alumnos a ON a.id = u.id
                         WHERE u.id = ? AND u.rol = 'alumno'");
    $st->execute([$id]);
    return $st->fetch() ?: null;
};
$alumno = $cargar($pdo, $id);
if (!$alumno) {
    flash('error', 'El alumno no existe.');
    redirect('admin/gestion_alumnos.php');
}

$grupos = personas_grupos($pdo);
$v = $alumno;
$errores = [];

if (is_post()) {
    csrf_verify();
    [$d, $errores] = personas_validar_basicos($_POST);
    $matricula = strtoupper(input_str('matricula'));
    $grado = input_str('grado');
    $grupoId = input_int('grupo_id');
    $estado = input_str('estado');
    $password = personas_validar_password($_POST['password'] ?? '', $_POST['password_confirm'] ?? '', false, $errores);

    if ($matricula === '') $errores[] = 'La matrícula es obligatoria.';
    elseif (!personas_matricula_valida($matricula)) $errores[] = 'La matrícula solo puede tener letras, números y guiones (3 a 20 caracteres).';
    elseif (personas_matricula_existe($pdo, $matricula, $id)) $errores[] = "La matrícula $matricula ya está asignada a otro alumno.";
    if (!isset(personas_opciones_grado($alumno['grado'])[$grado])) $errores[] = 'Selecciona un grado válido.';
    if ($grupoId !== null && !isset($grupos[$grupoId])) $errores[] = 'El grupo seleccionado no existe.';
    if (!in_array($estado, ['vigente', 'inactivo'], true)) $errores[] = 'Selecciona un estado válido.';
    if (!$errores && personas_email_existe($pdo, $d['email'], $id)) $errores[] = 'Ya existe otro usuario con el correo ' . $d['email'] . '.';

    $v = array_merge($v, $d, ['matricula' => $matricula, 'grado' => $grado, 'grupo_id' => $grupoId, 'estado' => $estado]);

    if (!$errores) {
        try {
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE usuarios SET nombre = ?, apellido = ?, email = ?, telefono = ?, fecha_nacimiento = ?, estado = ? WHERE id = ?')
                ->execute([$d['nombre'], $d['apellido'], $d['email'], $d['telefono'], $d['fecha_nacimiento'], $estado, $id]);
            $pdo->prepare('INSERT INTO alumnos (id, matricula, grado, grupo_id) VALUES (?, ?, ?, ?)
                           ON DUPLICATE KEY UPDATE matricula = VALUES(matricula), grado = VALUES(grado), grupo_id = VALUES(grupo_id)')
                ->execute([$id, $matricula, $grado, $grupoId]);
            if ($password !== null) {
                $pdo->prepare('UPDATE usuarios SET password = ?, intentos_fallidos = 0, bloqueado_hasta = NULL WHERE id = ?')
                    ->execute([hash_password($password), $id]);
            }
            $pdo->commit();
            flash('success', 'Se guardaron los datos de ' . $d['nombre'] . ' ' . $d['apellido'] . '.' . ($password !== null ? ' La contraseña se restableció.' : ''));
            redirect('admin/editar_alumno.php?id=' . $id);
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if (!personas_es_duplicado($ex)) throw $ex;
            $errores[] = str_contains($ex->getMessage(), 'matricula')
                ? 'La matrícula ya está asignada a otro alumno.'
                : 'Ya existe otro usuario con ese correo electrónico.';
        }
    }
}

$st = $pdo->prepare('SELECT (SELECT COUNT(*) FROM alumno_materias WHERE alumno_id = ?) materias, (SELECT COUNT(*) FROM calificaciones WHERE alumno_id = ?) calificaciones');
$st->execute([$id, $id]);
$resumen = $st->fetch();

layout_start('Editar alumno', 'alumnos', [
    'subtitle' => $alumno['nombre'] . ' ' . $alumno['apellido'],
    'actions'  => '<a class="btn btn-secondary" href="' . e(base_url('admin/gestion_alumnos.php')) . '">' . icon('arrow-left') . 'Volver</a>',
    'styles'   => ['css/personas.css'],
]);
echo personas_errores($errores);
?>
<div class="grid grid-sidebar">
    <form method="post" class="card" autocomplete="off">
        <?= csrf_field() ?>
        <div class="card-header"><div><h2>Datos personales</h2></div></div>
        <div class="card-body">
            <div class="form-grid">
                <div class="field"><label for="nombre">Nombre *</label><input class="input" id="nombre" name="nombre" maxlength="100" required value="<?= e($v['nombre']) ?>"></div>
                <div class="field"><label for="apellido">Apellido *</label><input class="input" id="apellido" name="apellido" maxlength="100" required value="<?= e($v['apellido']) ?>"></div>
                <div class="field"><label for="email">Correo electrónico *</label><input class="input" type="email" id="email" name="email" maxlength="100" required value="<?= e($v['email']) ?>"></div>
                <div class="field"><label for="telefono">Teléfono</label><input class="input" type="tel" id="telefono" name="telefono" maxlength="20" value="<?= e($v['telefono']) ?>"></div>
                <div class="field"><label for="fecha_nacimiento">Fecha de nacimiento</label><input class="input" type="date" id="fecha_nacimiento" name="fecha_nacimiento" max="<?= e(date('Y-m-d')) ?>" value="<?= e($v['fecha_nacimiento']) ?>"></div>
                <div class="field"><label for="estado">Estado</label><select class="select" id="estado" name="estado"><?= personas_options(['vigente' => 'Vigente', 'inactivo' => 'Inactivo'], $v['estado']) ?></select></div>
            </div>
        </div>
        <div class="card-header sep"><div><h2>Datos escolares</h2></div></div>
        <div class="card-body">
            <div class="form-grid">
                <div class="field"><label for="matricula">Matrícula *</label><input class="input" id="matricula" name="matricula" maxlength="20" pattern="[A-Za-z0-9\-]{3,20}" required value="<?= e($v['matricula']) ?>"></div>
                <div class="field"><label for="grado">Grado</label><select class="select" id="grado" name="grado"><?= personas_options(personas_opciones_grado($alumno['grado']), $v['grado'] ?? PERSONAS_GRADOS[0]) ?></select></div>
                <div class="field full"><label for="grupo_id">Grupo</label><select class="select" id="grupo_id" name="grupo_id"><?= personas_options($grupos, $v['grupo_id'], 'Sin grupo') ?></select></div>
            </div>
        </div>
        <div class="card-header sep"><div><h2>Restablecer contraseña</h2><p>Opcional. Úsalo si el alumno olvidó su contraseña.</p></div></div>
        <div class="card-body"><div class="form-grid"><?= personas_campos_password() ?></div></div>
        <div class="card-footer">
            <a class="btn btn-ghost" href="<?= e(base_url('admin/gestion_alumnos.php')) ?>">Cancelar</a>
            <button type="submit" class="btn btn-primary"><?= icon('check') ?>Guardar cambios</button>
        </div>
    </form>

    <div>
        <section class="card">
            <div class="card-body">
                <div class="personas-perfil mb">
                    <img class="avatar avatar-lg" src="<?= e(avatar_url($alumno['foto'])) ?>" alt="Foto de <?= e($alumno['nombre']) ?>">
                    <div>
                        <h2><?= e($alumno['nombre'] . ' ' . $alumno['apellido']) ?></h2>
                        <p class="muted small"><?= e($alumno['matricula'] ?? 'Sin matrícula') ?></p>
                    </div>
                </div>
                <?= personas_form_foto($alumno, 'alumno') ?>
            </div>
        </section>
        <section class="card">
            <div class="card-header"><h2>Resumen</h2></div>
            <div class="card-body">
                <dl class="dl">
                    <div><dt>Registrado</dt><dd><?= e(fecha($alumno['fecha_registro'])) ?></dd></div>
                    <div><dt>Materias inscritas</dt><dd><?= (int)$resumen['materias'] ?></dd></div>
                    <div><dt>Calificaciones capturadas</dt><dd><?= (int)$resumen['calificaciones'] ?></dd></div>
                </dl>
            </div>
        </section>
    </div>
</div>
<?php layout_end(); ?>
