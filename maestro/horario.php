<?php
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/_docente.php';
$user = require_role('docente');

// Una fila por sesión distinta (grupo_materias ya trae una fila por día; DISTINCT evita repetidos exactos).
$st = $pdo->prepare("
    SELECT DISTINCT gm.dia, gm.hora_inicio, gm.hora_fin, gm.salon, gm.materia_id, gm.grupo_id,
           m.nombre AS materia, m.clave, g.nombre AS grupo
    FROM grupo_materias gm
    JOIN materias m ON m.id = gm.materia_id
    JOIN grupos g   ON g.id = gm.grupo_id
    WHERE gm.maestro_id = ?
    ORDER BY FIELD(gm.dia, 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'), gm.hora_inicio, m.nombre
");
$st->execute([$user['id']]);
$porDia = array_fill_keys(DIAS_SEMANA, []);
$sinDia = [];
foreach ($st->fetchAll() as $s) {
    if ($s['dia'] && isset($porDia[$s['dia']])) {
        $porDia[$s['dia']][] = $s;
    } else {
        $sinDia[] = $s;
    }
}
$clases = docente_clases($pdo, $user['id']);
$hoy = dia_hoy();

layout_start('Horario y materias', 'horario', [
    'subtitle' => 'Tu horario semanal y las clases que impartes',
    'actions'  => '<button type="button" class="btn btn-secondary" data-print>' . icon('printer') . 'Imprimir</button>',
]);
?>
<section class="card">
    <div class="card-header"><div><h2>Horario semanal</h2><p>Sesiones de lunes a viernes</p></div></div>
    <?php if (!$clases): ?>
        <div class="empty"><?= icon('calendar') ?><h3>Sin materias asignadas</h3><p>Contacta al administrador para que te asigne clases.</p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Día</th><th>Horario</th><th>Materia</th><th>Grupo</th><th>Salón</th></tr></thead>
                <tbody>
                <?php foreach ($porDia as $dia => $sesiones): ?>
                    <?php if (!$sesiones): ?>
                        <tr><td><strong><?= e($dia) ?></strong></td><td colspan="4" class="muted">Sin clases</td></tr>
                        <?php continue; endif; ?>
                    <?php foreach ($sesiones as $i => $s): ?>
                        <tr>
                            <?php if ($i === 0): ?>
                                <td rowspan="<?= count($sesiones) ?>" class="nowrap"><strong><?= e($dia) ?></strong><?= $dia === $hoy ? ' ' . badge('Hoy', 'brand') : '' ?></td>
                            <?php endif; ?>
                            <td class="nowrap"><?= e(hora($s['hora_inicio'])) ?> – <?= e(hora($s['hora_fin'])) ?></td>
                            <td><?= e($s['materia']) ?><?php if ($s['clave']): ?> <span class="muted small"><?= e($s['clave']) ?></span><?php endif; ?></td>
                            <td class="nowrap"><?= e($s['grupo']) ?></td>
                            <td class="nowrap"><?= e($s['salon'] ?: '—') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endforeach; ?>
                <?php foreach ($sinDia as $s): ?>
                    <tr>
                        <td class="muted">Sin día</td>
                        <td class="nowrap"><?= e(hora($s['hora_inicio'])) ?> – <?= e(hora($s['hora_fin'])) ?></td>
                        <td><?= e($s['materia']) ?></td>
                        <td class="nowrap"><?= e($s['grupo']) ?></td>
                        <td class="nowrap"><?= e($s['salon'] ?: '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php if ($clases): ?>
<section class="card">
    <div class="card-header"><div><h2>Mis clases</h2><p><?= count($clases) ?> clase(s) entre materias y grupos</p></div></div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Materia</th><th>Clave</th><th>Grupo</th><th>Salón</th><th class="text-center">Sesiones/semana</th><th class="text-center">Alumnos</th><th class="no-print"></th></tr></thead>
            <tbody>
            <?php foreach ($clases as $c):
                $q = http_build_query(['materia_id' => $c['materia_id'], 'grupo_id' => $c['grupo_id']]); ?>
                <tr>
                    <td><strong><?= e($c['materia']) ?></strong></td>
                    <td><?= e($c['clave'] ?: '—') ?></td>
                    <td class="nowrap"><?= e($c['grupo']) ?><?php if ($c['grado']): ?><br><span class="muted small"><?= e($c['grado']) ?></span><?php endif; ?></td>
                    <td><?= e($c['salones'] ?: '—') ?></td>
                    <td class="text-center"><?= (int)$c['sesiones'] ?></td>
                    <td class="text-center"><?= (int)$c['alumnos'] ?></td>
                    <td class="actions no-print">
                        <a class="btn btn-secondary btn-sm" href="<?= e(base_url('maestro/alumnos.php?' . $q)) ?>"><?= icon('edit') ?>Calificar</a>
                        <a class="icon-btn" title="Reporte" aria-label="Reporte de <?= e(clase_label($c)) ?>" href="<?= e(base_url('maestro/reportes.php?' . $q)) ?>"><?= icon('chart') ?></a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>
<?php layout_end(); ?>
