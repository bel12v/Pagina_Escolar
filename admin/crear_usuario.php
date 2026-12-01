<?php
require_once __DIR__ . '/_personas.php';
$admin = require_role('admin');

$grupos = personas_grupos($pdo);
$rolInicial = $_GET['rol'] ?? 'alumno';
$v = [
    'nombre' => '', 'apellido' => '', 'email' => '', 'telefono' => '', 'fecha_nacimiento' => '',
    'rol' => array_key_exists($rolInicial, ROLES) ? $rolInicial : 'alumno',
    'matricula' => '', 'grado' => PERSONAS_GRADOS[0], 'grupo_id' => '', 'especialidad' => '',
];
$errores = [];

if (is_post()) {
    csrf_verify();
    [$d, $errores] = personas_validar_basicos($_POST);
    $rol = input_str('rol');
    $matricula = strtoupper(input_str('matricula'));
    $grado = input_str('grado');
    $grupoId = input_int('grupo_id');
    $especialidad = input_str('especialidad');
    $password = personas_validar_password($_POST['password'] ?? '', $_POST['password_confirm'] ?? '', true, $errores);

    $v = array_merge($v, $d, [
        'telefono' => (string)$d['telefono'], 'fecha_nacimiento' => (string)$d['fecha_nacimiento'],
        'rol' => $rol, 'matricula' => $matricula, 'grado' => $grado, 'grupo_id' => $grupoId, 'especialidad' => $especialidad,
    ]);

    if (!array_key_exists($rol, ROLES)) $errores[] = 'Selecciona un rol válido.';
    if (!$errores && personas_email_existe($pdo, $d['email'])) $errores[] = 'Ya existe un usuario con el correo ' . $d['email'] . '.';
    if ($rol === 'alumno') {
        if ($matricula !== '' && !personas_matricula_valida($matricula)) $errores[] = 'La matrícula solo puede tener letras, números y guiones (3 a 20 caracteres).';
        elseif ($matricula !== '' && personas_matricula_existe($pdo, $matricula)) $errores[] = "La matrícula $matricula ya está asignada a otro alumno.";
        if (!in_array($grado, PERSONAS_GRADOS, true)) $errores[] = 'Selecciona un grado válido.';
        if ($grupoId !== null && !isset($grupos[$grupoId])) $errores[] = 'El grupo seleccionado no existe.';
    }
    if ($rol === 'docente' && mb_strlen($especialidad) > 100) $errores[] = 'La especialidad no puede pasar de 100 caracteres.';

    if (!$errores) {
        try {
            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO usuarios (nombre, apellido, fecha_nacimiento, email, password, telefono, rol, estado, foto)
                           VALUES (?, ?, ?, ?, ?, ?, ?, 'vigente', 'default.jpg')")
                ->execute([$d['nombre'], $d['apellido'], $d['fecha_nacimiento'], $d['email'], hash_password($password), $d['telefono'], $rol]);
            $nuevoId = (int)$pdo->lastInsertId();

            if ($rol === 'alumno') {
                $pdo->prepare('INSERT INTO alumnos (id, matricula, grado, grupo_id) VALUES (?, ?, ?, ?)')
                    ->execute([$nuevoId, $matricula !== '' ? $matricula : personas_generar_matricula($pdo, $nuevoId), $grado, $grupoId]);
            } elseif ($rol === 'docente') {
                $pdo->prepare('INSERT INTO maestros (id, especialidad) VALUES (?, ?)')
                    ->execute([$nuevoId, $especialidad !== '' ? $especialidad : null]);
            }
            $pdo->commit();

            $nombre = $d['nombre'] . ' ' . $d['apellido'];
            if ($rol === 'alumno') {
                $m = $pdo->prepare('SELECT matricula FROM alumnos WHERE id = ?');
                $m->execute([$nuevoId]);
                flash('success', "Se creó el alumno $nombre con matrícula " . $m->fetchColumn() . '.');
                redirect('admin/gestion_alumnos.php');
            }
            flash('success', 'Se creó el usuario ' . $nombre . ' (' . ROLES[$rol] . ').');
            redirect($rol === 'docente' ? 'admin/gestion_maestros.php' : 'admin/gestion_usuarios.php');
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if (!personas_es_duplicado($ex)) throw $ex;
            $errores[] = str_contains($ex->getMessage(), 'matricula')
                ? 'La matrícula ya está asignada a otro alumno.'
                : 'Ya existe un usuario con ese correo electrónico.';
        }
    }
}

$volver = match ($v['rol']) { 'alumno' => 'admin/gestion_alumnos.php', 'docente' => 'admin/gestion_maestros.php', default => 'admin/gestion_usuarios.php' };

