<?php
require_once __DIR__ . '/../includes/layout.php';
require_once APP_ROOT . '/includes/reinscripcion.php';
$user = require_role('admin');

$tabs = ['solicitudes' => 'Solicitudes', 'periodos' => 'Periodos', 'oferta' => 'Oferta de materias'];
$tab = $_GET['tab'] ?? 'solicitudes';
if (!is_string($tab) || !isset($tabs[$tab])) $tab = 'solicitudes';

/** Valida una fecha Y-m-d. */
function fecha_valida(string $v): ?DateTime
{
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    return ($d && $d->format('Y-m-d') === $v) ? $d : null;
}

// =====================================================================
// Acciones (POST + CSRF, patrón PRG)
// =====================================================================
if (is_post()) {
    csrf_verify();
    $accion = input_str('accion');
    $volver = 'admin/reinscripciones.php?tab=' . $tab;
    try {
        switch ($accion) {
            case 'guardar_periodo':
                $pid    = input_int('id', 0);
                $nombre = input_str('nombre');
                $ini    = fecha_valida(input_str('fecha_inicio'));
                $fin    = fecha_valida(input_str('fecha_fin'));
                $montoS = input_str('monto');
                $dias   = input_int('dias_vigencia_pago');
                $activo = isset($_POST['activo']) ? 1 : 0;
                if ($nombre === '' || mb_strlen($nombre) > 100) throw new ReinscripcionError('El nombre es obligatorio (máximo 100 caracteres).');
                if (!$ini || !$fin) throw new ReinscripcionError('Las fechas de inicio y fin no son válidas.');
                if ($fin < $ini) throw new ReinscripcionError('La fecha de fin no puede ser anterior a la de inicio.');
                if (!is_numeric($montoS) || (float)$montoS <= 0 || (float)$montoS > 100000) throw new ReinscripcionError('El monto debe ser mayor a cero y menor a $100,000.');
                if ($dias === null || $dias < 1 || $dias > 120) throw new ReinscripcionError('Los días de vigencia del pago deben estar entre 1 y 120.');
                $iniS = $ini->format('Y-m-d') . ' 00:00:00';
                $finS = $fin->format('Y-m-d') . ' 23:59:59';

                $pdo->beginTransaction();
                if ($activo) {
                    $pdo->prepare("UPDATE periodos_inscripcion SET activo = 0 WHERE id <> ?")->execute([$pid]);
                }
                if ($pid > 0) {
                    $st = $pdo->prepare("UPDATE periodos_inscripcion SET nombre = ?, fecha_inicio = ?, fecha_fin = ?, monto = ?, dias_vigencia_pago = ?, activo = ? WHERE id = ?");
                    $st->execute([$nombre, $iniS, $finS, round((float)$montoS, 2), $dias, $activo, $pid]);
                    $existe = $pdo->prepare("SELECT 1 FROM periodos_inscripcion WHERE id = ?");
                    $existe->execute([$pid]);
                    if (!$existe->fetchColumn()) throw new ReinscripcionError('El periodo no existe.');
                    $msg = 'Periodo actualizado. Las solicitudes ya creadas conservan su monto original.';
                } else {
                    $pdo->prepare("INSERT INTO periodos_inscripcion (nombre, fecha_inicio, fecha_fin, monto, dias_vigencia_pago, activo) VALUES (?, ?, ?, ?, ?, ?)")
                        ->execute([$nombre, $iniS, $finS, round((float)$montoS, 2), $dias, $activo]);
                    $msg = 'Periodo creado. Ahora publica la oferta de materias.';
                }
                $pdo->commit();
                flash('success', $msg . ($activo ? ' Quedó como el único periodo activo.' : ''));
                redirect('admin/reinscripciones.php?tab=periodos');

            case 'activar_periodo':
            case 'cerrar_periodo':
                $pid = input_int('id', 0);
                $pdo->beginTransaction();
                if ($accion === 'activar_periodo') {
                    $pdo->prepare("UPDATE periodos_inscripcion SET activo = 0 WHERE id <> ?")->execute([$pid]);
                }
                $st = $pdo->prepare("UPDATE periodos_inscripcion SET activo = ? WHERE id = ?");
                $st->execute([$accion === 'activar_periodo' ? 1 : 0, $pid]);
                $pdo->commit();
                flash('success', $accion === 'activar_periodo' ? 'Periodo activado (los demás quedaron inactivos).' : 'Periodo cerrado. Los alumnos ya no pueden solicitar reinscripción en él.');
                redirect('admin/reinscripciones.php?tab=periodos');

            case 'publicar_materia':
            case 'publicar_grupo':
                $pid  = input_int('periodo_id', 0);
                $gid  = input_int('grupo_id', 0);
                $cupo = input_int('cupo_maximo');
                $volver = 'admin/reinscripciones.php?tab=oferta&periodo=' . $pid;
                if ($cupo === null || $cupo < 1 || $cupo > 500) throw new ReinscripcionError('El cupo debe estar entre 1 y 500.');
                $st = $pdo->prepare("SELECT 1 FROM periodos_inscripcion WHERE id = ?");
                $st->execute([$pid]);
                if (!$st->fetchColumn()) throw new ReinscripcionError('Selecciona un periodo válido.');
                if ($accion === 'publicar_materia') {
                    [$gid, $mid] = array_map('intval', explode('-', input_str('grupo_materia') . '-0'));
                    $materias = [$mid];
                } else {
                    $st = $pdo->prepare("SELECT DISTINCT materia_id FROM grupo_materias WHERE grupo_id = ?");
                    $st->execute([$gid]);
                    $materias = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
                    if (!$materias) throw new ReinscripcionError('Ese grupo no tiene materias asignadas. Asígnalas primero en "Asignar materias".');
                }
                $pdo->beginTransaction();
                $ins = $pdo->prepare("
                    INSERT IGNORE INTO materias_disponibles (materia_id, periodo_id, grupo_id, maestro_id, horario, salon, dias, cupo_maximo, cupo_actual)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0)
                ");
                $nuevas = 0;
                foreach ($materias as $mid) {
                    $datos = ri_datos_grupo_materia($pdo, $gid, $mid);
                    if (!$datos) throw new ReinscripcionError('La materia elegida no está asignada a ese grupo.');
                    $ins->execute([$mid, $pid, $gid, $datos['maestro_id'], $datos['horario'] ?: null, $datos['salon'] ?: null, $datos['dias'] ?: null, $cupo]);
                    $nuevas += $ins->rowCount();
                }
                $pdo->commit();
                $omitidas = count($materias) - $nuevas;
                flash($nuevas ? 'success' : 'warning', $nuevas
                    ? "Se publicaron $nuevas materia(s) en la oferta." . ($omitidas ? " $omitidas ya estaban publicadas." : '')
                    : 'Esas materias ya estaban publicadas en la oferta del periodo.');
                redirect($volver);

            case 'editar_cupo':
                $mdId = input_int('id', 0);
                $cupo = input_int('cupo_maximo');
                $st = $pdo->prepare("SELECT periodo_id, cupo_actual FROM materias_disponibles WHERE id = ?");
                $st->execute([$mdId]);
                $md = $st->fetch();
                if (!$md) throw new ReinscripcionError('La materia de la oferta no existe.');
                $volver = 'admin/reinscripciones.php?tab=oferta&periodo=' . (int)$md['periodo_id'];
                if ($cupo === null || $cupo < 1 || $cupo > 500) throw new ReinscripcionError('El cupo debe estar entre 1 y 500.');
                if ($cupo < (int)$md['cupo_actual']) throw new ReinscripcionError('El cupo no puede ser menor a los ' . (int)$md['cupo_actual'] . ' lugares ya apartados.');
                $pdo->prepare("UPDATE materias_disponibles SET cupo_maximo = ? WHERE id = ? AND cupo_actual <= ?")->execute([$cupo, $mdId, $cupo]);
                flash('success', 'Cupo actualizado.');
                redirect($volver);

            case 'quitar_oferta':
                $mdId = input_int('id', 0);
                $st = $pdo->prepare("SELECT periodo_id FROM materias_disponibles WHERE id = ?");
                $st->execute([$mdId]);
                $pid = $st->fetchColumn();
                if ($pid === false) throw new ReinscripcionError('La materia de la oferta no existe.');
                $volver = 'admin/reinscripciones.php?tab=oferta&periodo=' . (int)$pid;
                $st = $pdo->prepare("SELECT COUNT(*) FROM reinscripciones_detalle WHERE materia_disponible_id = ?");
                $st->execute([$mdId]);
                if ((int)$st->fetchColumn() > 0) throw new ReinscripcionError('No se puede quitar: ya hay solicitudes con esta materia.');
                $pdo->prepare("DELETE FROM materias_disponibles WHERE id = ?")->execute([$mdId]);
                flash('success', 'Materia retirada de la oferta.');
                redirect($volver);

            case 'cancelar':
                ri_cancelar($pdo, input_int('id', 0));
                flash('success', 'Solicitud cancelada. Los lugares apartados se liberaron.');
                redirect($volver);

            default:
                flash('error', 'Acción no reconocida.');
        }
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('error', ri_mensaje_error($ex));
    }
    redirect($volver);
}

