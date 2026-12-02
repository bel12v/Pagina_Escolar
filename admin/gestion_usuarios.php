<?php
require_once __DIR__ . '/_personas.php';
$admin = require_role('admin');

$rolFiltro = $_GET['rol'] ?? '';
if (!array_key_exists($rolFiltro, ROLES)) $rolFiltro = '';
$volverA = 'admin/gestion_usuarios.php' . ($rolFiltro !== '' ? '?rol=' . $rolFiltro : '');

// ---------- Acciones (POST + CSRF) ----------
if (is_post()) {
    csrf_verify();
    $accion = input_str('accion');
    $id = input_int('id', 0);

    if ($accion === 'estado') {
        [$ok, $msg] = personas_cambiar_estado($pdo, $id, $admin['id']);
        flash($ok ? 'success' : 'error', $msg);
    } elseif ($accion === 'eliminar') {
        [$ok, $msg] = personas_eliminar($pdo, $id, $admin['id']);
        flash($ok ? 'success' : 'error', $msg);
    } elseif ($accion === 'actualizar') {
        $u = personas_buscar($pdo, $id);
        if (!$u) {
            flash('error', 'El usuario no existe.');
            redirect($volverA);
        }
        [$d, $errores] = personas_validar_basicos($_POST);
        $rol = input_str('rol');
        $estado = input_str('estado');
        if (!array_key_exists($rol, ROLES)) $errores[] = 'Selecciona un rol válido.';
        if (!in_array($estado, ['vigente', 'inactivo'], true)) $errores[] = 'Selecciona un estado válido.';
        $password = personas_validar_password($_POST['password'] ?? '', $_POST['password_confirm'] ?? '', false, $errores);
        if (!$errores && personas_email_existe($pdo, $d['email'], $id)) $errores[] = 'Ya existe otro usuario con el correo ' . $d['email'] . '.';
        if (!$errores && ($error = personas_validar_cambio($pdo, $u, $rol, $estado, $admin['id']))) $errores[] = $error;

        if ($errores) {
            flash('error', 'No se guardaron los cambios de ' . $u['nombre'] . ' ' . $u['apellido'] . ': ' . implode(' ', $errores));
            redirect($volverA);
        }
        try {
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE usuarios SET nombre = ?, apellido = ?, email = ?, telefono = ?, fecha_nacimiento = ?, rol = ?, estado = ? WHERE id = ?')
                ->execute([$d['nombre'], $d['apellido'], $d['email'], $d['telefono'], $d['fecha_nacimiento'], $rol, $estado, $id]);
            if ($password !== null) {
                $pdo->prepare('UPDATE usuarios SET password = ?, intentos_fallidos = 0, bloqueado_hasta = NULL WHERE id = ?')
                    ->execute([hash_password($password), $id]);
            }
            personas_sincronizar_rol($pdo, $id, $rol);
            $pdo->commit();
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if (!personas_es_duplicado($ex)) throw $ex;
            flash('error', 'Ya existe otro usuario con ese correo electrónico.');
            redirect($volverA);
        }
        if ($id === $admin['id']) {
            $_SESSION['nombre'] = $d['nombre'];
            $_SESSION['apellido'] = $d['apellido'];
            $_SESSION['email'] = $d['email'];
        }
        $extra = $u['rol'] !== $rol ? ' Rol cambiado a ' . ROLES[$rol] . '.' : '';
        $extra .= $password !== null ? ' Contraseña restablecida.' : '';
        flash('success', 'Se actualizó a ' . $d['nombre'] . ' ' . $d['apellido'] . '.' . $extra);
    } else {
        flash('error', 'Acción no válida.');
    }
    redirect($volverA);
}

// ---------- Datos ----------
$sql = 'SELECT id, nombre, apellido, email, telefono, fecha_nacimiento, foto, rol, estado, fecha_registro FROM usuarios';
$params = [];
if ($rolFiltro !== '') {
    $sql .= ' WHERE rol = ?';
    $params[] = $rolFiltro;
}
$st = $pdo->prepare($sql . ' ORDER BY nombre, apellido');
$st->execute($params);
$usuarios = $st->fetchAll();

