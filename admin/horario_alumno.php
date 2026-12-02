<?php
require_once __DIR__ . '/../includes/layout.php';
require_role('admin');

$alumnoId = input_int('id', null, $_GET);
$grupoId  = $alumnoId ? null : input_int('grupo', null, $_GET);

$alumnos = $pdo->query("
    SELECT u.id, u.nombre, u.apellido, a.matricula, g.nombre AS grupo
    FROM usuarios u JOIN alumnos a ON a.id = u.id LEFT JOIN grupos g ON g.id = a.grupo_id
    WHERE u.rol = 'alumno' AND u.estado = 'vigente'
    ORDER BY u.apellido, u.nombre
")->fetchAll();
$grupos = $pdo->query('SELECT id, nombre, grado, salon FROM grupos ORDER BY nombre')->fetchAll();

$orden = "ORDER BY FIELD(gm.dia, 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'), gm.hora_inicio, m.nombre";
$titulo = null;
$sub = '';
$horario = [];
$sinHorario = [];

if ($alumnoId) {
    $st = $pdo->prepare("
        SELECT u.nombre, u.apellido, a.matricula, g.nombre AS grupo, g.grado
        FROM usuarios u JOIN alumnos a ON a.id = u.id LEFT JOIN grupos g ON g.id = a.grupo_id
        WHERE u.id = ? AND u.rol = 'alumno'");
    $st->execute([$alumnoId]);
    if ($al = $st->fetch()) {
        $titulo = $al['nombre'] . ' ' . $al['apellido'];
        $sub = 'Matrícula ' . $al['matricula'] . ' · Grupo ' . ($al['grupo'] ?? 'sin asignar') . ($al['grado'] ? ' · ' . $al['grado'] : '');
        // Una fila por sesión (grupo_materias tiene una fila por día); DISTINCT evita repetidos.
        $st = $pdo->prepare("
            SELECT DISTINCT gm.dia, gm.hora_inicio, gm.hora_fin, m.nombre AS materia, m.clave, gm.salon, g.nombre AS grupo,
                   CONCAT(u.nombre, ' ', u.apellido) AS maestro
            FROM alumno_materias am
            JOIN grupo_materias gm ON gm.materia_id = am.materia_id AND gm.grupo_id = am.grupo_id
            JOIN materias m ON m.id = gm.materia_id
            JOIN grupos g ON g.id = gm.grupo_id
            JOIN usuarios u ON u.id = gm.maestro_id
            WHERE am.alumno_id = ?
            $orden");
        $st->execute([$alumnoId]);
        $horario = $st->fetchAll();

        $st = $pdo->prepare("
            SELECT m.nombre, g.nombre AS grupo
            FROM alumno_materias am
            JOIN materias m ON m.id = am.materia_id
            JOIN grupos g ON g.id = am.grupo_id
            WHERE am.alumno_id = ?
              AND NOT EXISTS (SELECT 1 FROM grupo_materias gm WHERE gm.materia_id = am.materia_id AND gm.grupo_id = am.grupo_id)
            ORDER BY m.nombre");
        $st->execute([$alumnoId]);
        $sinHorario = $st->fetchAll();
    } else {
        flash('error', 'El alumno no existe.');
        redirect('admin/horario_alumno.php');
    }
} elseif ($grupoId) {
    $grp = null;
    foreach ($grupos as $g) if ((int)$g['id'] === $grupoId) $grp = $g;
    if (!$grp) {
        flash('error', 'El grupo no existe.');
        redirect('admin/horario_alumno.php');
    }
    $titulo = 'Grupo ' . $grp['nombre'];
    $sub = ($grp['grado'] ?? '') . ($grp['salon'] ? ' · Salón base ' . $grp['salon'] : '');
    $st = $pdo->prepare("
        SELECT DISTINCT gm.dia, gm.hora_inicio, gm.hora_fin, m.nombre AS materia, m.clave, gm.salon,
               CONCAT(u.nombre, ' ', u.apellido) AS maestro
        FROM grupo_materias gm
        JOIN materias m ON m.id = gm.materia_id
        JOIN usuarios u ON u.id = gm.maestro_id
        WHERE gm.grupo_id = ?
        $orden");
    $st->execute([$grupoId]);
    $horario = $st->fetchAll();
}

// Agrupar por día para la tabla
$porDia = [];
foreach ($horario as $h) $porDia[$h['dia']][] = $h;

layout_start('Horarios', 'horarios', [
    'subtitle' => 'Horario semanal por alumno o por grupo',
    'actions'  => $titulo ? '<button type="button" class="btn btn-secondary" data-print>' . icon('printer') . 'Imprimir</button>' : '',
]);
?>
<section class="card no-print">
    <div class="card-body">
        <div class="form-grid">
            <form method="get" class="field">
                <label for="sel_alumno">Horario de un alumno</label>
                <select class="select" id="sel_alumno" name="id" data-autosubmit>
                    <option value="">Selecciona un alumno</option>
                    <?php foreach ($alumnos as $a): ?>
                        <option value="<?= (int)$a['id'] ?>" <?= $alumnoId === (int)$a['id'] ? 'selected' : '' ?>><?= e($a['apellido'] . ' ' . $a['nombre'] . ' (' . $a['matricula'] . ')') ?></option>
                    <?php endforeach; ?>
                </select>
                <noscript><button class="btn btn-secondary btn-sm">Ver</button></noscript>
            </form>
            <form method="get" class="field">
                <label for="sel_grupo">Horario de un grupo</label>
                <select class="select" id="sel_grupo" name="grupo" data-autosubmit>
                    <option value="">Selecciona un grupo</option>
                    <?php foreach ($grupos as $g): ?>
                        <option value="<?= (int)$g['id'] ?>" <?= $grupoId === (int)$g['id'] ? 'selected' : '' ?>><?= e($g['nombre'] . ' (' . ($g['grado'] ?? '') . ')') ?></option>
                    <?php endforeach; ?>
                </select>
                <noscript><button class="btn btn-secondary btn-sm">Ver</button></noscript>
            </form>
        </div>
    </div>
</section>

<?php if ($titulo): ?>
<section class="card">
    <div class="card-header">
        <div><h2><?= icon('calendar') ?> Horario de <?= e($titulo) ?></h2><p><?= e($sub) ?></p></div>
        <span class="muted small"><?= count($horario) ?> sesión(es) por semana</span>
    </div>
    <?php if (!$horario): ?>
        <div class="empty"><?= icon('calendar') ?><h3>Sin clases asignadas</h3>
            <p><?= $alumnoId ? 'El alumno no tiene materias inscritas con horario.' : 'El grupo no tiene materias asignadas.' ?></p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Día</th><th>Hora</th><th>Materia</th><th>Maestro</th><th>Salón</th></tr></thead>
                <tbody>
                <?php foreach ($porDia as $dia => $filas): foreach ($filas as $i => $h): ?>
                    <tr>
                        <?php if ($i === 0): ?><td rowspan="<?= count($filas) ?>"><strong><?= e($dia) ?></strong></td><?php endif; ?>
                        <td class="nowrap"><?= e(substr((string)$h['hora_inicio'], 0, 5) . ' - ' . substr((string)$h['hora_fin'], 0, 5)) ?></td>
                        <td><?= e($h['materia']) ?> <span class="muted small"><?= e($h['clave']) ?></span></td>
                        <td><?= e($h['maestro']) ?></td>
                        <td><?= e($h['salon'] ?: '—') ?></td>
                    </tr>
                <?php endforeach; endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php if ($sinHorario): ?>
        <div class="card-body">
            <div class="alert alert-warning"><?= icon('alert-triangle') ?><div>
                Materias inscritas sin horario en su grupo:
                <?= e(implode(', ', array_map(fn($s) => $s['nombre'] . ' (' . $s['grupo'] . ')', $sinHorario))) ?>.
                Revísalas en <a href="<?= e(base_url('admin/inscribir_alumnos.php?alumno=' . (int)$alumnoId)) ?>">Inscripciones</a>.
            </div></div>
        </div>
    <?php endif; ?>
</section>
<?php else: ?>
    <div class="empty"><?= icon('calendar') ?><h3>Selecciona un alumno o un grupo</h3><p>Verás su horario semanal listo para imprimir.</p></div>
<?php endif; ?>
<?php layout_end(); ?>
