<?php
require_once __DIR__ . '/_personas.php';
$admin = require_role('admin');

$id = input_int('id', 0, $_GET) ?? 0;
$st = $pdo->prepare("SELECT u.id, u.nombre, u.apellido, u.email, u.telefono, u.fecha_nacimiento, u.foto, u.estado, u.fecha_registro, m.especialidad
                     FROM usuarios u LEFT JOIN maestros m ON m.id = u.id
                     WHERE u.id = ? AND u.rol = 'docente'");
$st->execute([$id]);
$maestro = $st->fetch();
if (!$maestro) {
    flash('error', 'El docente no existe.');
    redirect('admin/gestion_maestros.php');
}

$v = $maestro;
$errores = [];

if (is_post()) {
    csrf_verify();
    [$d, $errores] = personas_validar_basicos($_POST);
    $especialidad = input_str('especialidad');
    $estado = input_str('estado');
    $password = personas_validar_password($_POST['password'] ?? '', $_POST['password_confirm'] ?? '', false, $errores);

    if (mb_strlen($especialidad) > 100) $errores[] = 'La especialidad no puede pasar de 100 caracteres.';
    if (!in_array($estado, ['vigente', 'inactivo'], true)) $errores[] = 'Selecciona un estado válido.';
    if (!$errores && personas_email_existe($pdo, $d['email'], $id)) $errores[] = 'Ya existe otro usuario con el correo ' . $d['email'] . '.';

    $v = array_merge($v, $d, ['especialidad' => $especialidad, 'estado' => $estado]);

    if (!$errores) {
        try {
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE usuarios SET nombre = ?, apellido = ?, email = ?, telefono = ?, fecha_nacimiento = ?, estado = ? WHERE id = ?')
                ->execute([$d['nombre'], $d['apellido'], $d['email'], $d['telefono'], $d['fecha_nacimiento'], $estado, $id]);
            $pdo->prepare('INSERT INTO maestros (id, especialidad) VALUES (?, ?) ON DUPLICATE KEY UPDATE especialidad = VALUES(especialidad)')
                ->execute([$id, $especialidad !== '' ? $especialidad : null]);
            if ($password !== null) {
                $pdo->prepare('UPDATE usuarios SET password = ?, intentos_fallidos = 0, bloqueado_hasta = NULL WHERE id = ?')
                    ->execute([hash_password($password), $id]);
            }
            $pdo->commit();
            flash('success', 'Se guardaron los datos de ' . $d['nombre'] . ' ' . $d['apellido'] . '.' . ($password !== null ? ' La contraseña se restableció.' : ''));
            redirect('admin/editar_maestro.php?id=' . $id);
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if (!personas_es_duplicado($ex)) throw $ex;
            $errores[] = 'Ya existe otro usuario con ese correo electrónico.';
        }
    }
}

// Carga asignada (una fila de grupo_materias por sesión: se agrupa por grupo y materia)
$st = $pdo->prepare("SELECT g.nombre AS grupo, ma.nombre AS materia, COUNT(*) AS sesiones,
                            GROUP_CONCAT(DISTINCT gm.dia ORDER BY FIELD(gm.dia,'Lunes','Martes','Miércoles','Jueves','Viernes') SEPARATOR ', ') AS dias
                     FROM grupo_materias gm
                     JOIN grupos g ON g.id = gm.grupo_id
                     JOIN materias ma ON ma.id = gm.materia_id
                     WHERE gm.maestro_id = ?
                     GROUP BY g.id, g.nombre, ma.id, ma.nombre
                     ORDER BY g.nombre, ma.nombre");
$st->execute([$id]);
$carga = $st->fetchAll();

layout_start('Editar docente', 'maestros', [
    'subtitle' => $maestro['nombre'] . ' ' . $maestro['apellido'],
    'actions'  => '<a class="btn btn-secondary" href="' . e(base_url('admin/gestion_maestros.php')) . '">' . icon('arrow-left') . 'Volver</a>',
    'styles'   => ['css/personas.css'],
]);
echo personas_errores($errores);
?>
<div class="grid grid-sidebar">
    <div>
        <form method="post" class="card" autocomplete="off">
            <?= csrf_field() ?>
            <div class="card-header"><div><h2>Datos del docente</h2></div></div>
            <div class="card-body">
                <div class="form-grid">
                    <div class="field"><label for="nombre">Nombre *</label><input class="input" id="nombre" name="nombre" maxlength="100" required value="<?= e($v['nombre']) ?>"></div>
                    <div class="field"><label for="apellido">Apellido *</label><input class="input" id="apellido" name="apellido" maxlength="100" required value="<?= e($v['apellido']) ?>"></div>
                    <div class="field"><label for="email">Correo electrónico *</label><input class="input" type="email" id="email" name="email" maxlength="100" required value="<?= e($v['email']) ?>"></div>
                    <div class="field"><label for="telefono">Teléfono</label><input class="input" type="tel" id="telefono" name="telefono" maxlength="20" value="<?= e($v['telefono']) ?>"></div>
                    <div class="field"><label for="fecha_nacimiento">Fecha de nacimiento</label><input class="input" type="date" id="fecha_nacimiento" name="fecha_nacimiento" max="<?= e(date('Y-m-d')) ?>" value="<?= e($v['fecha_nacimiento']) ?>"></div>
                    <div class="field"><label for="estado">Estado</label><select class="select" id="estado" name="estado"><?= personas_options(['vigente' => 'Vigente', 'inactivo' => 'Inactivo'], $v['estado']) ?></select></div>
                    <div class="field full"><label for="especialidad">Especialidad</label><input class="input" id="especialidad" name="especialidad" maxlength="100" value="<?= e($v['especialidad']) ?>" placeholder="Ej. Matemáticas y Física"></div>
                </div>
            </div>
            <div class="card-header sep"><div><h2>Restablecer contraseña</h2><p>Opcional. Úsalo si el docente olvidó su contraseña.</p></div></div>
            <div class="card-body"><div class="form-grid"><?= personas_campos_password() ?></div></div>
            <div class="card-footer">
                <a class="btn btn-ghost" href="<?= e(base_url('admin/gestion_maestros.php')) ?>">Cancelar</a>
                <button type="submit" class="btn btn-primary"><?= icon('check') ?>Guardar cambios</button>
            </div>
        </form>

        <section class="card">
            <div class="card-header">
                <div><h2>Materias asignadas</h2><p>Se administran en "Asignar materias"</p></div>
                <a class="btn btn-secondary btn-sm" href="<?= e(base_url('admin/asignar_materias.php')) ?>"><?= icon('clipboard') ?>Asignar materias</a>
            </div>
            <?php if (!$carga): ?>
                <div class="empty"><?= icon('book') ?><h3>Sin carga</h3><p>Este docente no tiene materias asignadas.</p></div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Grupo</th><th>Materia</th><th>Días</th><th class="text-center">Sesiones</th></tr></thead>
                        <tbody>
                        <?php foreach ($carga as $c): ?>
                            <tr>
                                <td class="nowrap"><?= e($c['grupo']) ?></td>
                                <td><?= e($c['materia']) ?></td>
                                <td><?= e($c['dias'] ?: '—') ?></td>
                                <td class="text-center"><?= (int)$c['sesiones'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </div>

    <section class="card">
        <div class="card-body">
            <div class="personas-perfil mb">
                <img class="avatar avatar-lg" src="<?= e(avatar_url($maestro['foto'])) ?>" alt="Foto de <?= e($maestro['nombre']) ?>">
                <div>
                    <h2><?= e($maestro['nombre'] . ' ' . $maestro['apellido']) ?></h2>
                    <p class="muted small">Registrado el <?= e(fecha($maestro['fecha_registro'])) ?></p>
                </div>
            </div>
            <?= personas_form_foto($maestro, 'maestro') ?>
        </div>
    </section>
</div>
<?php layout_end(); ?>