$conteo = $pdo->query("SELECT rol, COUNT(*) total, SUM(estado = 'vigente') vigentes FROM usuarios GROUP BY rol")->fetchAll(PDO::FETCH_UNIQUE);
$total = array_sum(array_column($conteo, 'total'));
$rolBadge = ['admin' => 'brand', 'docente' => 'info', 'alumno' => 'neutral'];
$jsonFlags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE;

layout_start('Usuarios', 'usuarios', [
    'subtitle' => 'Cuentas de acceso de administradores, docentes y alumnos',
    'actions'  => '<a class="btn btn-primary" href="' . e(base_url('admin/crear_usuario.php' . ($rolFiltro ? '?rol=' . $rolFiltro : ''))) . '">' . icon('user-plus') . 'Nuevo usuario</a>',
    'styles'   => ['css/personas.css'],
]);
?>
<div class="stats">
    <div class="stat"><div class="stat-icon"><?= icon('users') ?></div><div><div class="stat-value"><?= (int)$total ?></div><div class="stat-label">Usuarios registrados</div></div></div>
    <div class="stat"><div class="stat-icon"><?= icon('lock') ?></div><div><div class="stat-value"><?= (int)($conteo['admin']['vigentes'] ?? 0) ?></div><div class="stat-label">Administradores vigentes</div></div></div>
    <div class="stat"><div class="stat-icon info"><?= icon('teacher') ?></div><div><div class="stat-value"><?= (int)($conteo['docente']['vigentes'] ?? 0) ?></div><div class="stat-label">Docentes vigentes</div></div></div>
    <div class="stat"><div class="stat-icon warning"><?= icon('student') ?></div><div><div class="stat-value"><?= (int)($conteo['alumno']['vigentes'] ?? 0) ?></div><div class="stat-label">Alumnos vigentes</div></div></div>
</div>