layout_start('Nuevo usuario', match ($v['rol']) { 'alumno' => 'alumnos', 'docente' => 'maestros', default => 'usuarios' }, [
    'subtitle' => 'Registra un administrador, docente o alumno',
    'actions'  => '<a class="btn btn-secondary" href="' . e(base_url($volver)) . '">' . icon('arrow-left') . 'Volver</a>',
    'styles'   => ['css/personas.css'],
]);
echo personas_errores($errores);
?>
<form method="post" class="card" id="form-usuario" autocomplete="off">
    <?= csrf_field() ?>
    <div class="card-header"><div><h2>Datos generales</h2><p>Todos los campos con * son obligatorios</p></div></div>
    <div class="card-body">
        <div class="form-grid">
            <div class="field">
                <label for="rol">Rol *</label>
                <select class="select" id="rol" name="rol" required>
                    <?= personas_options(ROLES, $v['rol']) ?>
                </select>
            </div>
            <div class="field"></div>
            <div class="field">
                <label for="nombre">Nombre *</label>
                <input class="input" id="nombre" name="nombre" maxlength="100" required value="<?= e($v['nombre']) ?>">
            </div>
            <div class="field">
                <label for="apellido">Apellido *</label>
                <input class="input" id="apellido" name="apellido" maxlength="100" required value="<?= e($v['apellido']) ?>">
            </div>
            <div class="field">
                <label for="email">Correo electrónico *</label>
                <input class="input" type="email" id="email" name="email" maxlength="100" required value="<?= e($v['email']) ?>">
                <span class="hint">Con este correo iniciará sesión.</span>
            </div>
            <div class="field">
                <label for="telefono">Teléfono</label>
                <input class="input" type="tel" id="telefono" name="telefono" maxlength="20" value="<?= e($v['telefono']) ?>">
            </div>
            <div class="field">
                <label for="fecha_nacimiento">Fecha de nacimiento</label>
                <input class="input" type="date" id="fecha_nacimiento" name="fecha_nacimiento" max="<?= e(date('Y-m-d')) ?>" value="<?= e($v['fecha_nacimiento']) ?>">
            </div>
        </div>
    </div>

    <div data-rol-seccion="alumno" class="personas-seccion">
        <div class="card-header"><div><h2>Datos del alumno</h2></div></div>
        <div class="card-body">
            <div class="form-grid">
                <div class="field">
                    <label for="matricula">Matrícula</label>
                    <input class="input" id="matricula" name="matricula" maxlength="20" pattern="[A-Za-z0-9\-]{3,20}" value="<?= e($v['matricula']) ?>" placeholder="Automática">
                    <span class="hint">Déjala en blanco para generarla (COB<?= e(date('Y')) ?> + número).</span>
                </div>
                <div class="field">
                    <label for="grado">Grado</label>
                    <select class="select" id="grado" name="grado"><?= personas_options(personas_opciones_grado(null), $v['grado']) ?></select>
                </div>
                <div class="field">
                    <label for="grupo_id">Grupo</label>
                    <select class="select" id="grupo_id" name="grupo_id"><?= personas_options($grupos, $v['grupo_id'], 'Sin grupo') ?></select>
                </div>
            </div>
        </div>
    </div>

    <div data-rol-seccion="docente" class="personas-seccion">
        <div class="card-header"><div><h2>Datos del docente</h2></div></div>
        <div class="card-body">
            <div class="form-grid">
                <div class="field full">
                    <label for="especialidad">Especialidad</label>
                    <input class="input" id="especialidad" name="especialidad" maxlength="100" value="<?= e($v['especialidad']) ?>" placeholder="Ej. Matemáticas y Física">
                </div>
            </div>
        </div>
    </div>

    <div class="card-header sep"><div><h2>Acceso</h2></div></div>
    <div class="card-body">
        <div class="form-grid">
            <div class="field">
                <label for="password">Contraseña *</label>
                <input class="input" type="password" id="password" name="password" minlength="<?= PERSONAS_MIN_PASSWORD ?>" maxlength="72" required autocomplete="new-password">
                <span class="hint">Mínimo <?= PERSONAS_MIN_PASSWORD ?> caracteres.</span>
            </div>
            <div class="field">
                <label for="password_confirm">Confirmar contraseña *</label>
                <input class="input" type="password" id="password_confirm" name="password_confirm" minlength="<?= PERSONAS_MIN_PASSWORD ?>" maxlength="72" required autocomplete="new-password">
            </div>
        </div>
    </div>
    <div class="card-footer">
        <a class="btn btn-ghost" href="<?= e(base_url($volver)) ?>">Cancelar</a>
        <button type="submit" class="btn btn-primary"><?= icon('user-plus') ?>Crear usuario</button>
    </div>
</form>
<script>
(function () {
    var rol = document.getElementById('rol');
    function actualizar() {
        document.querySelectorAll('[data-rol-seccion]').forEach(function (s) {
            var activo = s.getAttribute('data-rol-seccion') === rol.value;
            s.hidden = !activo;
            s.querySelectorAll('input, select').forEach(function (el) { el.disabled = !activo; });
        });
    }
    rol.addEventListener('change', actualizar);
    actualizar();
})();
</script>
<?php layout_end(); ?>
