<?php
require_once __DIR__ . '/../includes/layout.php';
require_role('admin');

/** Materias distintas que imparte un grupo: [materia_id => nombre]. */
function materias_del_grupo(PDO $pdo, int $grupoId): array
{
    $st = $pdo->prepare('SELECT DISTINCT m.id, m.nombre FROM grupo_materias gm JOIN materias m ON m.id = gm.materia_id WHERE gm.grupo_id = ? ORDER BY m.nombre');
    $st->execute([$grupoId]);
    return $st->fetchAll(PDO::FETCH_KEY_PAIR);
}

/**
 * Inscribe a un alumno en materias de un grupo (todas o una). Mantiene la coherencia:
 * el alumno debe pertenecer a ese grupo; si tiene otro, solo se cambia si $cambiar es true.
 * Devuelve [tipoFlash, mensaje].
 */
function inscribir(PDO $pdo, int $alumnoId, array $grupo, ?int $materiaId, bool $cambiar): array
{
    $st = $pdo->prepare("SELECT a.grupo_id, g.nombre AS grupo, CONCAT(u.nombre, ' ', u.apellido) AS alumno
                         FROM alumnos a JOIN usuarios u ON u.id = a.id LEFT JOIN grupos g ON g.id = a.grupo_id
                         WHERE a.id = ? AND u.rol = 'alumno' AND u.estado = 'vigente'");
    $st->execute([$alumnoId]);
    $al = $st->fetch();
    if (!$al) return ['error', 'Selecciona un alumno vigente.'];

    $materias = materias_del_grupo($pdo, (int)$grupo['id']);
    if (!$materias) return ['error', 'El grupo ' . $grupo['nombre'] . ' no tiene materias asignadas.'];
    if ($materiaId !== null) {
        if (!isset($materias[$materiaId])) {
            return ['error', 'Esa materia no se imparte en el grupo ' . $grupo['nombre'] . '.'];
        }
        $materias = [$materiaId => $materias[$materiaId]];
    }

    $grupoActual = $al['grupo_id'] !== null ? (int)$al['grupo_id'] : null;
    if ($grupoActual !== null && $grupoActual !== (int)$grupo['id'] && !$cambiar) {
        return ['warning', $al['alumno'] . ' pertenece al grupo ' . $al['grupo'] . '. Para inscribirlo en materias de '
            . $grupo['nombre'] . ' marca la opción "Cambiar al alumno a este grupo".'];
    }

    $pdo->beginTransaction();
    try {
        $cambio = '';
        if ($grupoActual !== (int)$grupo['id']) {
            $pdo->prepare('UPDATE alumnos SET grupo_id = ? WHERE id = ?')->execute([$grupo['id'], $alumnoId]);
            $cambio = $grupoActual === null ? ' Se asignó al grupo ' . $grupo['nombre'] . '.' : ' Se cambió del grupo ' . $al['grupo'] . ' al ' . $grupo['nombre'] . '.';
        }
        // UNIQUE(alumno_id, materia_id): si ya la tenía, solo se actualiza el grupo.
        $ins = $pdo->prepare('INSERT INTO alumno_materias (alumno_id, materia_id, grupo_id) VALUES (?, ?, ?)
                              ON DUPLICATE KEY UPDATE grupo_id = VALUES(grupo_id)');
        $nuevas = $movidas = 0;
        foreach (array_keys($materias) as $mid) {
            $ins->execute([$alumnoId, $mid, $grupo['id']]);
            $n = $ins->rowCount();          // 1 = insertada, 2 = actualizada, 0 = sin cambios
            if ($n === 1) $nuevas++;
            elseif ($n === 2) $movidas++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    $total = count($materias);
    $msg = $al['alumno'] . ': ' . $nuevas . ' materia(s) nueva(s)';
    if ($movidas) $msg .= ', ' . $movidas . ' pasada(s) a este grupo';
    $yaTenia = $total - $nuevas - $movidas;
    if ($yaTenia) $msg .= ', ' . $yaTenia . ' ya inscrita(s)';
    return [$nuevas || $movidas || $cambio ? 'success' : 'info', $msg . '.' . $cambio];
}

$grupos = $pdo->query('SELECT id, nombre, grado, salon FROM grupos ORDER BY nombre')->fetchAll();
$gruposPorId = array_column($grupos, null, 'id');

// ---------- Acciones (POST + CSRF, PRG) ----------
if (is_post()) {
    csrf_verify();
    $accion   = input_str('accion');
    $grupoId  = input_int('grupo_id');
    $alumnoId = input_int('alumno_id');
    $volver   = 'admin/inscribir_alumnos.php?' . http_build_query(array_filter(['grupo_id' => $grupoId, 'alumno' => input_int('ver_alumno')]));

    try {
        if ($accion === 'inscribir') {
            $grupo = $gruposPorId[$grupoId] ?? null;
            if (!$grupo) {
                flash('error', 'Selecciona un grupo válido.');
            } else {
                $materiaId = input_int('materia_id');   // null = todas las materias del grupo
                [$tipo, $msg] = inscribir($pdo, $alumnoId ?? 0, $grupo, $materiaId, input_str('cambiar_grupo') === '1');
                flash($tipo, $msg);
            }
        } elseif ($accion === 'inscribir_todos') {
            // Todos los alumnos vigentes que ya pertenecen al grupo, en todas sus materias.
            $grupo = $gruposPorId[$grupoId] ?? null;
            if (!$grupo) {
                flash('error', 'Selecciona un grupo válido.');
            } else {
                $st = $pdo->prepare("SELECT a.id FROM alumnos a JOIN usuarios u ON u.id = a.id WHERE a.grupo_id = ? AND u.estado = 'vigente'");
                $st->execute([$grupoId]);
                $ids = $st->fetchAll(PDO::FETCH_COLUMN);
                if (!$ids) {
                    flash('warning', 'El grupo ' . $grupo['nombre'] . ' no tiene alumnos vigentes.');
                } else {
                    $ok = 0;
                    foreach ($ids as $aid) {
                        [$tipo] = inscribir($pdo, (int)$aid, $grupo, null, false);
                        if ($tipo === 'success' || $tipo === 'info') $ok++;
                    }
                    flash('success', 'Se revisaron ' . $ok . ' alumno(s) del grupo ' . $grupo['nombre'] . ': todos quedaron inscritos en sus materias.');
                }
            }
        } elseif ($accion === 'retirar') {
            $materiaId = input_int('materia_id') ?? 0;
            $st = $pdo->prepare('SELECT m.nombre FROM alumno_materias am JOIN materias m ON m.id = am.materia_id WHERE am.alumno_id = ? AND am.materia_id = ?');
            $st->execute([$alumnoId ?? 0, $materiaId]);
            $nombre = $st->fetchColumn();
            if ($nombre === false) {
                flash('error', 'El alumno no está inscrito en esa materia.');
            } else {
                $pdo->beginTransaction();
                $del = $pdo->prepare('DELETE FROM calificaciones WHERE alumno_id = ? AND materia_id = ?');
                $del->execute([$alumnoId, $materiaId]);
                $borradas = $del->rowCount();
                $pdo->prepare('DELETE FROM alumno_materias WHERE alumno_id = ? AND materia_id = ?')->execute([$alumnoId, $materiaId]);
                $pdo->commit();
                flash('success', 'Se retiró la materia ' . $nombre . ($borradas ? ' y se borraron ' . $borradas . ' calificación(es).' : '.'));
            }
            $volver = 'admin/inscribir_alumnos.php?' . http_build_query(array_filter(['grupo_id' => $grupoId, 'alumno' => $alumnoId]));
        } else {
            flash('error', 'Acción no válida.');
        }
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('admin/inscribir_alumnos: ' . $e->getMessage());
        flash('error', 'No se pudo completar la inscripción. Inténtalo de nuevo.');
    }
    redirect($volver);
}

// ---------- Datos ----------
$grupoSel  = input_int('grupo_id', null, $_GET);
$grupo     = $grupoSel ? ($gruposPorId[$grupoSel] ?? null) : null;
$alumnoSel = input_int('alumno', null, $_GET);

$alumnos = $pdo->query("
    SELECT u.id, u.nombre, u.apellido, u.foto, a.matricula, a.grupo_id, g.nombre AS grupo,
           (SELECT COUNT(*) FROM alumno_materias am WHERE am.alumno_id = u.id) AS materias,
           (SELECT COUNT(*) FROM alumno_materias am WHERE am.alumno_id = u.id AND (a.grupo_id IS NULL OR am.grupo_id <> a.grupo_id)) AS fuera_de_grupo
    FROM usuarios u
    JOIN alumnos a ON a.id = u.id
    LEFT JOIN grupos g ON g.id = a.grupo_id
    WHERE u.rol = 'alumno' AND u.estado = 'vigente'
    ORDER BY g.nombre IS NULL DESC, g.nombre, u.apellido, u.nombre
")->fetchAll();

$materiasGrupo = [];
if ($grupo) {
    $st = $pdo->prepare("
        SELECT m.id, m.nombre, m.clave,
               GROUP_CONCAT(DISTINCT CONCAT(u.nombre, ' ', u.apellido) ORDER BY u.nombre SEPARATOR ', ') AS maestros,
               GROUP_CONCAT(CONCAT(gm.dia, ' ', DATE_FORMAT(gm.hora_inicio, '%H:%i'), '-', DATE_FORMAT(gm.hora_fin, '%H:%i'))
                            ORDER BY FIELD(gm.dia, 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'), gm.hora_inicio SEPARATOR ', ') AS sesiones,
               (SELECT COUNT(*) FROM alumno_materias am WHERE am.materia_id = m.id AND am.grupo_id = gm.grupo_id) AS inscritos
        FROM grupo_materias gm
        JOIN materias m ON m.id = gm.materia_id
        JOIN usuarios u ON u.id = gm.maestro_id
        WHERE gm.grupo_id = ?
        GROUP BY m.id, m.nombre, m.clave, gm.grupo_id
        ORDER BY m.nombre");
    $st->execute([$grupo['id']]);
    $materiasGrupo = $st->fetchAll();
}

$detalle = null;
$materiasAlumno = [];
if ($alumnoSel) {
    foreach ($alumnos as $a) if ((int)$a['id'] === $alumnoSel) $detalle = $a;
    if ($detalle) {
        $st = $pdo->prepare("
            SELECT am.materia_id, am.grupo_id, m.nombre, m.clave, g.nombre AS grupo,
                   (SELECT COUNT(*) FROM calificaciones c WHERE c.alumno_id = am.alumno_id AND c.materia_id = am.materia_id) AS unidades
            FROM alumno_materias am
            JOIN materias m ON m.id = am.materia_id
            JOIN grupos g ON g.id = am.grupo_id
            WHERE am.alumno_id = ?
            ORDER BY m.nombre");
        $st->execute([$alumnoSel]);
        $materiasAlumno = $st->fetchAll();
    }
}

layout_start('Inscripciones', 'inscribir', ['subtitle' => 'Alumnos, grupo y materias que cursan']);
?>
<section class="card">
    <div class="card-body">
        <form method="get" class="toolbar">
            <label for="grupo_id" class="label">Grupo</label>
            <select class="select" id="grupo_id" name="grupo_id" data-autosubmit style="max-width:320px">
                <option value="">Selecciona un grupo</option>
                <?php foreach ($grupos as $g): ?>
                    <option value="<?= (int)$g['id'] ?>" <?= $grupo && (int)$grupo['id'] === (int)$g['id'] ? 'selected' : '' ?>><?= e($g['nombre'] . ' (' . ($g['grado'] ?? '') . ')') ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($alumnoSel): ?><input type="hidden" name="alumno" value="<?= (int)$alumnoSel ?>"><?php endif; ?>
            <noscript><button class="btn btn-secondary btn-sm">Ver</button></noscript>
        </form>
    </div>
</section>

<?php if ($grupo): ?>
<div class="grid grid-sidebar">
    <section class="card">
        <div class="card-header">
            <div><h2>Materias del grupo <?= e($grupo['nombre']) ?></h2><p><?= count($materiasGrupo) ?> materia(s) distintas</p></div>
            <?php if ($materiasGrupo): ?>
                <form method="post" class="inline-form" data-confirm="¿Inscribir a todos los alumnos del grupo <?= e($grupo['nombre']) ?> en todas sus materias? No se duplican inscripciones.">
                    <?= csrf_field() ?>
                    <input type="hidden" name="accion" value="inscribir_todos">
                    <input type="hidden" name="grupo_id" value="<?= (int)$grupo['id'] ?>">
                    <button class="btn btn-secondary btn-sm"><?= icon('users') ?>Inscribir a todo el grupo</button>
                </form>
            <?php endif; ?>
        </div>
        <?php if (!$materiasGrupo): ?>
            <div class="empty"><?= icon('clipboard') ?><h3>Sin materias</h3>
                <p>Este grupo no tiene materias asignadas. <a href="<?= e(base_url('admin/asignar_materias.php?grupo=' . (int)$grupo['id'])) ?>">Asignar materias</a></p></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Materia</th><th>Maestro</th><th>Sesiones</th><th class="text-center">Inscritos</th></tr></thead>
                    <tbody>
                    <?php foreach ($materiasGrupo as $m): ?>
                        <tr>
                            <td><strong><?= e($m['nombre']) ?></strong> <span class="muted small"><?= e($m['clave']) ?></span></td>
                            <td><?= e($m['maestros']) ?></td>
                            <td class="small"><?= e($m['sesiones']) ?></td>
                            <td class="text-center"><?= (int)$m['inscritos'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="card-header"><h2><?= icon('user-check') ?> Inscribir alumno</h2></div>
        <div class="card-body">
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="accion" value="inscribir">
                <input type="hidden" name="grupo_id" value="<?= (int)$grupo['id'] ?>">
                <input type="hidden" name="ver_alumno" value="<?= (int)$alumnoSel ?>">
                <div class="field">
                    <label for="alumno_id">Alumno</label>
                    <select class="select" id="alumno_id" name="alumno_id" required>
                        <option value="">Selecciona un alumno</option>
                        <?php foreach ($alumnos as $a): ?>
                            <option value="<?= (int)$a['id'] ?>" <?= $alumnoSel === (int)$a['id'] ? 'selected' : '' ?>>
                                <?= e($a['apellido'] . ' ' . $a['nombre'] . ' (' . ($a['grupo'] ?? 'sin grupo') . ')') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="materia_id">Materias</label>
                    <select class="select" id="materia_id" name="materia_id">
                        <option value="">Todas las materias del grupo</option>
                        <?php foreach ($materiasGrupo as $m): ?>
                            <option value="<?= (int)$m['id'] ?>">Solo <?= e($m['nombre']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <label class="check mb"><input type="checkbox" name="cambiar_grupo" value="1"> Cambiar al alumno a este grupo si pertenece a otro</label>
                <p class="hint small muted">Las materias que ya tiene no se duplican. Si alguna estaba registrada en otro grupo, pasa a este.</p>
                <button type="submit" class="btn btn-primary btn-block" <?= $materiasGrupo ? '' : 'disabled' ?>><?= icon('check') ?>Inscribir</button>
            </form>
        </div>
    </section>
</div>
<?php endif; ?>

<?php if ($detalle): ?>
<section class="card">
    <div class="card-header">
        <div class="person">
            <img class="avatar" src="<?= e(avatar_url($detalle['foto'])) ?>" alt="">
            <div><strong><?= e($detalle['nombre'] . ' ' . $detalle['apellido']) ?></strong><span><?= e($detalle['matricula']) ?> &middot; Grupo: <?= e($detalle['grupo'] ?? 'sin grupo') ?></span></div>
        </div>
        <div class="toolbar">
            <a class="btn btn-secondary btn-sm" href="<?= e(base_url('admin/horario_alumno.php?id=' . (int)$detalle['id'])) ?>"><?= icon('calendar') ?>Horario</a>
            <a class="btn btn-ghost btn-sm" href="<?= e(base_url('admin/inscribir_alumnos.php' . ($grupo ? '?grupo_id=' . (int)$grupo['id'] : ''))) ?>"><?= icon('x') ?>Cerrar</a>
        </div>
    </div>
    <?php if (!$materiasAlumno): ?>
        <div class="empty"><?= icon('book') ?><h3>Sin materias</h3><p>Este alumno no está inscrito en ninguna materia.</p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Materia</th><th>Grupo de la materia</th><th class="text-center">Unidades calificadas</th><th class="text-right">Acción</th></tr></thead>
                <tbody>
                <?php foreach ($materiasAlumno as $m): ?>
                    <tr>
                        <td><strong><?= e($m['nombre']) ?></strong> <span class="muted small"><?= e($m['clave']) ?></span></td>
                        <td><?= e($m['grupo']) ?> <?= (int)$m['grupo_id'] !== (int)$detalle['grupo_id'] ? badge('Distinto a su grupo', 'warning') : '' ?></td>
                        <td class="text-center"><?= (int)$m['unidades'] ?></td>
                        <td>
                            <div class="actions">
                                <form method="post" class="inline-form"
                                      data-confirm="<?= e('¿Retirar a ' . $detalle['nombre'] . ' de ' . $m['nombre'] . '?' . ((int)$m['unidades'] ? ' Se borrarán también sus ' . (int)$m['unidades'] . ' calificación(es) de esta materia. Esta acción no se puede deshacer.' : '')) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="accion" value="retirar">
                                    <input type="hidden" name="alumno_id" value="<?= (int)$detalle['id'] ?>">
                                    <input type="hidden" name="materia_id" value="<?= (int)$m['materia_id'] ?>">
                                    <input type="hidden" name="grupo_id" value="<?= $grupo ? (int)$grupo['id'] : '' ?>">
                                    <button type="submit" class="btn btn-sm btn-secondary"><?= icon('trash') ?>Retirar</button>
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
<?php endif; ?>

<section class="card">
    <div class="card-header">
        <div><h2>Alumnos vigentes</h2><p><?= count($alumnos) ?> alumno(s). Los que no tienen grupo aparecen primero.</p></div>
        <label class="input-icon"><?= icon('search') ?><input type="search" class="input" placeholder="Buscar alumno, matrícula o grupo" data-filter="#tablaAlumnos" aria-label="Buscar alumno"></label>
    </div>
    <div class="table-wrap">
        <table class="table" id="tablaAlumnos">
            <thead><tr><th>Alumno</th><th>Matrícula</th><th>Grupo actual</th><th class="text-center">Materias</th><th class="text-right">Acciones</th></tr></thead>
            <tbody>
            <?php foreach ($alumnos as $a):
                $otroGrupo = $grupo && $a['grupo_id'] !== null && (int)$a['grupo_id'] !== (int)$grupo['id'];
                $mismoGrupo = $grupo && (int)$a['grupo_id'] === (int)$grupo['id'];
            ?>
                <tr>
                    <td><div class="person"><img class="avatar avatar-sm" src="<?= e(avatar_url($a['foto'])) ?>" alt=""><strong><?= e($a['apellido'] . ' ' . $a['nombre']) ?></strong></div></td>
                    <td class="nowrap"><?= e($a['matricula']) ?></td>
                    <td><?= $a['grupo'] !== null ? e($a['grupo']) : badge('Sin grupo', 'warning') ?>
                        <?= (int)$a['fuera_de_grupo'] ? badge((int)$a['fuera_de_grupo'] . ' en otro grupo', 'info') : '' ?></td>
                    <td class="text-center"><?= (int)$a['materias'] ?></td>
                    <td>
                        <div class="actions">
                            <a class="btn btn-sm btn-ghost" href="<?= e(base_url('admin/inscribir_alumnos.php?' . http_build_query(array_filter(['grupo_id' => $grupo['id'] ?? null, 'alumno' => $a['id']])))) ?>"><?= icon('eye') ?>Materias</a>
                            <?php if ($grupo && $materiasGrupo): ?>
                                <form method="post" class="inline-form"
                                      data-confirm="<?= e($otroGrupo
                                          ? $a['nombre'] . ' pertenece al grupo ' . $a['grupo'] . '. ¿Cambiarlo al grupo ' . $grupo['nombre'] . ' e inscribirlo en todas sus materias? Sus materias anteriores y calificaciones se conservan.'
                                          : '¿Inscribir a ' . $a['nombre'] . ' en todas las materias del grupo ' . $grupo['nombre'] . '?') ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="accion" value="inscribir">
                                    <input type="hidden" name="grupo_id" value="<?= (int)$grupo['id'] ?>">
                                    <input type="hidden" name="alumno_id" value="<?= (int)$a['id'] ?>">
                                    <?php if ($otroGrupo): ?><input type="hidden" name="cambiar_grupo" value="1"><?php endif; ?>
                                    <button type="submit" class="btn btn-sm <?= $mismoGrupo || $a['grupo_id'] === null ? 'btn-primary' : 'btn-secondary' ?>">
                                        <?= icon($otroGrupo ? 'refresh' : 'plus') ?><?= $otroGrupo ? 'Cambiar e inscribir' : 'Inscribir en ' . e($grupo['nombre']) ?>
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php layout_end(); ?>