<section class="card">
    <div class="card-header">
        <nav class="tabs personas-tabs" aria-label="Filtrar por rol">
            <a class="tab<?= $rolFiltro === '' ? ' active' : '' ?>" href="<?= e(base_url('admin/gestion_usuarios.php')) ?>">Todos</a>
            <?php foreach (ROLES as $clave => $texto): ?>
                <a class="tab<?= $rolFiltro === $clave ? ' active' : '' ?>" href="<?= e(base_url('admin/gestion_usuarios.php?rol=' . $clave)) ?>"><?= e($texto) ?> (<?= (int)($conteo[$clave]['total'] ?? 0) ?>)</a>
            <?php endforeach; ?>
        </nav>
        <div class="toolbar">
            <label class="input-icon"><?= icon('search') ?><input class="input" type="search" placeholder="Buscar por nombre o correo" data-filter="#tabla-usuarios" aria-label="Buscar usuarios"></label>
        </div>
    </div>
    <?php if (!$usuarios): ?>
        <div class="empty"><?= icon('users') ?><h3>Sin usuarios</h3><p>No hay usuarios con este filtro.</p></div>
    <?php else: ?>
    <div class="table-wrap">
        <table class="table" id="tabla-usuarios">
            <thead><tr><th>Usuario</th><th>Rol</th><th>Teléfono</th><th>Estado</th><th>Registro</th><th class="text-right">Acciones</th></tr></thead>
            <tbody>
            <?php foreach ($usuarios as $u):
                $soyYo = (int)$u['id'] === $admin['id'];
                $nombre = $u['nombre'] . ' ' . $u['apellido'];
                $datos = [
                    'id' => (int)$u['id'], 'nombre' => $u['nombre'], 'apellido' => $u['apellido'], 'email' => $u['email'],
                    'telefono' => (string)$u['telefono'], 'fecha_nacimiento' => (string)$u['fecha_nacimiento'],
                    'rol' => $u['rol'], 'estado' => $u['estado'], 'yo' => $soyYo, 'foto' => avatar_url($u['foto']),
                ];
            ?>
                <tr>
                    <td>
                        <div class="person">
                            <img class="avatar avatar-sm" src="<?= e(avatar_url($u['foto'])) ?>" alt="">
                            <div><strong><?= e($nombre) ?><?= $soyYo ? ' ' . badge('Tú', 'brand') : '' ?></strong><span><?= e($u['email']) ?></span></div>
                        </div>
                    </td>
                    <td><?= badge(ROLES[$u['rol']] ?? $u['rol'], $rolBadge[$u['rol']] ?? 'neutral') ?></td>
                    <td class="nowrap"><?= e($u['telefono'] ?: '—') ?></td>
                    <td><?= $u['estado'] === 'vigente' ? badge('Vigente', 'success') : badge('Inactivo', 'danger') ?></td>
                    <td class="nowrap"><?= e(fecha($u['fecha_registro'])) ?></td>
                    <td>
                        <div class="actions">
                            <?php if ($u['rol'] === 'alumno'): ?>
                                <a class="icon-btn" href="<?= e(base_url('admin/editar_alumno.php?id=' . (int)$u['id'])) ?>" title="Ficha del alumno" aria-label="Ficha del alumno"><?= icon('student') ?></a>
                            <?php elseif ($u['rol'] === 'docente'): ?>
                                <a class="icon-btn" href="<?= e(base_url('admin/editar_maestro.php?id=' . (int)$u['id'])) ?>" title="Ficha del docente" aria-label="Ficha del docente"><?= icon('teacher') ?></a>
                            <?php endif; ?>
                            <button type="button" class="icon-btn" data-editar="<?= e(json_encode($datos, $jsonFlags)) ?>" title="Editar" aria-label="Editar a <?= e($nombre) ?>"><?= icon('edit') ?></button>
                            <button type="button" class="icon-btn" data-foto="<?= e(json_encode($datos, $jsonFlags)) ?>" title="Cambiar foto" aria-label="Cambiar foto de <?= e($nombre) ?>"><?= icon('camera') ?></button>
                            <?php if (!$soyYo): ?>
                                <form method="post" data-confirm="<?= e(($u['estado'] === 'vigente' ? '¿Desactivar la cuenta de ' : '¿Activar la cuenta de ') . $nombre . '?') ?>">
                                    <?= csrf_field() ?><input type="hidden" name="accion" value="estado"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                    <button type="submit" class="icon-btn" title="<?= $u['estado'] === 'vigente' ? 'Desactivar' : 'Activar' ?>" aria-label="<?= $u['estado'] === 'vigente' ? 'Desactivar' : 'Activar' ?>"><?= icon($u['estado'] === 'vigente' ? 'power' : 'check-circle') ?></button>
                                </form>
                                <form method="post" data-confirm="<?= e('¿Eliminar definitivamente a ' . $nombre . '?' . ($u['rol'] === 'alumno' ? ' Se borrarán también sus calificaciones, inscripciones y reinscripciones.' : '') . ' Esta acción no se puede deshacer.') ?>">
                                    <?= csrf_field() ?><input type="hidden" name="accion" value="eliminar"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                    <button type="submit" class="icon-btn danger" title="Eliminar" aria-label="Eliminar a <?= e($nombre) ?>"><?= icon('trash') ?></button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<dialog class="modal" id="dlg-editar" aria-labelledby="dlg-editar-titulo">
    <form method="post" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="accion" value="actualizar">
        <input type="hidden" name="id">
        <div class="modal-header"><h2 id="dlg-editar-titulo">Editar usuario</h2><button type="button" class="icon-btn" data-close aria-label="Cerrar"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <div class="form-grid">
                <div class="field"><label for="e-nombre">Nombre *</label><input class="input" id="e-nombre" name="nombre" maxlength="100" required></div>
                <div class="field"><label for="e-apellido">Apellido *</label><input class="input" id="e-apellido" name="apellido" maxlength="100" required></div>
                <div class="field full"><label for="e-email">Correo electrónico *</label><input class="input" type="email" id="e-email" name="email" maxlength="100" required></div>
                <div class="field"><label for="e-telefono">Teléfono</label><input class="input" type="tel" id="e-telefono" name="telefono" maxlength="20"></div>
                <div class="field"><label for="e-fecha">Fecha de nacimiento</label><input class="input" type="date" id="e-fecha" name="fecha_nacimiento" max="<?= e(date('Y-m-d')) ?>"></div>
                <div class="field"><label for="e-rol">Rol</label><select class="select" id="e-rol" name="rol"><?= personas_options(ROLES, null) ?></select></div>
                <div class="field"><label for="e-estado">Estado</label><select class="select" id="e-estado" name="estado"><option value="vigente">Vigente</option><option value="inactivo">Inactivo</option></select></div>
                <p class="hint full small muted" id="e-aviso-yo" hidden>No puedes cambiar tu propio rol ni desactivar tu cuenta.</p>
                <p class="hint full small muted">Si cambias el rol a Alumno o Docente se crea su ficha automáticamente (matrícula o especialidad); complétala después en su página.</p>
                <?= personas_campos_password() ?>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-ghost" data-close>Cancelar</button>
            <button type="submit" class="btn btn-primary"><?= icon('check') ?>Guardar cambios</button>
        </div>
    </form>
