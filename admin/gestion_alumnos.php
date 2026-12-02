<?php
require_once __DIR__ . '/_personas.php';
$admin = require_role('admin');

$grupos = personas_grupos($pdo);
$grupoFiltro = $_GET['grupo'] ?? '';
if ($grupoFiltro !== 'sin' && !isset($grupos[(int)$grupoFiltro])) $grupoFiltro = '';
$volverA = 'admin/gestion_alumnos.php' . ($grupoFiltro !== '' ? '?grupo=' . $grupoFiltro : '');

if (is_post()) {
    csrf_verify();
    $id = input_int('id', 0);
    [$ok, $msg] = match (input_str('accion')) {
        'estado'   => personas_cambiar_estado($pdo, $id, $admin['id'], 'alumno'),
        'eliminar' => personas_eliminar($pdo, $id, $admin['id'], 'alumno'),
        default    => [false, 'Acción no válida.'],
    };
    flash($ok ? 'success' : 'error', $msg);
    redirect($volverA);
}

$sql = "SELECT u.id, u.nombre, u.apellido, u.email, u.foto, u.estado, a.matricula, a.grado, a.grupo_id, g.nombre AS grupo
        FROM usuarios u
        LEFT JOIN alumnos a ON a.id = u.id
        LEFT JOIN grupos g ON g.id = a.grupo_id
        WHERE u.rol = 'alumno'";
$params = [];
if ($grupoFiltro === 'sin') {
    $sql .= ' AND a.grupo_id IS NULL';
} elseif ($grupoFiltro !== '') {
    $sql .= ' AND a.grupo_id = ?';
    $params[] = (int)$grupoFiltro;
}
$st = $pdo->prepare($sql . ' ORDER BY u.apellido, u.nombre');
$st->execute($params);
$alumnos = $st->fetchAll();

$stats = $pdo->query("SELECT COUNT(*) total, SUM(u.estado = 'vigente') vigentes, SUM(a.grupo_id IS NULL) sin_grupo
                      FROM usuarios u LEFT JOIN alumnos a ON a.id = u.id WHERE u.rol = 'alumno'")->fetch();

layout_start('Alumnos', 'alumnos', [
    'subtitle' => 'Matrícula, grado y grupo de cada alumno',
    'actions'  => '<a class="btn btn-primary" href="' . e(base_url('admin/crear_usuario.php?rol=alumno')) . '">' . icon('user-plus') . 'Nuevo alumno</a>',
    'styles'   => ['css/personas.css'],
]);
?>
<div class="stats">
    <div class="stat"><div class="stat-icon"><?= icon('student') ?></div><div><div class="stat-value"><?= (int)$stats['total'] ?></div><div class="stat-label">Alumnos registrados</div></div></div>
    <div class="stat"><div class="stat-icon info"><?= icon('user-check') ?></div><div><div class="stat-value"><?= (int)$stats['vigentes'] ?></div><div class="stat-label">Vigentes</div></div></div>
    <div class="stat"><div class="stat-icon warning"><?= icon('layers') ?></div><div><div class="stat-value"><?= (int)$stats['sin_grupo'] ?></div><div class="stat-label">Sin grupo asignado</div></div></div>
</div>

<section class="card">
    <div class="card-header">
        <div><h2>Lista de alumnos</h2><p><?= count($alumnos) ?> en esta vista</p></div>
        <div class="personas-filtros">
            <form method="get" class="personas-filtros">
                <select class="select" id="f-grupo" name="grupo" aria-label="Filtrar por grupo" data-autosubmit>
                    <?= personas_options(['sin' => 'Sin grupo'] + $grupos, $grupoFiltro, 'Todos los grupos') ?>
                </select>
                <noscript><button class="btn btn-secondary btn-sm" type="submit">Filtrar</button></noscript>
            </form>
            <label class="input-icon"><?= icon('search') ?><input class="input" type="search" placeholder="Buscar nombre, correo o matrícula" data-filter="#tabla-alumnos" aria-label="Buscar alumnos"></label>
        </div>
    </div>
    <?php if (!$alumnos): ?>
        <div class="empty"><?= icon('student') ?><h3>Sin alumnos</h3><p>No hay alumnos con este filtro.</p></div>
    <?php else: ?>
    <div class="table-wrap">
        <table class="table" id="tabla-alumnos">
            <thead><tr><th>Alumno</th><th>Matrícula</th><th>Grado</th><th>Grupo</th><th>Estado</th><th class="text-right">Acciones</th></tr></thead>
            <tbody>
            <?php foreach ($alumnos as $a): $nombre = $a['nombre'] . ' ' . $a['apellido']; ?>
                <tr>
                    <td>
                        <div class="person">
                            <img class="avatar avatar-sm" src="<?= e(avatar_url($a['foto'])) ?>" alt="">
                            <div><strong><?= e($nombre) ?></strong><span><?= e($a['email']) ?></span></div>
                        </div>
                    </td>
                    <td class="nowrap"><?= $a['matricula'] !== null ? e($a['matricula']) : badge('Sin ficha', 'warning') ?></td>
                    <td class="nowrap"><?= e($a['grado'] ?: '—') ?></td>
                    <td class="nowrap"><?= $a['grupo'] !== null ? e($a['grupo']) : '<span class="muted">Sin grupo</span>' ?></td>
                    <td><?= $a['estado'] === 'vigente' ? badge('Vigente', 'success') : badge('Inactivo', 'danger') ?></td>
                    <td>
                        <div class="actions">
                            <a class="icon-btn" href="<?= e(base_url('admin/editar_alumno.php?id=' . (int)$a['id'])) ?>" title="Editar" aria-label="Editar a <?= e($nombre) ?>"><?= icon('edit') ?></a>
                            <form method="post" data-confirm="<?= e(($a['estado'] === 'vigente' ? '¿Desactivar la cuenta de ' : '¿Activar la cuenta de ') . $nombre . '?') ?>">
                                <?= csrf_field() ?><input type="hidden" name="accion" value="estado"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                                <button type="submit" class="icon-btn" title="<?= $a['estado'] === 'vigente' ? 'Desactivar' : 'Activar' ?>" aria-label="<?= $a['estado'] === 'vigente' ? 'Desactivar' : 'Activar' ?>"><?= icon($a['estado'] === 'vigente' ? 'power' : 'check-circle') ?></button>
                            </form>
                            <form method="post" data-confirm="<?= e('¿Eliminar definitivamente a ' . $nombre . '? Se borrarán también sus calificaciones, inscripciones a materias y reinscripciones. Si solo dejará de asistir, mejor desactívalo. Esta acción no se puede deshacer.') ?>">
                                <?= csrf_field() ?><input type="hidden" name="accion" value="eliminar"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                                <button type="submit" class="icon-btn danger" title="Eliminar" aria-label="Eliminar a <?= e($nombre) ?>"><?= icon('trash') ?></button>
                            </form>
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
