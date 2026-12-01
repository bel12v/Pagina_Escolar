<?php
require_once __DIR__ . '/_personas.php';
$admin = require_role('admin');

if (is_post()) {
    csrf_verify();
    $id = input_int('id', 0);
    [$ok, $msg] = match (input_str('accion')) {
        'estado'   => personas_cambiar_estado($pdo, $id, $admin['id'], 'docente'),
        'eliminar' => personas_eliminar($pdo, $id, $admin['id'], 'docente'),
        default    => [false, 'Acción no válida.'],
    };
    flash($ok ? 'success' : 'error', $msg);
    redirect('admin/gestion_maestros.php');
}

$maestros = $pdo->query("
    SELECT u.id, u.nombre, u.apellido, u.email, u.telefono, u.foto, u.estado, m.especialidad,
           COUNT(DISTINCT gm.materia_id) AS materias,
           COUNT(DISTINCT gm.grupo_id)   AS grupos,
           COUNT(gm.id)                  AS sesiones
    FROM usuarios u
    LEFT JOIN maestros m ON m.id = u.id
    LEFT JOIN grupo_materias gm ON gm.maestro_id = u.id
    WHERE u.rol = 'docente'
    GROUP BY u.id, u.nombre, u.apellido, u.email, u.telefono, u.foto, u.estado, m.especialidad
    ORDER BY u.apellido, u.nombre
")->fetchAll();

$vigentes = count(array_filter($maestros, static fn($m) => $m['estado'] === 'vigente'));
$sinCarga = count(array_filter($maestros, static fn($m) => (int)$m['sesiones'] === 0));

layout_start('Maestros', 'maestros', [
    'subtitle' => 'Docentes, especialidad y carga asignada',
    'actions'  => '<a class="btn btn-primary" href="' . e(base_url('admin/crear_usuario.php?rol=docente')) . '">' . icon('user-plus') . 'Nuevo docente</a>',
    'styles'   => ['css/personas.css'],
]);
?>
<div class="stats">
    <div class="stat"><div class="stat-icon"><?= icon('teacher') ?></div><div><div class="stat-value"><?= count($maestros) ?></div><div class="stat-label">Docentes registrados</div></div></div>
    <div class="stat"><div class="stat-icon info"><?= icon('user-check') ?></div><div><div class="stat-value"><?= $vigentes ?></div><div class="stat-label">Vigentes</div></div></div>
    <div class="stat"><div class="stat-icon warning"><?= icon('clipboard') ?></div><div><div class="stat-value"><?= $sinCarga ?></div><div class="stat-label">Sin materias asignadas</div></div></div>
</div>

<section class="card">
    <div class="card-header">
        <div><h2>Lista de docentes</h2><p>Para retirar a un docente usa "Desactivar": conserva su historial y sus horarios.</p></div>
        <label class="input-icon"><?= icon('search') ?><input class="input" type="search" placeholder="Buscar nombre, correo o especialidad" data-filter="#tabla-maestros" aria-label="Buscar docentes"></label>
    </div>
    <?php if (!$maestros): ?>
        <div class="empty"><?= icon('teacher') ?><h3>Sin docentes</h3><p>Registra el primer docente con el botón "Nuevo docente".</p></div>
    <?php else: ?>
    <div class="table-wrap">
        <table class="table" id="tabla-maestros">
            <thead><tr><th>Docente</th><th>Especialidad</th><th class="text-center">Materias</th><th class="text-center">Grupos</th><th>Estado</th><th class="text-right">Acciones</th></tr></thead>
            <tbody>
            <?php foreach ($maestros as $m):
                $nombre = $m['nombre'] . ' ' . $m['apellido'];
                $sesiones = (int)$m['sesiones'];
            ?>
                <tr>
                    <td>
                        <div class="person">
                            <img class="avatar avatar-sm" src="<?= e(avatar_url($m['foto'])) ?>" alt="">
                            <div><strong><?= e($nombre) ?></strong><span><?= e($m['email']) ?></span></div>
                        </div>
                    </td>
                    <td><?= $m['especialidad'] ? e($m['especialidad']) : '<span class="muted">Sin especialidad</span>' ?></td>
                    <td class="text-center"><?= (int)$m['materias'] ?></td>
                    <td class="text-center"><?= (int)$m['grupos'] ?></td>
                    <td><?= $m['estado'] === 'vigente' ? badge('Vigente', 'success') : badge('Inactivo', 'danger') ?></td>
                    <td>
                        <div class="actions">
                            <a class="icon-btn" href="<?= e(base_url('admin/editar_maestro.php?id=' . (int)$m['id'])) ?>" title="Editar" aria-label="Editar a <?= e($nombre) ?>"><?= icon('edit') ?></a>
                            <form method="post" data-confirm="<?= e($m['estado'] === 'vigente' ? '¿Desactivar la cuenta de ' . $nombre . '? No podrá iniciar sesión, pero se conservan sus materias y horarios.' : '¿Activar la cuenta de ' . $nombre . '?') ?>">
                                <?= csrf_field() ?><input type="hidden" name="accion" value="estado"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                <button type="submit" class="icon-btn" title="<?= $m['estado'] === 'vigente' ? 'Desactivar' : 'Activar' ?>" aria-label="<?= $m['estado'] === 'vigente' ? 'Desactivar' : 'Activar' ?>"><?= icon($m['estado'] === 'vigente' ? 'power' : 'check-circle') ?></button>
                            </form>
                            <?php if ($sesiones > 0): ?>
                                <span class="icon-btn" title="<?= e('No se puede eliminar: tiene ' . $sesiones . ' clases asignadas. Desactívalo o reasigna sus materias.') ?>" aria-disabled="true"><?= icon('lock') ?></span>
                            <?php else: ?>
                                <form method="post" data-confirm="<?= e('¿Eliminar definitivamente a ' . $nombre . '? Esta acción no se puede deshacer.') ?>">
                                    <?= csrf_field() ?><input type="hidden" name="accion" value="eliminar"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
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
<?php layout_end(); ?>
