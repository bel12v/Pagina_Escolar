<?php
require_once __DIR__ . '/../includes/layout.php';
require_role('admin');

$conteos = $pdo->query("
    SELECT
        (SELECT COUNT(*) FROM usuarios WHERE rol = 'alumno'  AND estado = 'vigente') AS alumnos,
        (SELECT COUNT(*) FROM usuarios WHERE rol = 'docente' AND estado = 'vigente') AS docentes,
        (SELECT COUNT(*) FROM grupos)                                              AS grupos,
        (SELECT COUNT(*) FROM materias WHERE estado = 1)                           AS materias,
        (SELECT COUNT(*) FROM reinscripciones WHERE estado = 'pendiente')          AS pagos_pendientes
")->fetch();

$periodo = $pdo->query("
    SELECT * FROM periodos_inscripcion
    WHERE activo = 1 AND NOW() BETWEEN fecha_inicio AND fecha_fin
    ORDER BY fecha_inicio DESC LIMIT 1
")->fetch();

$recientes = $pdo->query("
    SELECT r.id, r.folio, r.estado, r.monto, r.fecha_solicitud, u.nombre, u.apellido, u.foto
    FROM reinscripciones r
    JOIN usuarios u ON u.id = r.alumno_id
    ORDER BY r.fecha_solicitud DESC
    LIMIT 5
")->fetchAll();

$estadoBadge = ['pagado' => 'success', 'pendiente' => 'warning', 'cancelado' => 'danger'];

layout_start('Inicio', 'inicio', [
    'subtitle' => 'Resumen general del plantel',
    'actions'  => '<a class="btn btn-primary" href="' . e(base_url('admin/crear_usuario.php')) . '">' . icon('user-plus') . 'Nuevo usuario</a>',
]);
?>
<div class="stats">
    <div class="stat"><div class="stat-icon"><?= icon('student') ?></div><div><div class="stat-value"><?= (int)$conteos['alumnos'] ?></div><div class="stat-label">Alumnos activos</div></div></div>
    <div class="stat"><div class="stat-icon info"><?= icon('teacher') ?></div><div><div class="stat-value"><?= (int)$conteos['docentes'] ?></div><div class="stat-label">Docentes activos</div></div></div>
    <div class="stat"><div class="stat-icon"><?= icon('layers') ?></div><div><div class="stat-value"><?= (int)$conteos['grupos'] ?></div><div class="stat-label">Grupos</div></div></div>
    <div class="stat"><div class="stat-icon"><?= icon('book') ?></div><div><div class="stat-value"><?= (int)$conteos['materias'] ?></div><div class="stat-label">Materias activas</div></div></div>
    <div class="stat"><div class="stat-icon warning"><?= icon('wallet') ?></div><div><div class="stat-value"><?= (int)$conteos['pagos_pendientes'] ?></div><div class="stat-label">Pagos pendientes</div></div></div>
</div>

<div class="grid grid-sidebar">
    <section class="card">
        <div class="card-header">
            <div><h2>Reinscripciones recientes</h2><p>Últimas solicitudes de los alumnos</p></div>
            <a class="btn btn-secondary btn-sm" href="<?= e(base_url('admin/reinscripciones.php')) ?>">Ver todas</a>
        </div>
        <?php if (!$recientes): ?>
            <div class="empty"><?= icon('receipt') ?><h3>Sin solicitudes</h3><p>Aún no hay reinscripciones registradas.</p></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Alumno</th><th>Folio</th><th>Fecha</th><th class="text-right">Monto</th><th>Estado</th></tr></thead>
                    <tbody>
                    <?php foreach ($recientes as $r): ?>
                        <tr>
                            <td><div class="person"><img class="avatar avatar-sm" src="<?= e(avatar_url($r['foto'])) ?>" alt=""><strong><?= e($r['nombre'] . ' ' . $r['apellido']) ?></strong></div></td>
                            <td class="nowrap"><?= e($r['folio']) ?></td>
                            <td class="nowrap"><?= e(fecha($r['fecha_solicitud'])) ?></td>
                            <td class="text-right"><?= e(dinero($r['monto'])) ?></td>
                            <td><?= badge(ucfirst($r['estado']), $estadoBadge[$r['estado']] ?? 'neutral') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <div>
        <section class="card">
            <div class="card-header"><h2>Periodo de reinscripción</h2></div>
            <div class="card-body">
                <?php if ($periodo): ?>
                    <p><strong><?= e($periodo['nombre']) ?></strong> <?= badge('Abierto', 'success') ?></p>
                    <dl class="dl">
                        <div><dt>Del</dt><dd><?= e(fecha($periodo['fecha_inicio'])) ?></dd></div>
                        <div><dt>Al</dt><dd><?= e(fecha($periodo['fecha_fin'])) ?></dd></div>
                        <div><dt>Cuota</dt><dd><?= e(dinero($periodo['monto'])) ?></dd></div>
                    </dl>
                <?php else: ?>
                    <p class="muted">No hay un periodo abierto. Los alumnos no pueden reinscribirse.</p>
                    <a class="btn btn-secondary btn-sm" href="<?= e(base_url('admin/reinscripciones.php')) ?>"><?= icon('plus') ?>Abrir periodo</a>
                <?php endif; ?>
            </div>
        </section>

        <section class="card">
            <div class="card-header"><h2>Accesos rápidos</h2></div>
            <div class="card-body" style="display:grid;gap:8px">
                <a class="btn btn-secondary" href="<?= e(base_url('admin/inscribir_alumnos.php')) ?>"><?= icon('user-check') ?>Inscribir alumnos</a>
                <a class="btn btn-secondary" href="<?= e(base_url('admin/asignar_materias.php')) ?>"><?= icon('clipboard') ?>Asignar materias a grupos</a>
                <a class="btn btn-secondary" href="<?= e(base_url('admin/reportes.php')) ?>"><?= icon('chart') ?>Reportes</a>
            </div>
        </section>
    </div>
</div>
<?php layout_end(); ?>