// =====================================================================
// Datos
// =====================================================================
$periodos = $pdo->query("
    SELECT p.*,
           (SELECT COUNT(*) FROM reinscripciones r WHERE r.periodo_id = p.id) AS solicitudes,
           (SELECT COUNT(*) FROM materias_disponibles md WHERE md.periodo_id = p.id) AS ofertadas
    FROM periodos_inscripcion p ORDER BY p.fecha_inicio DESC
")->fetchAll();
$abierto = ri_periodo_abierto($pdo);

function estado_periodo(array $p): array
{
    $hoy = date('Y-m-d H:i:s');
    if (!$p['activo']) return ['Cerrado', 'neutral'];
    if ($hoy < $p['fecha_inicio']) return ['Programado', 'info'];
    if ($hoy > $p['fecha_fin']) return ['Vencido', 'danger'];
    return ['Abierto', 'success'];
}

$tabUrl = static fn(string $t, array $q = []) => base_url('admin/reinscripciones.php?' . http_build_query(['tab' => $t] + $q));

layout_start('Reinscripciones', 'reinscripciones', [
    'subtitle' => $abierto ? 'Periodo abierto: ' . $abierto['nombre'] . ' (hasta el ' . fecha($abierto['fecha_fin']) . ')' : 'No hay un periodo abierto',
    'styles'   => ['css/reinscripcion.css'],
]);
?>
<nav class="tabs" aria-label="Secciones">
    <?php foreach ($tabs as $k => $label): ?>
        <a class="tab<?= $k === $tab ? ' active' : '' ?>" href="<?= e($tabUrl($k)) ?>"<?= $k === $tab ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
</nav>

<?php
// =====================================================================
if ($tab === 'solicitudes'):
    $fPeriodo = input_int('periodo', 0, $_GET);
    $fEstado  = input_str('estado', '', $_GET);
    if (!isset(RI_ESTADOS[$fEstado])) $fEstado = '';
    $where = [];
    $params = [];
    if ($fPeriodo) { $where[] = 'r.periodo_id = ?'; $params[] = $fPeriodo; }
    if ($fEstado !== '') { $where[] = 'r.estado = ?'; $params[] = $fEstado; }
    $sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $st = $pdo->prepare("
        SELECT r.*, u.nombre, u.apellido, u.foto, a.matricula, p.nombre AS periodo,
               (SELECT COUNT(*) FROM reinscripciones_detalle rd WHERE rd.reinscripcion_id = r.id) AS materias,
               (SELECT COALESCE(SUM(rp.monto_pagado), 0) FROM reinscripciones_pagos rp WHERE rp.reinscripcion_id = r.id) AS pagado
        FROM reinscripciones r
        LEFT JOIN usuarios u ON u.id = r.alumno_id
        LEFT JOIN alumnos a ON a.id = r.alumno_id
        LEFT JOIN periodos_inscripcion p ON p.id = r.periodo_id
        $sqlWhere
        ORDER BY r.fecha_solicitud DESC, r.id DESC
    ");
    $st->execute($params);
    $solicitudes = $st->fetchAll();

    $st = $pdo->prepare("
        SELECT SUM(estado = 'pendiente') AS pendientes, SUM(estado = 'pagado') AS pagadas, SUM(estado = 'cancelado') AS canceladas,
               COALESCE(SUM(CASE WHEN estado = 'pagado' THEN monto END), 0) AS recaudado
        FROM reinscripciones r " . ($fPeriodo ? 'WHERE r.periodo_id = ?' : '')
    );
    $st->execute($fPeriodo ? [$fPeriodo] : []);
    $tot = $st->fetch();
    ?>
    <div class="stats">
        <div class="stat"><div class="stat-icon warning"><?= icon('clock') ?></div><div><div class="stat-value"><?= (int)$tot['pendientes'] ?></div><div class="stat-label">Pendientes de pago</div></div></div>
        <div class="stat"><div class="stat-icon"><?= icon('check-circle') ?></div><div><div class="stat-value"><?= (int)$tot['pagadas'] ?></div><div class="stat-label">Pagadas</div></div></div>
        <div class="stat"><div class="stat-icon danger"><?= icon('x') ?></div><div><div class="stat-value"><?= (int)$tot['canceladas'] ?></div><div class="stat-label">Canceladas</div></div></div>
        <div class="stat"><div class="stat-icon info"><?= icon('wallet') ?></div><div><div class="stat-value"><?= e(dinero($tot['recaudado'])) ?></div><div class="stat-label">Recaudado</div></div></div>
    </div>

    <section class="card">
        <div class="card-header">
            <form method="get" class="toolbar">
                <input type="hidden" name="tab" value="solicitudes">
                <label class="sr-only" for="f-periodo">Periodo</label>
                <select class="select" name="periodo" id="f-periodo" data-autosubmit>
                    <option value="0">Todos los periodos</option>
                    <?php foreach ($periodos as $p): ?>
                        <option value="<?= (int)$p['id'] ?>"<?= $fPeriodo === (int)$p['id'] ? ' selected' : '' ?>><?= e($p['nombre']) ?></option>
                    <?php endforeach; ?>
                </select>
                <label class="sr-only" for="f-estado">Estado</label>
                <select class="select" name="estado" id="f-estado" data-autosubmit>
                    <option value="">Todos los estados</option>
                    <?php foreach (RI_ESTADOS as $k => $info): ?>
                        <option value="<?= e($k) ?>"<?= $fEstado === $k ? ' selected' : '' ?>><?= e($info['texto']) ?></option>
                    <?php endforeach; ?>
                </select>
                <noscript><button class="btn btn-secondary btn-sm">Filtrar</button></noscript>
            </form>
            <div class="input-icon"><?= icon('search') ?><input type="search" class="input" placeholder="Buscar folio, alumno o matrícula" data-filter="#tabla-solicitudes" aria-label="Buscar"></div>
        </div>
        <?php if (!$solicitudes): ?>
            <div class="empty"><?= icon('receipt') ?><h3>Sin solicitudes</h3><p>No hay reinscripciones con esos filtros.</p></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table" id="tabla-solicitudes">
                    <thead><tr><th>Folio</th><th>Alumno</th><th>Periodo</th><th class="text-right">Materias</th><th class="text-right">Monto</th><th class="text-right">Pagado</th><th>Fecha límite</th><th>Estado</th><th class="text-right">Acciones</th></tr></thead>
                    <tbody>
                    <?php foreach ($solicitudes as $s):
                        $est = ri_estado($s['estado']);
                        $vencida = $s['estado'] === 'pendiente' && $s['fecha_limite_pago'] && $s['fecha_limite_pago'] < date('Y-m-d'); ?>
                        <tr>
                            <td class="nowrap"><strong><?= e($s['folio']) ?></strong><div class="small muted"><?= e(fecha($s['fecha_solicitud'])) ?></div></td>
                            <td><div class="person"><img class="avatar avatar-sm" src="<?= e(avatar_url($s['foto'])) ?>" alt=""><div><strong><?= e(trim($s['nombre'] . ' ' . $s['apellido'])) ?></strong><span><?= e($s['matricula'] ?? '') ?></span></div></div></td>
                            <td><?= e($s['periodo'] ?? '—') ?></td>
                            <td class="text-right"><?= (int)$s['materias'] ?></td>
                            <td class="text-right nowrap"><?= e(dinero($s['monto'])) ?></td>
                            <td class="text-right nowrap"><?= e(dinero($s['pagado'])) ?></td>
                            <td class="nowrap"><?= e(fecha($s['fecha_limite_pago'])) ?><?= $vencida ? ' ' . badge('Vencida', 'danger') : '' ?></td>
                            <td><?= badge($est['texto'], $est['badge']) ?></td>
                            <td class="actions">
                                <a class="btn btn-secondary btn-sm" href="<?= e(base_url('admin/reinscripcion_detalle.php?id=' . (int)$s['id'])) ?>"><?= icon('eye') ?>Detalle</a>
                                <a class="icon-btn" title="Ver recibo" aria-label="Ver recibo" href="<?= e(base_url('alumno/recibo.php?id=' . (int)$s['id'])) ?>"><?= icon('receipt') ?></a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

<?php
// =====================================================================
elseif ($tab === 'periodos'):
    $editarId = input_int('editar', 0, $_GET);
    $edit = null;
    foreach ($periodos as $p) if ((int)$p['id'] === $editarId) $edit = $p;
    $form = $edit ?? ['id' => 0, 'nombre' => '', 'fecha_inicio' => date('Y-m-d'), 'fecha_fin' => date('Y-m-d', strtotime('+30 days')), 'monto' => '850.00', 'dias_vigencia_pago' => 15, 'activo' => 1];
    ?>
    <div class="grid grid-sidebar">
        <section class="card">
            <div class="card-header"><div><h2><?= icon('calendar') ?>Periodos de reinscripción</h2><p>Solo puede haber un periodo activo a la vez</p></div></div>
            <?php if (!$periodos): ?>
                <div class="empty"><?= icon('calendar') ?><h3>Sin periodos</h3><p>Crea el primer periodo con el formulario.</p></div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Periodo</th><th>Vigencia</th><th class="text-right">Cuota</th><th class="text-right">Solicitudes</th><th>Estado</th><th class="text-right">Acciones</th></tr></thead>
                        <tbody>
                        <?php foreach ($periodos as $p): [$txt, $tipo] = estado_periodo($p); ?>
                            <tr>
                                <td><strong><?= e($p['nombre']) ?></strong><div class="small muted"><?= (int)$p['ofertadas'] ?> materia(s) en oferta &middot; pago en <?= (int)$p['dias_vigencia_pago'] ?> días</div></td>
                                <td class="nowrap"><?= e(fecha($p['fecha_inicio'])) ?> al <?= e(fecha($p['fecha_fin'])) ?></td>
                                <td class="text-right"><?= e(dinero($p['monto'])) ?></td>
                                <td class="text-right"><a href="<?= e($tabUrl('solicitudes', ['periodo' => (int)$p['id']])) ?>"><?= (int)$p['solicitudes'] ?></a></td>
                                <td><?= badge($txt, $tipo) ?></td>
                                <td class="actions">
                                    <a class="icon-btn" title="Editar" aria-label="Editar periodo" href="<?= e($tabUrl('periodos', ['editar' => (int)$p['id']])) ?>"><?= icon('edit') ?></a>
                                    <a class="icon-btn" title="Oferta" aria-label="Ver oferta" href="<?= e($tabUrl('oferta', ['periodo' => (int)$p['id']])) ?>"><?= icon('book') ?></a>
                                    <?php if ($p['activo']): ?>
                                        <form method="post" class="inline-form" data-confirm="¿Cerrar el periodo &quot;<?= e($p['nombre']) ?>&quot;? Los alumnos ya no podrán reinscribirse en él.">
                                            <?= csrf_field() ?><input type="hidden" name="accion" value="cerrar_periodo"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                            <button class="icon-btn danger" title="Cerrar periodo" aria-label="Cerrar periodo"><?= icon('lock') ?></button>
                                        </form>
                                    <?php else: ?>
                                        <form method="post" class="inline-form" data-confirm="¿Activar este periodo? Los demás quedarán inactivos.">
                                            <?= csrf_field() ?><input type="hidden" name="accion" value="activar_periodo"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                            <button class="icon-btn" title="Activar periodo" aria-label="Activar periodo"><?= icon('power') ?></button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="card">
            <div class="card-header"><h2><?= icon($edit ? 'edit' : 'plus') ?><?= $edit ? 'Editar periodo' : 'Nuevo periodo' ?></h2></div>
            <form method="post" class="card-body">
                <?= csrf_field() ?>
                <input type="hidden" name="accion" value="guardar_periodo">
                <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">
                <div class="field"><label for="p-nombre">Nombre</label><input class="input" id="p-nombre" name="nombre" maxlength="100" required value="<?= e($form['nombre']) ?>" placeholder="Reinscripción 2027-1"></div>
                <div class="form-grid">
                    <div class="field"><label for="p-ini">Fecha de inicio</label><input class="input" type="date" id="p-ini" name="fecha_inicio" required value="<?= e(substr((string)$form['fecha_inicio'], 0, 10)) ?>"></div>
                    <div class="field"><label for="p-fin">Fecha de fin</label><input class="input" type="date" id="p-fin" name="fecha_fin" required value="<?= e(substr((string)$form['fecha_fin'], 0, 10)) ?>"></div>
                    <div class="field"><label for="p-monto">Cuota (MXN)</label><input class="input" type="number" id="p-monto" name="monto" min="1" max="100000" step="0.01" required value="<?= e($form['monto']) ?>"></div>
                    <div class="field"><label for="p-dias">Días para pagar</label><input class="input" type="number" id="p-dias" name="dias_vigencia_pago" min="1" max="120" required value="<?= (int)$form['dias_vigencia_pago'] ?>"><span class="hint">Desde la solicitud</span></div>
                </div>
                <label class="check mt"><input type="checkbox" name="activo" value="1"<?= $form['activo'] ? ' checked' : '' ?>> Periodo activo (desactiva los demás)</label>
                <div class="form-actions">
                    <?php if ($edit): ?><a class="btn btn-ghost" href="<?= e($tabUrl('periodos')) ?>">Cancelar</a><?php endif; ?>
                    <button class="btn btn-primary"><?= icon('check') ?><?= $edit ? 'Guardar cambios' : 'Crear periodo' ?></button>
                </div>
            </form>
        </section>
    </div>

<?php
// =====================================================================
elseif ($tab === 'oferta'):
    $pidSel = input_int('periodo', 0, $_GET) ?: (int)($abierto['id'] ?? ($periodos[0]['id'] ?? 0));
    $periodoSel = null;
    foreach ($periodos as $p) if ((int)$p['id'] === $pidSel) $periodoSel = $p;
    $oferta = $periodoSel ? ri_oferta($pdo, $pidSel) : [];
    $publicadas = [];
    foreach ($oferta as $o) $publicadas[(int)$o['grupo_id'] . '-' . (int)$o['materia_id']] = true;
    $combos = $pdo->query("
        SELECT DISTINCT gm.grupo_id, gm.materia_id, g.nombre AS grupo, m.nombre AS materia
        FROM grupo_materias gm JOIN grupos g ON g.id = gm.grupo_id JOIN materias m ON m.id = gm.materia_id
        WHERE m.estado = 1
        ORDER BY g.nombre, m.nombre
    ")->fetchAll();
    $grupos = $pdo->query("SELECT id, nombre FROM grupos ORDER BY nombre")->fetchAll();
    ?>
    <section class="card">
        <div class="card-header">
            <form method="get" class="toolbar">
                <input type="hidden" name="tab" value="oferta">
                <label for="o-periodo" class="label">Periodo</label>
                <select class="select" name="periodo" id="o-periodo" data-autosubmit>
                    <?php foreach ($periodos as $p): ?>
                        <option value="<?= (int)$p['id'] ?>"<?= $pidSel === (int)$p['id'] ? ' selected' : '' ?>><?= e($p['nombre'] . ' (' . estado_periodo($p)[0] . ')') ?></option>
                    <?php endforeach; ?>
                </select>
                <noscript><button class="btn btn-secondary btn-sm">Ver</button></noscript>
            </form>
            <?php if ($periodoSel): ?><span class="muted small"><?= count($oferta) ?> materia(s) publicadas</span><?php endif; ?>
        </div>
        <?php if (!$periodoSel): ?>
            <div class="empty"><?= icon('calendar') ?><h3>Sin periodos</h3><p>Primero <a href="<?= e($tabUrl('periodos')) ?>">crea un periodo</a>.</p></div>
        <?php else: ?>
            <div class="card-body">
                <div class="grid grid-2">
                    <form method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="accion" value="publicar_materia">
                        <input type="hidden" name="periodo_id" value="<?= $pidSel ?>">
                        <h3 class="mb"><?= icon('plus') ?> Publicar una materia</h3>
                        <div class="form-grid">
                            <div class="field full"><label for="o-combo">Grupo y materia</label>
                                <select class="select" id="o-combo" name="grupo_materia" required>
                                    <option value="">Selecciona…</option>
                                    <?php foreach ($combos as $c): $k = (int)$c['grupo_id'] . '-' . (int)$c['materia_id']; ?>
                                        <option value="<?= e($k) ?>"<?= isset($publicadas[$k]) ? ' disabled' : '' ?>><?= e($c['grupo'] . ' — ' . $c['materia'] . (isset($publicadas[$k]) ? ' (publicada)' : '')) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <span class="hint">Maestro, salón y horario se toman de la asignación del grupo.</span>
                            </div>
                            <div class="field"><label for="o-cupo1">Cupo máximo</label><input class="input" type="number" id="o-cupo1" name="cupo_maximo" min="1" max="500" value="30" required></div>
                            <div class="field"><label>&nbsp;</label><button class="btn btn-primary"><?= icon('plus') ?>Publicar</button></div>
                        </div>
                    </form>
                    <form method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="accion" value="publicar_grupo">
                        <input type="hidden" name="periodo_id" value="<?= $pidSel ?>">
                        <h3 class="mb"><?= icon('layers') ?> Publicar todas las materias de un grupo</h3>
                        <div class="form-grid">
                            <div class="field full"><label for="o-grupo">Grupo</label>
                                <select class="select" id="o-grupo" name="grupo_id" required>
                                    <option value="">Selecciona…</option>
                                    <?php foreach ($grupos as $g): ?><option value="<?= (int)$g['id'] ?>"><?= e($g['nombre']) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                            <div class="field"><label for="o-cupo2">Cupo por materia</label><input class="input" type="number" id="o-cupo2" name="cupo_maximo" min="1" max="500" value="30" required></div>
                            <div class="field"><label>&nbsp;</label><button class="btn btn-secondary"><?= icon('layers') ?>Publicar grupo</button></div>
                        </div>
                    </form>
                </div>
            </div>

            <?php if (!$oferta): ?>
                <div class="empty"><?= icon('book') ?><h3>Sin oferta</h3><p>Este periodo aún no tiene materias publicadas.</p></div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Materia</th><th>Grupo</th><th>Maestro</th><th>Horario</th><th>Salón</th><th class="text-right">Apartados</th><th>Cupo máximo</th><th class="text-right">Quitar</th></tr></thead>
                        <tbody>
                        <?php foreach ($oferta as $o): $pct = $o['cupo_maximo'] ? min(100, (int)round($o['cupo_actual'] * 100 / $o['cupo_maximo'])) : 0; ?>
                            <tr>
                                <td><strong><?= e($o['materia']) ?></strong><div class="small muted"><?= e($o['clave']) ?></div></td>
                                <td><?= $o['grupo'] ? e($o['grupo']) : badge('Sin grupo', 'warning') ?></td>
                                <td><?= e($o['maestro'] ?: '—') ?></td>
                                <td><?= e(ri_horario_texto($o['dias'], $o['horario'])) ?></td>
                                <td><?= e($o['salon'] ?: '—') ?></td>
                                <td class="text-right nowrap"><?= (int)$o['cupo_actual'] ?> / <?= (int)$o['cupo_maximo'] ?><div class="progress mt-0" title="<?= $pct ?>%"><span style="width:<?= $pct ?>%"></span></div></td>
                                <td>
                                    <form method="post" class="toolbar">
                                        <?= csrf_field() ?><input type="hidden" name="accion" value="editar_cupo"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
                                        <input class="input input-sm ri-cupo" type="number" name="cupo_maximo" min="<?= max(1, (int)$o['cupo_actual']) ?>" max="500" value="<?= (int)$o['cupo_maximo'] ?>" aria-label="Cupo máximo de <?= e($o['materia']) ?>">
                                        <button class="icon-btn" title="Guardar cupo" aria-label="Guardar cupo"><?= icon('check') ?></button>
                                    </form>
                                </td>
                                <td class="actions">
                                    <?php if ((int)$o['solicitudes'] === 0): ?>
                                        <form method="post" class="inline-form" data-confirm="¿Quitar &quot;<?= e($o['materia']) ?>&quot; de la oferta?">
                                            <?= csrf_field() ?><input type="hidden" name="accion" value="quitar_oferta"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
                                            <button class="icon-btn danger" title="Quitar de la oferta" aria-label="Quitar de la oferta"><?= icon('trash') ?></button>
                                        </form>
                                    <?php else: ?>
                                        <span class="small muted" title="Tiene solicitudes"><?= (int)$o['solicitudes'] ?> sol.</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </section>
<?php endif;

layout_end();
