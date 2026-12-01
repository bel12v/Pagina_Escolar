<?php
/**
 * Captura de calificaciones por clase (materia + grupo).
 * Una fila por alumno con 6 unidades; "Guardar cambios" hace upsert de lo capturado
 * y borra las unidades que se dejaron vacías. Todo en una transacción.
 */
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/_docente.php';
$user = require_role('docente');
$uid = $user['id'];

// ---------------------------------------------------------------- Guardar (POST)
if (is_post()) {
    csrf_verify();
    $mid = input_int('materia_id');
    $gid = input_int('grupo_id');
    $volver = 'maestro/alumnos.php' . ($mid && $gid ? '?' . http_build_query(['materia_id' => $mid, 'grupo_id' => $gid]) : '');

    if (!$mid || !$gid || !docente_imparte($pdo, $uid, $mid, $gid)) {
        flash('error', 'No impartes esa materia en ese grupo.');
        redirect('maestro/alumnos.php');
    }

    $cal = $_POST['cal'] ?? [];
    if (!is_array($cal) || !$cal) {
        flash('warning', 'No se recibieron calificaciones.');
        redirect($volver);
    }

    $alumnos = clase_calificaciones($pdo, $mid, $gid);   // solo los inscritos en (materia, grupo)
    $errores = [];
    $nuevas  = [];   // [alumno_id][unidad] => float|null

    foreach ($cal as $aid => $unidades) {
        $aid = filter_var($aid, FILTER_VALIDATE_INT);
        if ($aid === false || !isset($alumnos[$aid]) || !is_array($unidades)) {
            flash('error', 'Uno de los alumnos enviados no está inscrito en esta clase. No se guardó nada.');
            redirect($volver);
        }
        $nombre = trim($alumnos[$aid]['nombre'] . ' ' . $alumnos[$aid]['apellido']);
        for ($u = 1; $u <= UNIDADES; $u++) {
            $raw = $unidades[$u] ?? null;
            if ($raw === null) continue;                 // unidad no enviada: no se toca
            if (!is_string($raw)) { $errores[] = "$nombre, unidad $u: valor inválido."; continue; }
            $raw = str_replace(',', '.', trim($raw));
            if ($raw === '') { $nuevas[$aid][$u] = null; continue; }
            if (!preg_match('/^\d{1,2}(\.\d{1,2})?$/', $raw) || (float)$raw > 10) {
                $errores[] = "$nombre, unidad $u: escribe un número de 0 a 10 (máx. 2 decimales).";
                continue;
            }
            $nuevas[$aid][$u] = round((float)$raw, 2);
        }
    }

    if ($errores) {
        $_SESSION['cal_borrador'] = ['clase' => clase_key($mid, $gid), 'cal' => $cal];
        $extra = count($errores) > 5 ? ' (y ' . (count($errores) - 5) . ' más)' : '';
        flash('error', 'No se guardó nada. Corrige: ' . implode(' ', array_slice($errores, 0, 5)) . $extra);
        redirect($volver);
    }

    $upsert = $pdo->prepare('
        INSERT INTO calificaciones (alumno_id, materia_id, unidad, calificacion) VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE calificacion = VALUES(calificacion), fecha_registro = CURRENT_TIMESTAMP
    ');
    $borrar = $pdo->prepare('DELETE FROM calificaciones WHERE alumno_id = ? AND materia_id = ? AND unidad = ?');
    $guardadas = $eliminadas = 0;
    try {
        $pdo->beginTransaction();
        foreach ($nuevas as $aid => $unidades) {
            foreach ($unidades as $u => $valor) {
                $actual = $alumnos[$aid]['u'][$u];
                if ($valor === null) {
                    if ($actual !== null) { $borrar->execute([$aid, $mid, $u]); $eliminadas++; }
                } elseif ($actual === null || abs($actual - $valor) > 0.001) {
                    $upsert->execute([$aid, $mid, $u, $valor]);
                    $guardadas++;
                }
            }
        }
        $pdo->commit();
    } catch (PDOException $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Guardar calificaciones: ' . $ex->getMessage());
        $_SESSION['cal_borrador'] = ['clase' => clase_key($mid, $gid), 'cal' => $cal];
        flash('error', 'No se pudieron guardar las calificaciones. No se aplicó ningún cambio; inténtalo de nuevo.');
        redirect($volver);
    }

    if ($guardadas + $eliminadas === 0) {
        flash('info', 'No había cambios que guardar.');
    } else {
        $partes = [];
        if ($guardadas)  $partes[] = "$guardadas calificación(es) guardada(s)";
        if ($eliminadas) $partes[] = "$eliminadas eliminada(s)";
        flash('success', 'Cambios guardados: ' . implode(' y ', $partes) . '.');
    }
    redirect($volver);
}

// ---------------------------------------------------------------- Vista (GET)
$clases = docente_clases($pdo, $uid);
[$clase, $ajena] = clase_solicitada($clases, $_GET);
$alumnos = $clase ? clase_calificaciones($pdo, (int)$clase['materia_id'], (int)$clase['grupo_id']) : [];
$resumen = clase_resumen($alumnos);

// Borrador tras un error de validación (para no perder lo escrito)
$borrador = null;
if (isset($_SESSION['cal_borrador'])) {
    if ($clase && $_SESSION['cal_borrador']['clase'] === clase_key((int)$clase['materia_id'], (int)$clase['grupo_id'])) {
        $borrador = $_SESSION['cal_borrador']['cal'];
    }
    unset($_SESSION['cal_borrador']);
}

$acciones = '';
if ($clase) {
    $q = http_build_query(['materia_id' => $clase['materia_id'], 'grupo_id' => $clase['grupo_id']]);
    $acciones = '<a class="btn btn-secondary" href="' . e(base_url('maestro/reportes.php?' . $q)) . '">' . icon('chart') . 'Ver reporte</a>';
}

layout_start('Calificaciones', 'alumnos', [
    'subtitle' => $clase ? clase_label($clase) : 'Captura de calificaciones por unidad',
    'actions'  => $acciones,
    'styles'   => ['css/docente.css'],
]);
?>
<?php if ($ajena): ?>
    <div class="alert alert-error" role="alert"><?= icon('alert-circle') ?><div>La clase solicitada no existe o no la impartes. Elige una de tus clases.</div></div>
<?php endif; ?>

<?php if (!$clases): ?>
    <section class="card"><div class="empty"><?= icon('book') ?><h3>Sin clases asignadas</h3><p>Cuando el administrador te asigne materias podrás capturar calificaciones aquí.</p></div></section>
<?php else: ?>
<section class="card no-print">
    <div class="card-body">
        <form method="get" class="toolbar">
            <label for="clase" class="label">Clase</label>
            <select id="clase" name="clase" class="select" data-autosubmit style="max-width:420px">
                <?php if (!$clase): ?><option value="">Elige una clase</option><?php endif; ?>
                <?php foreach ($clases as $c): $k = clase_key((int)$c['materia_id'], (int)$c['grupo_id']); ?>
                    <option value="<?= e($k) ?>"<?= $clase && $k === clase_key((int)$clase['materia_id'], (int)$clase['grupo_id']) ? ' selected' : '' ?>>
                        <?= e(clase_label($c)) ?> (<?= (int)$c['alumnos'] ?> alumnos)
                    </option>
                <?php endforeach; ?>
            </select>
            <noscript><button class="btn btn-secondary">Ver</button></noscript>
        </form>
    </div>
</section>

<?php if ($clase): ?>
<div class="stats">
    <div class="stat"><div class="stat-icon"><?= icon('users') ?></div><div><div class="stat-value"><?= $resumen['total'] ?></div><div class="stat-label">Alumnos</div></div></div>
    <div class="stat"><div class="stat-icon"><?= icon('check-circle') ?></div><div><div class="stat-value"><?= $resumen['aprobados'] ?></div><div class="stat-label">Aprobados</div></div></div>
    <div class="stat"><div class="stat-icon danger"><?= icon('alert-circle') ?></div><div><div class="stat-value"><?= $resumen['reprobados'] ?></div><div class="stat-label">Reprobados</div></div></div>
    <div class="stat"><div class="stat-icon info"><?= icon('award') ?></div><div><div class="stat-value"><?= e(nota_texto($resumen['promedio'])) ?></div><div class="stat-label">Promedio del grupo</div></div></div>
</div>

<section class="card">
    <div class="card-header">
        <div>
            <h2><?= e($clase['materia']) ?> — <?= e($clase['grupo']) ?></h2>
            <p>Calificaciones de 0 a 10. Deja una unidad vacía para borrarla. Aprueba con promedio de <?= e(number_format(CALIFICACION_APROBATORIA, 1)) ?> o más.</p>
        </div>
        <?php if ($alumnos): ?>
            <div class="input-icon no-print" style="min-width:220px">
                <?= icon('search') ?>
                <input type="search" class="input" placeholder="Buscar alumno" aria-label="Buscar alumno" data-filter="#tabla-calificaciones">
            </div>
        <?php endif; ?>
    </div>

    <?php if (!$alumnos): ?>
        <div class="empty"><?= icon('users') ?><h3>Sin alumnos inscritos</h3><p>Aún no hay alumnos inscritos en esta materia para este grupo.</p></div>
    <?php else: ?>
        <?php if ($borrador): ?>
            <div class="card-body"><div class="alert alert-warning" role="status"><?= icon('alert-triangle') ?><div>Se muestran los valores que escribiste; corrige los marcados y vuelve a guardar.</div></div></div>
        <?php endif; ?>
        <form method="post" id="form-calificaciones" data-calificaciones novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="materia_id" value="<?= (int)$clase['materia_id'] ?>">
            <input type="hidden" name="grupo_id" value="<?= (int)$clase['grupo_id'] ?>">
            <div class="table-wrap">
                <table class="table table-grades" id="tabla-calificaciones">
                    <thead>
                        <tr>
                            <th>Alumno</th>
                            <?php for ($u = 1; $u <= UNIDADES; $u++): ?><th class="text-center">U<?= $u ?></th><?php endfor; ?>
                            <th class="text-center">Promedio</th>
                            <th>Estado</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($alumnos as $a):
                        $nombre = trim($a['apellido'] . ' ' . $a['nombre']); ?>
                        <tr data-alumno>
                            <td>
                                <div class="person">
                                    <img class="avatar avatar-sm" src="<?= e(avatar_url($a['foto'])) ?>" alt="">
                                    <div><strong><?= e($nombre) ?></strong><span><?= e($a['matricula'] ?: 'Sin matrícula') ?><?= $a['estado'] !== 'vigente' ? ' · Inactivo' : '' ?></span></div>
                                </div>
                            </td>
                            <?php for ($u = 1; $u <= UNIDADES; $u++):
                                $val = $borrador !== null && isset($borrador[$a['id']][$u]) && is_string($borrador[$a['id']][$u])
                                    ? $borrador[$a['id']][$u] : nota_input($a['u'][$u]);
                                $invalido = $borrador !== null && $val !== '' && (!is_numeric(str_replace(',', '.', $val)) || (float)str_replace(',', '.', $val) < 0 || (float)str_replace(',', '.', $val) > 10); ?>
                                <td class="text-center">
                                    <input type="number" class="input input-grade<?= $invalido ? ' is-invalid' : '' ?>" name="cal[<?= (int)$a['id'] ?>][<?= $u ?>]"
                                           value="<?= e($val) ?>" min="0" max="10" step="0.1" inputmode="decimal"
                                           aria-label="<?= e($nombre) ?>, unidad <?= $u ?>">
                                </td>
                            <?php endfor; ?>
                            <td class="text-center"><strong data-promedio><?= e(nota_texto($a['promedio'])) ?></strong></td>
                            <td data-estado><?= badge($a['estado_texto'], $a['estado_tipo']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="card-footer form-actions">
                <span class="muted small" data-cambios></span>
                <a class="btn btn-ghost" href="<?= e(base_url('maestro/alumnos.php?' . http_build_query(['materia_id' => $clase['materia_id'], 'grupo_id' => $clase['grupo_id']]))) ?>">Descartar cambios</a>
                <button type="submit" class="btn btn-primary"><?= icon('check') ?>Guardar cambios</button>
            </div>
        </form>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php endif; ?>
<script src="<?= e(asset('js/docente.js')) ?>" defer></script>
<?php layout_end(); ?>