</dialog>

<dialog class="modal" id="dlg-foto" aria-labelledby="dlg-foto-titulo">
    <form method="post" action="<?= e(base_url('admin/subir_foto.php')) ?>" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="id">
        <input type="hidden" name="volver" value="usuarios">
        <div class="modal-header"><h2 id="dlg-foto-titulo">Cambiar foto</h2><button type="button" class="icon-btn" data-close aria-label="Cerrar"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <div class="personas-perfil mb">
                <img class="avatar avatar-lg" id="f-img" src="<?= e(avatar_url(null)) ?>" alt="Foto actual">
                <div><strong id="f-nombre"></strong><p class="small muted">Foto actual</p></div>
            </div>
            <div class="field">
                <label for="f-archivo">Nueva foto</label>
                <input class="input" type="file" id="f-archivo" name="foto" accept="image/jpeg,image/png,image/webp" required>
                <span class="hint">JPG, PNG o WebP de hasta 2 MB.</span>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-ghost" data-close>Cancelar</button>
            <button type="submit" class="btn btn-primary"><?= icon('upload') ?>Subir foto</button>
        </div>
    </form>
</dialog>

<script>
document.addEventListener('click', function (ev) {
    var btn = ev.target.closest('[data-editar], [data-foto]');
    if (!btn) return;
    var editar = btn.hasAttribute('data-editar');
    var u = JSON.parse(btn.getAttribute(editar ? 'data-editar' : 'data-foto'));
    var dlg = document.getElementById(editar ? 'dlg-editar' : 'dlg-foto');
    var f = dlg.querySelector('form');
    f.reset();
    f.querySelectorAll('input[data-fijo]').forEach(function (h) { h.remove(); });
    f.elements.id.value = u.id;
    if (editar) {
        ['nombre', 'apellido', 'email', 'telefono', 'fecha_nacimiento', 'rol', 'estado'].forEach(function (k) { f.elements[k].value = u[k] || ''; });
        f.elements.rol.disabled = f.elements.estado.disabled = !!u.yo;
        document.getElementById('e-aviso-yo').hidden = !u.yo;
        if (u.yo) {
            // Los campos deshabilitados no se envían: se mandan ocultos con el valor actual
            ['rol', 'estado'].forEach(function (k) {
                var h = document.createElement('input');
                h.type = 'hidden'; h.name = k; h.value = u[k]; h.setAttribute('data-fijo', k); f.appendChild(h);
            });
        }
        document.getElementById('dlg-editar-titulo').textContent = 'Editar a ' + u.nombre + ' ' + u.apellido;
    } else {
        document.getElementById('f-img').src = u.foto;
        document.getElementById('f-nombre').textContent = u.nombre + ' ' + u.apellido;
    }
    dlg.showModal();
});
</script>
<?php layout_end(); ?>
