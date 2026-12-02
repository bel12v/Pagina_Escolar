<?php
require_once __DIR__ . '/../includes/layout.php';
require_role('admin');

const DIAS = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'];

/** Normaliza "HH:MM" o "HH:MM:SS" a "HH:MM:00"; null si no es una hora válida. */
function normalizar_hora(string $h): ?string
{
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)(:[0-5]\d)?$/', $h, $m)) return null;
    return $m[1] . ':' . $m[2] . ':00';
}

$volver = 'admin/asignar_materias.php';

// ---------- Acciones (POST + CSRF, PRG) ----------
if (is_post()) {
    csrf_verify();
    $accion = input_str('accion');
    $filtro = input_int('filtro_grupo');
    if ($filtro) $volver .= '?grupo=' . $filtro;

    try {
        if ($accion === 'asignar') {
            $grupoId   = input_int('grupo_id');
            $materiaId = input_int('materia_id');
            $maestroId = input_int('maestro_id');
            $dia       = input_str('dia');
            $inicio    = normalizar_hora(input_str('hora_inicio'));
            $fin       = normalizar_hora(input_str('hora_fin'));
            $salon     = input_str('salon');

            $grupo = null;
            if ($grupoId) {
                $st = $pdo->prepare('SELECT id, nombre, salon FROM grupos WHERE id = ?');
                $st->execute([$grupoId]);
                $grupo = $st->fetch();
            }
            $st = $pdo->prepare('SELECT nombre FROM materias WHERE id = ? AND estado = 1');
            $st->execute([$materiaId ?? 0]);
            $materia = $st->fetchColumn();
            $st = $pdo->prepare("SELECT COUNT(*) FROM usuarios WHERE id = ? AND rol = 'docente' AND estado = 'vigente'");
            $st->execute([$maestroId ?? 0]);
            $maestroOk = (int)$st->fetchColumn() > 0;

            if ($salon === '' && $grupo) $salon = (string)$grupo['salon'];

            $error = match (true) {
                !$grupo                       => 'Selecciona un grupo válido.',
                $materia === false            => 'Selecciona una materia activa.',
                !$maestroOk                   => 'Selecciona un maestro vigente.',
                !in_array($dia, DIAS, true)   => 'Selecciona un día válido (lunes a viernes).',
                !$inicio || !$fin             => 'Indica la hora de inicio y de fin.',
                $fin <= $inicio               => 'La hora de fin debe ser posterior a la hora de inicio.',
                mb_strlen($salon) > 20        => 'El salón admite hasta 20 caracteres.',
                default                       => null,
            };

            if (!$error) {
                // Choques: mismo día y horas que se traslapan, en el mismo grupo, con el mismo maestro o en el mismo salón.
                $st = $pdo->prepare("
                    SELECT gm.grupo_id, gm.maestro_id, gm.salon, gm.hora_inicio, gm.hora_fin,
                           g.nombre AS grupo, m.nombre AS materia, CONCAT(u.nombre, ' ', u.apellido) AS maestro
                    FROM grupo_materias gm
                    JOIN grupos g ON g.id = gm.grupo_id
                    JOIN materias m ON m.id = gm.materia_id
                    JOIN usuarios u ON u.id = gm.maestro_id
                    WHERE gm.dia = :dia AND gm.hora_inicio < :fin AND gm.hora_fin > :inicio
                      AND (gm.grupo_id = :grupo OR gm.maestro_id = :maestro OR (:salon <> '' AND gm.salon = :salon2))
                    LIMIT 1");
                $st->execute([':dia' => $dia, ':fin' => $fin, ':inicio' => $inicio, ':grupo' => $grupoId,
                              ':maestro' => $maestroId, ':salon' => $salon, ':salon2' => $salon]);
                if ($c = $st->fetch()) {
                    $rango = substr($c['hora_inicio'], 0, 5) . '-' . substr($c['hora_fin'], 0, 5);
                    $motivo = match (true) {
                        (int)$c['grupo_id'] === $grupoId    => 'el grupo ' . $c['grupo'] . ' ya tiene ' . $c['materia'],
                        (int)$c['maestro_id'] === $maestroId => 'el maestro ' . $c['maestro'] . ' ya imparte ' . $c['materia'] . ' al grupo ' . $c['grupo'],
                        default                              => 'el salón ' . $c['salon'] . ' ya está ocupado por ' . $c['grupo'] . ' (' . $c['materia'] . ')',
                    };
                    $error = 'Choque de horario: el ' . mb_strtolower($dia) . ' de ' . $rango . ' ' . $motivo . '.';
                }
            }

            if ($error) {
                flash('error', $error);
            } else {
                $pdo->prepare('INSERT INTO grupo_materias (grupo_id, materia_id, maestro_id, dia, hora_inicio, hora_fin, salon) VALUES (?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$grupoId, $materiaId, $maestroId, $dia, $inicio, $fin, $salon !== '' ? $salon : null]);
                flash('success', 'Se asignó ' . $materia . ' al grupo ' . $grupo['nombre'] . ' el ' . mb_strtolower($dia)
                    . ' de ' . substr($inicio, 0, 5) . ' a ' . substr($fin, 0, 5) . '.');
                $volver = 'admin/asignar_materias.php?grupo=' . $grupoId;
            }
        } elseif ($accion === 'eliminar') {
            $st = $pdo->prepare('DELETE FROM grupo_materias WHERE id = ?');
            $st->execute([input_int('id') ?? 0]);
            flash($st->rowCount() ? 'success' : 'error', $st->rowCount() ? 'Sesión eliminada del horario del grupo.' : 'La asignación ya no existe.');
        } else {
            flash('error', 'Acción no válida.');
        }
    } catch (PDOException $e) {
        error_log('admin/asignar_materias: ' . $e->getMessage());
        flash('error', 'No se pudo guardar la asignación. Revisa los datos e inténtalo de nuevo.');
    }
    redirect($volver);
}

// ---------- Datos ----------
$grupos   = $pdo->query('SELECT id, nombre, grado, salon FROM grupos ORDER BY nombre')->fetchAll();
$materias = $pdo->query('SELECT id, nombre, clave FROM materias WHERE estado = 1 ORDER BY nombre')->fetchAll();
$maestros = $pdo->query("SELECT id, nombre, apellido FROM usuarios WHERE rol = 'docente' AND estado = 'vigente' ORDER BY nombre, apellido")->fetchAll();

$filtroGrupo = input_int('grupo', null, $_GET);
$sql = "
    SELECT gm.id, gm.grupo_id, gm.dia, gm.hora_inicio, gm.hora_fin, gm.salon,
           g.nombre AS grupo_nombre, g.grado, m.nombre AS materia_nombre, m.clave, m.estado AS materia_estado,
           CONCAT(u.nombre, ' ', u.apellido) AS maestro_nombre
    FROM grupo_materias gm
    JOIN grupos g ON gm.grupo_id = g.id
    JOIN materias m ON gm.materia_id = m.id
    JOIN usuarios u ON gm.maestro_id = u.id"
    . ($filtroGrupo ? ' WHERE gm.grupo_id = ?' : '') . "
    ORDER BY g.nombre, FIELD(gm.dia, 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'), gm.hora_inicio";
$st = $pdo->prepare($sql);
$st->execute($filtroGrupo ? [$filtroGrupo] : []);
$porGrupo = [];
foreach ($st as $a) {
    $porGrupo[$a['grupo_id']]['nombre'] = $a['grupo_nombre'];
    $porGrupo[$a['grupo_id']]['grado']  = $a['grado'];
    $porGrupo[$a['grupo_id']]['filas'][] = $a;
}

layout_start('Asignar materias', 'asignar', ['subtitle' => 'Horario de cada grupo: una sesión por día']);
?>
<div class="grid grid-sidebar">
    <section class="card">
        <div class="card-header">
            <div><h2>Horarios por grupo</h2><p>Cada fila es una sesión. Una materia que se imparte dos días tiene dos filas.</p></div>
            <form method="get" class="toolbar">
                <select class="select" name="grupo" data-autosubmit aria-label="Filtrar por grupo">
                    <option value="">Todos los grupos</option>
                    <?php foreach ($grupos as $g): ?>
                        <option value="<?= (int)$g['id'] ?>" <?= $filtroGrupo === (int)$g['id'] ? 'selected' : '' ?>><?= e($g['nombre']) ?></option>
                    <?php endforeach; ?>
                </select>
                <noscript><button class="btn btn-secondary btn-sm">Filtrar</button></noscript>
            </form>
        </div>
        <?php if (!$porGrupo): ?>
            <div class="empty"><?= icon('calendar') ?><h3>Sin asignaciones</h3><p>Usa el formulario para asignar materias, maestro y horario a un grupo.</p></div>
        <?php endif; ?>
        <?php foreach ($porGrupo as $gid => $grp): ?>
            <div class="card-body">
                <h3 class="mb"><?= icon('layers') ?> <?= e($grp['nombre']) ?> <span class="muted small"><?= e($grp['grado']) ?> &middot; <?= count($grp['filas']) ?> sesiones</span></h3>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Día</th><th>Horario</th><th>Materia</th><th>Maestro</th><th>Salón</th><th class="text-right">Acción</th></tr></thead>
                    <tbody>
                    <?php foreach ($grp['filas'] as $a): ?>
                        <tr>
                            <td class="nowrap"><?= e($a['dia']) ?></td>
                            <td class="nowrap"><?= e(substr((string)$a['hora_inicio'], 0, 5) . ' - ' . substr((string)$a['hora_fin'], 0, 5)) ?></td>
                            <td><?= e($a['materia_nombre']) ?> <span class="muted small"><?= e($a['clave']) ?></span>
                                <?= (int)$a['materia_estado'] === 1 ? '' : badge('Inactiva', 'neutral') ?></td>
                            <td><?= e($a['maestro_nombre']) ?></td>
                            <td><?= e($a['salon'] ?: '—') ?></td>
                            <td>
                                <div class="actions">
                                    <form method="post" class="inline-form" data-confirm="¿Quitar esta sesión del horario? Las inscripciones y calificaciones de los alumnos no se borran.">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="accion" value="eliminar">
                                        <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                                        <input type="hidden" name="filtro_grupo" value="<?= (int)$filtroGrupo ?>">
                                        <button type="submit" class="icon-btn danger" title="Quitar sesión" aria-label="Quitar sesión"><?= icon('trash') ?></button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endforeach; ?>
    </section>

    <section class="card">
        <div class="card-header"><h2><?= icon('plus') ?> Nueva sesión</h2></div>
        <div class="card-body">
            <?php if (!$grupos || !$materias || !$maestros): ?>
                <div class="alert alert-warning"><?= icon('alert-triangle') ?><div>Para asignar necesitas al menos un grupo, una materia activa y un maestro vigente.</div></div>
            <?php endif; ?>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="accion" value="asignar">
                <div class="field">
                    <label for="grupo_id">Grupo</label>
                    <select class="select" id="grupo_id" name="grupo_id" required>
                        <option value="">Selecciona un grupo</option>
                        <?php foreach ($grupos as $g): ?>
                            <option value="<?= (int)$g['id'] ?>" <?= $filtroGrupo === (int)$g['id'] ? 'selected' : '' ?>><?= e($g['nombre'] . ' (' . ($g['grado'] ?? '') . ')') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="materia_id">Materia</label>
                    <select class="select" id="materia_id" name="materia_id" required>
                        <option value="">Selecciona una materia</option>
                        <?php foreach ($materias as $m): ?>
                            <option value="<?= (int)$m['id'] ?>"><?= e($m['nombre'] . ' (' . $m['clave'] . ')') ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="hint">Solo aparecen las materias activas.</span>
                </div>
                <div class="field">
                    <label for="maestro_id">Maestro</label>
                    <select class="select" id="maestro_id" name="maestro_id" required>
                        <option value="">Selecciona un maestro</option>
                        <?php foreach ($maestros as $m): ?>
                            <option value="<?= (int)$m['id'] ?>"><?= e($m['nombre'] . ' ' . $m['apellido']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="dia">Día</label>
                    <select class="select" id="dia" name="dia" required>
                        <?php foreach (DIAS as $d): ?><option value="<?= e($d) ?>"><?= e($d) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="form-grid mb">
                    <div class="field">
                        <label for="hora_inicio">Hora de inicio</label>
                        <input class="input" type="time" id="hora_inicio" name="hora_inicio" min="06:00" max="22:00" required>
                    </div>
                    <div class="field">
                        <label for="hora_fin">Hora de fin</label>
                        <input class="input" type="time" id="hora_fin" name="hora_fin" min="06:00" max="22:00" required>
                    </div>
                </div>
                <div class="field">
                    <label for="salon">Salón</label>
                    <input class="input" id="salon" name="salon" maxlength="20" placeholder="Vacío: salón base del grupo">
                </div>
                <p class="hint small muted">Se rechaza si el grupo, el maestro o el salón ya tienen clase ese día en un horario que se traslapa.</p>
                <button type="submit" class="btn btn-primary btn-block"><?= icon('check') ?>Asignar sesión</button>
            </form>
        </div>
    </section>
</div>
<?php layout_end(); ?>
