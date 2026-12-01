<?php
require_once __DIR__ . '/../includes/layout.php';
require_once APP_ROOT . '/includes/reinscripcion.php';
$user = require_role('alumno');
$alumnoId = $user['id'];

$paginas = [
    'inicio'         => ['Inicio', 'Tu información escolar'],
    'horario'        => ['Horario', 'Tus clases de la semana'],
    'calificaciones' => ['Calificaciones', 'Calificaciones por unidad y promedio'],
    'reinscripcion'  => ['Reinscripción', 'Elige tus materias del siguiente periodo'],
    'recibos'        => ['Recibos', 'Historial de reinscripciones y fichas de pago'],
];
$pagina = $_GET['pagina'] ?? 'inicio';
if (!is_string($pagina) || !isset($paginas[$pagina])) {
    $pagina = 'inicio';
}

// ---------- Acciones (POST) ----------
if (is_post()) {
    csrf_verify();
    $accion = input_str('accion');
    if ($accion === 'guardar_reinscripcion') {
        $ids = $_POST['materias'] ?? [];
        if (!is_array($ids)) $ids = [];
        try {
            $existe = $pdo->prepare("SELECT 1 FROM alumnos WHERE id = ?");
            $existe->execute([$alumnoId]);
            if (!$existe->fetchColumn()) {
                throw new ReinscripcionError('Tu expediente de alumno no está completo. Acude a control escolar.');
            }
            $res = ri_guardar_solicitud($pdo, $alumnoId, $ids);
            flash('success', $res['nueva']
                ? 'Tu solicitud de reinscripción quedó registrada. Descarga tu ficha y realiza el pago antes de la fecha límite.'
                : 'Tu selección de materias se actualizó. El monto y la fecha límite de pago no cambian.');
        } catch (Throwable $ex) {
            flash('error', ri_mensaje_error($ex));
        }
    }
    redirect('alumno/index.php?pagina=reinscripcion');
}

// ---------- Datos comunes ----------
$st = $pdo->prepare("
    SELECT u.id, u.nombre, u.apellido, u.email, u.telefono, u.foto, u.fecha_nacimiento,
           a.matricula, a.grado, a.grupo_id, g.nombre AS grupo, g.salon AS grupo_salon
    FROM usuarios u
    LEFT JOIN alumnos a ON a.id = u.id
    LEFT JOIN grupos g ON g.id = a.grupo_id
    WHERE u.id = ?
");
$st->execute([$alumnoId]);
$alumno = $st->fetch();

/** Materias inscritas con calificaciones por unidad. */
function alumno_materias(PDO $pdo, int $alumnoId): array
{
    $st = $pdo->prepare("
        SELECT m.id, m.nombre, m.clave, g.nombre AS grupo,
               MAX(CASE WHEN c.unidad = 1 THEN c.calificacion END) AS u1,
               MAX(CASE WHEN c.unidad = 2 THEN c.calificacion END) AS u2,
               MAX(CASE WHEN c.unidad = 3 THEN c.calificacion END) AS u3,
               MAX(CASE WHEN c.unidad = 4 THEN c.calificacion END) AS u4,
               MAX(CASE WHEN c.unidad = 5 THEN c.calificacion END) AS u5,
               MAX(CASE WHEN c.unidad = 6 THEN c.calificacion END) AS u6
        FROM alumno_materias am
        JOIN materias m ON m.id = am.materia_id
        LEFT JOIN grupos g ON g.id = am.grupo_id
        LEFT JOIN calificaciones c ON c.alumno_id = am.alumno_id AND c.materia_id = am.materia_id
        WHERE am.alumno_id = ?
        GROUP BY am.id, m.id, m.nombre, m.clave, g.nombre
        ORDER BY m.nombre
    ");
    $st->execute([$alumnoId]);
    $filas = $st->fetchAll();
    foreach ($filas as &$f) {
        $notas = [$f['u1'], $f['u2'], $f['u3'], $f['u4'], $f['u5'], $f['u6']];
        $f['promedio'] = promedio($notas);
        $capturadas = count(array_filter($notas, static fn($n) => $n !== null));
        if ($capturadas < 6) {
            $f['estado'] = ['En curso', 'info'];
        } elseif ($f['promedio'] >= CALIFICACION_APROBATORIA) {
            $f['estado'] = ['Aprobado', 'success'];
        } else {
            $f['estado'] = ['Reprobado', 'danger'];
        }
    }
    unset($f);
    return $filas;
}

function nota(mixed $n): string
{
    return $n === null ? '—' : number_format((float)$n, 1);
}

/** Resumen visual del estado de una solicitud. */
function tarjeta_solicitud(array $sol, array $detalles): void
{
    $est = ri_estado($sol['estado']);
    ?>
    <section class="card">
        <div class="card-header">
            <div>
                <h2><?= icon('receipt') ?>Solicitud <?= e($sol['folio']) ?></h2>
                <p><?= e($sol['periodo']) ?></p>
            </div>
            <?= badge($est['texto'], $est['badge']) ?>
        </div>
        <div class="card-body">
            <?php if ($sol['estado'] === 'pendiente'): ?>
                <div class="alert alert-warning" role="status"><?= icon('alert-triangle') ?><div>
                    Realiza tu pago de <strong><?= e(dinero($sol['monto'])) ?></strong> a más tardar el <strong><?= e(fecha($sol['fecha_limite_pago'])) ?></strong>
                    y entrega tu comprobante en control escolar. Quedarás inscrito cuando se registre tu pago.
                </div></div>
            <?php elseif ($sol['estado'] === 'pagado'): ?>
                <div class="alert alert-success" role="status"><?= icon('check-circle') ?><div>
                    Pago registrado el <?= e(fecha($sol['fecha_pago'])) ?>. Ya estás inscrito en las materias de esta solicitud.
                </div></div>
            <?php else: ?>
                <div class="alert alert-error" role="status"><?= icon('alert-circle') ?><div>
                    Esta solicitud fue cancelada y sus lugares se liberaron. Si es un error, acude a control escolar.
                </div></div>
            <?php endif; ?>
            <dl class="dl mb">
                <div><dt>Fecha de solicitud</dt><dd><?= e(fecha($sol['fecha_solicitud'])) ?></dd></div>
                <div><dt>Fecha límite de pago</dt><dd><?= e(fecha($sol['fecha_limite_pago'])) ?></dd></div>
                <div><dt>Monto</dt><dd><?= e(dinero($sol['monto'])) ?></dd></div>
                <div><dt>Materias</dt><dd><?= count($detalles) ?></dd></div>
            </dl>
            <?php if ($detalles): ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Materia</th><th>Grupo</th><th>Maestro</th><th>Horario</th><th>Estado</th></tr></thead>
                        <tbody>
                        <?php foreach ($detalles as $d): ?>
                            <tr>
                                <td><strong><?= e($d['materia']) ?></strong><div class="small muted"><?= e($d['clave']) ?></div></td>
                                <td><?= e($d['grupo'] ?? '—') ?></td>
                                <td><?= e($d['maestro'] ?: '—') ?></td>
                                <td><?= e(ri_horario_texto($d['dias'], $d['horario'])) ?></td>
                                <td><?= $d['estado'] === 'inscrito' ? badge('Inscrito', 'success') : ($d['estado'] === 'cancelado' ? badge('Cancelada', 'danger') : badge('Apartada', 'warning')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <div class="card-footer">
            <a class="btn btn-secondary" href="<?= e(base_url('alumno/recibo.php?id=' . (int)$sol['id'])) ?>"><?= icon('receipt') ?>Ver recibo</a>
            <a class="btn btn-ghost" href="<?= e(base_url('alumno/recibo.php?id=' . (int)$sol['id'] . '&pdf=1')) ?>"><?= icon('download') ?>Descargar PDF</a>
        </div>
    </section>
    <?php
}

[$titulo, $subtitulo] = $paginas[$pagina];
$opts = ['subtitle' => $subtitulo, 'styles' => ['css/reinscripcion.css']];
layout_start($titulo, $pagina, $opts);

if (!$alumno || $alumno['matricula'] === null): ?>
    <div class="alert alert-warning" role="status"><?= icon('alert-triangle') ?><div>Tu expediente de alumno no está completo (sin matrícula). Acude a control escolar.</div></div>
<?php endif;

// =====================================================================
if ($pagina === 'inicio'):
    $materias = alumno_materias($pdo, $alumnoId);
    $promGeneral = promedio(array_column($materias, 'promedio'));
    $st = $pdo->prepare("
        SELECT r.*, p.nombre AS periodo FROM reinscripciones r
        LEFT JOIN periodos_inscripcion p ON p.id = r.periodo_id
        WHERE r.alumno_id = ? ORDER BY r.fecha_solicitud DESC, r.id DESC LIMIT 1
    ");
    $st->execute([$alumnoId]);
    $ultima = $st->fetch();
    $periodo = ri_periodo_abierto($pdo);
    $yaSolicito = false;
    if ($periodo && $ultima && (int)$ultima['periodo_id'] === (int)$periodo['id']) $yaSolicito = true;
    ?>
    <section class="card">
        <div class="card-body">
            <div class="profile-head">
                <img class="avatar avatar-lg" src="<?= e(avatar_url($alumno['foto'] ?? null)) ?>" alt="Foto de perfil">
                <div>
                    <h2><?= e(trim(($alumno['nombre'] ?? '') . ' ' . ($alumno['apellido'] ?? ''))) ?></h2>
                    <p class="muted">Matrícula <?= e($alumno['matricula'] ?? '—') ?></p>
                </div>
            </div>
            <dl class="dl mt">
                <div><dt>Grado</dt><dd><?= e($alumno['grado'] ?: 'No asignado') ?></dd></div>
                <div><dt>Grupo</dt><dd><?= e($alumno['grupo'] ?? 'Sin grupo asignado') ?></dd></div>
                <div><dt>Correo</dt><dd><?= e($alumno['email'] ?? '') ?></dd></div>
                <div><dt>Teléfono</dt><dd><?= e($alumno['telefono'] ?: 'No registrado') ?></dd></div>
            </dl>
        </div>
    </section>

    <div class="stats">
        <div class="stat"><div class="stat-icon"><?= icon('book') ?></div><div><div class="stat-value"><?= count($materias) ?></div><div class="stat-label">Materias cursando</div></div></div>
        <div class="stat"><div class="stat-icon info"><?= icon('chart') ?></div><div><div class="stat-value"><?= $promGeneral === null ? '—' : e(number_format($promGeneral, 2)) ?></div><div class="stat-label">Promedio general</div></div></div>
        <div class="stat">
            <?php if ($ultima): $est = ri_estado($ultima['estado']); ?>
                <div class="stat-icon <?= $ultima['estado'] === 'pagado' ? '' : ($ultima['estado'] === 'pendiente' ? 'warning' : 'danger') ?>"><?= icon('wallet') ?></div>
                <div><div class="stat-value stat-text"><?= e($est['texto']) ?></div><div class="stat-label">Reinscripción <?= e($ultima['periodo'] ?? '') ?></div></div>
            <?php else: ?>
                <div class="stat-icon warning"><?= icon('wallet') ?></div>
                <div><div class="stat-value stat-text">Sin solicitud</div><div class="stat-label">Reinscripción</div></div>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($periodo && !$yaSolicito): ?>
        <div class="alert alert-info" role="status"><?= icon('info') ?><div>
            El periodo <strong><?= e($periodo['nombre']) ?></strong> está abierto hasta el <?= e(fecha($periodo['fecha_fin'])) ?>.
            <a href="<?= e(base_url('alumno/index.php?pagina=reinscripcion')) ?>">Reinscríbete ahora</a>.
        </div></div>
    <?php elseif ($ultima && $ultima['estado'] === 'pendiente'): ?>
        <div class="alert alert-warning" role="status"><?= icon('alert-triangle') ?><div>
            Tienes un pago pendiente de <?= e(dinero($ultima['monto'])) ?> con fecha límite <?= e(fecha($ultima['fecha_limite_pago'])) ?>.
            <a href="<?= e(base_url('alumno/recibo.php?id=' . (int)$ultima['id'])) ?>">Ver ficha de pago</a>.
        </div></div>
    <?php endif; ?>

    <section class="card">
        <div class="card-header">
            <div><h2>Mis materias</h2><p>Promedio de las unidades capturadas</p></div>
            <a class="btn btn-secondary btn-sm" href="<?= e(base_url('alumno/index.php?pagina=calificaciones')) ?>">Ver calificaciones</a>
        </div>
        <?php if (!$materias): ?>
            <div class="empty"><?= icon('book') ?><h3>Sin materias</h3><p>Aún no estás inscrito en ninguna materia.</p></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Materia</th><th>Grupo</th><th class="text-right">Promedio</th><th>Estado</th></tr></thead>
                    <tbody>
                    <?php foreach ($materias as $m): ?>
                        <tr>
                            <td><strong><?= e($m['nombre']) ?></strong></td>
                            <td><?= e($m['grupo'] ?? '—') ?></td>
                            <td class="text-right"><?= $m['promedio'] === null ? '—' : e(number_format($m['promedio'], 2)) ?></td>
                            <td><?= badge($m['estado'][0], $m['estado'][1]) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

<?php
// =====================================================================
elseif ($pagina === 'horario'):
    $st = $pdo->prepare("
        SELECT DISTINCT m.nombre AS materia, gm.dia, gm.hora_inicio, gm.hora_fin, gm.salon, g.nombre AS grupo,
               CONCAT_WS(' ', ma.nombre, ma.apellido) AS maestro
        FROM alumno_materias am
        JOIN grupo_materias gm ON gm.materia_id = am.materia_id AND gm.grupo_id = am.grupo_id
        JOIN materias m ON m.id = gm.materia_id
        JOIN grupos g ON g.id = gm.grupo_id
        LEFT JOIN usuarios ma ON ma.id = gm.maestro_id
        WHERE am.alumno_id = ?
        ORDER BY FIELD(gm.dia, 'Lunes','Martes','Miércoles','Jueves','Viernes'), gm.hora_inicio, m.nombre
    ");
    $st->execute([$alumnoId]);
    $porDia = [];
    foreach ($st->fetchAll() as $h) {
        $porDia[$h['dia'] ?: 'Sin día'][] = $h;
    }
    ?>
    <section class="card">
        <div class="card-header">
            <div><h2><?= icon('calendar') ?>Horario semanal</h2><p><?= e($alumno['grupo'] ? 'Grupo ' . $alumno['grupo'] : 'Sin grupo asignado') ?></p></div>
            <button type="button" class="btn btn-secondary btn-sm no-print" data-print><?= icon('printer') ?>Imprimir</button>
        </div>
        <?php if (!$porDia): ?>
            <div class="empty"><?= icon('calendar') ?><h3>Sin horario</h3><p>Aún no tienes clases asignadas.</p></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Día</th><th>Hora</th><th>Materia</th><th>Maestro</th><th>Salón</th></tr></thead>
                    <tbody>
                    <?php foreach ($porDia as $dia => $clases): foreach ($clases as $i => $h): ?>
                        <tr>
                            <td class="schedule-day nowrap"><?= $i === 0 ? e($dia) : '' ?></td>
                            <td class="nowrap"><?= e(substr((string)$h['hora_inicio'], 0, 5) . ' - ' . substr((string)$h['hora_fin'], 0, 5)) ?></td>
                            <td><strong><?= e($h['materia']) ?></strong><div class="small muted"><?= e($h['grupo']) ?></div></td>
                            <td><?= e($h['maestro'] ?: '—') ?></td>
                            <td><?= e($h['salon'] ?: '—') ?></td>
                        </tr>
                    <?php endforeach; endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

<?php
// =====================================================================
elseif ($pagina === 'calificaciones'):
    $materias = alumno_materias($pdo, $alumnoId);
    $promGeneral = promedio(array_column($materias, 'promedio'));
    ?>
    <section class="card">
        <div class="card-header">
            <div><h2><?= icon('chart') ?>Calificaciones por unidad</h2><p>Aprobatoria: <?= e(number_format(CALIFICACION_APROBATORIA, 1)) ?>. El promedio considera solo las unidades capturadas.</p></div>
            <button type="button" class="btn btn-secondary btn-sm no-print" data-print><?= icon('printer') ?>Imprimir</button>
        </div>
        <?php if (!$materias): ?>
            <div class="empty"><?= icon('chart') ?><h3>Sin calificaciones</h3><p>Aún no estás inscrito en materias.</p></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Materia</th><th>Grupo</th><th class="text-center">U1</th><th class="text-center">U2</th><th class="text-center">U3</th><th class="text-center">U4</th><th class="text-center">U5</th><th class="text-center">U6</th><th class="text-right">Promedio</th><th>Estado</th></tr></thead>
                    <tbody>
                    <?php foreach ($materias as $m): ?>
                        <tr>
                            <td><strong><?= e($m['nombre']) ?></strong><div class="small muted"><?= e($m['clave']) ?></div></td>
                            <td><?= e($m['grupo'] ?? '—') ?></td>
                            <?php foreach (['u1', 'u2', 'u3', 'u4', 'u5', 'u6'] as $u): ?>
                                <td class="text-center<?= $m[$u] !== null && (float)$m[$u] < CALIFICACION_APROBATORIA ? ' nota-baja' : '' ?>"><?= e(nota($m[$u])) ?></td>
                            <?php endforeach; ?>
                            <td class="text-right"><strong><?= $m['promedio'] === null ? '—' : e(number_format($m['promedio'], 2)) ?></strong></td>
                            <td><?= badge($m['estado'][0], $m['estado'][1]) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="8">Promedio general</td>
                            <td class="text-right"><?= $promGeneral === null ? '—' : e(number_format($promGeneral, 2)) ?></td>
                            <td><?php if ($promGeneral !== null) echo $promGeneral >= CALIFICACION_APROBATORIA ? badge('Aprobatorio', 'success') : badge('No aprobatorio', 'danger'); ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php endif; ?>
    </section>

<?php
// =====================================================================
elseif ($pagina === 'reinscripcion'):
    $periodo = ri_periodo_abierto($pdo);
    $solicitud = null;
    if ($periodo) {
        $st = $pdo->prepare("SELECT id FROM reinscripciones WHERE alumno_id = ? AND periodo_id = ?");
        $st->execute([$alumnoId, $periodo['id']]);
    } else {
        $st = $pdo->prepare("SELECT id FROM reinscripciones WHERE alumno_id = ? ORDER BY fecha_solicitud DESC, id DESC LIMIT 1");
        $st->execute([$alumnoId]);
    }
    $rid = $st->fetchColumn();
    if ($rid) $solicitud = ri_obtener($pdo, (int)$rid);
    $detalles = $solicitud ? ri_detalles($pdo, (int)$solicitud['id']) : [];

    if (!$periodo):
        $ref = ri_periodo_referencia($pdo); ?>
        <section class="card">
            <div class="card-body">
                <div class="empty">
                    <?= icon('calendar') ?>
                    <h3>No hay un periodo de reinscripción abierto</h3>
                    <?php if ($ref['proximo']): ?>
                        <p>El próximo periodo, <strong><?= e($ref['proximo']['nombre']) ?></strong>, abre el <?= e(fecha($ref['proximo']['fecha_inicio'])) ?> y cierra el <?= e(fecha($ref['proximo']['fecha_fin'])) ?>.</p>
                    <?php elseif ($ref['ultimo']): ?>
                        <p>El último periodo, <strong><?= e($ref['ultimo']['nombre']) ?></strong>, estuvo abierto del <?= e(fecha($ref['ultimo']['fecha_inicio'])) ?> al <?= e(fecha($ref['ultimo']['fecha_fin'])) ?>. Espera el aviso de control escolar.</p>
                    <?php else: ?>
                        <p>Control escolar publicará las fechas próximamente.</p>
                    <?php endif; ?>
                </div>
            </div>
        </section>
        <?php if ($solicitud) tarjeta_solicitud($solicitud, $detalles); ?>
    <?php else:
        $editable = !$solicitud || $solicitud['estado'] === 'pendiente';
        if ($solicitud) tarjeta_solicitud($solicitud, $detalles);
        if ($editable):
            $oferta = ri_oferta($pdo, (int)$periodo['id']);
            $elegidas = array_map('intval', array_column($detalles, 'materia_disponible_id'));
            $grupos = [];
            foreach ($oferta as $o) $grupos[$o['grupo'] ?? 'Sin grupo'][] = $o;
            ?>
            <section class="card">
                <div class="card-header">
                    <div>
                        <h2><?= icon('user-check') ?><?= $solicitud ? 'Modificar mis materias' : 'Elige tus materias' ?></h2>
                        <p><?= e($periodo['nombre']) ?>: del <?= e(fecha($periodo['fecha_inicio'])) ?> al <?= e(fecha($periodo['fecha_fin'])) ?>. Cuota: <strong><?= e(dinero($periodo['monto'])) ?></strong> (plazo de pago: <?= (int)$periodo['dias_vigencia_pago'] ?> días).</p>
                    </div>
                </div>
                <?php if (!$oferta): ?>
                    <div class="empty"><?= icon('book') ?><h3>Aún no hay oferta publicada</h3><p>Control escolar todavía no publica las materias de este periodo. Vuelve a consultar más tarde.</p></div>
                <?php else: ?>
                <form method="post" data-confirm="<?= $solicitud ? '¿Guardar los cambios en tu selección de materias?' : '¿Confirmas tu solicitud de reinscripción con las materias seleccionadas?' ?>" id="form-reinscripcion">
                    <?= csrf_field() ?>
                    <input type="hidden" name="accion" value="guardar_reinscripcion">
                    <div class="card-body">
                        <p class="muted small">Elige cada materia en un solo grupo. Los lugares se apartan al enviar y se confirman cuando control escolar registra tu pago.</p>
                    </div>
                    <?php foreach ($grupos as $nombreGrupo => $items): ?>
                        <div class="card-body ri-grupo">
                            <div class="toolbar">
                                <h3 class="ri-grupo-titulo"><?= icon('layers') ?> Grupo <?= e($nombreGrupo) ?></h3>
                                <button type="button" class="btn btn-ghost btn-sm" data-elegir-grupo="<?= e($nombreGrupo) ?>"><?= icon('check') ?>Elegir todo el grupo</button>
                            </div>
                        </div>
                        <div class="table-wrap">
                            <table class="table">
                                <thead><tr><th class="ri-col-check"><span class="sr-only">Elegir</span></th><th>Materia</th><th>Maestro</th><th>Horario</th><th>Salón</th><th class="text-right">Lugares</th></tr></thead>
                                <tbody>
                                <?php foreach ($items as $o):
                                    $mio = in_array((int)$o['id'], $elegidas, true);
                                    $lleno = (int)$o['disponibles'] <= 0 && !$mio; ?>
                                    <tr>
                                        <td>
                                            <input type="checkbox" name="materias[]" value="<?= (int)$o['id'] ?>"
                                                   id="md<?= (int)$o['id'] ?>" data-materia="<?= (int)$o['materia_id'] ?>" data-grupo="<?= e($nombreGrupo) ?>"
                                                   <?= $mio ? 'checked' : '' ?> <?= $lleno ? 'disabled' : '' ?>>
                                        </td>
                                        <td><label for="md<?= (int)$o['id'] ?>"><strong><?= e($o['materia']) ?></strong></label><div class="small muted"><?= e($o['clave']) ?></div></td>
                                        <td><?= e($o['maestro'] ?: 'Por asignar') ?></td>
                                        <td><?= e(ri_horario_texto($o['dias'], $o['horario'])) ?></td>
                                        <td><?= e($o['salon'] ?: '—') ?></td>
                                        <td class="text-right nowrap"><?= $lleno ? badge('Lleno', 'danger') : e((int)$o['disponibles'] . ' de ' . (int)$o['cupo_maximo']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endforeach; ?>
                    <div class="card-footer ri-resumen">
                        <span><strong id="ri-contador"><?= count($elegidas) ?></strong> materia(s) seleccionada(s). Total a pagar: <strong><?= e(dinero($solicitud['monto'] ?? $periodo['monto'])) ?></strong></span>
                        <button type="submit" class="btn btn-primary"><?= icon('check') ?><?= $solicitud ? 'Guardar cambios' : 'Solicitar reinscripción' ?></button>
                    </div>
                </form>
                <script src="<?= e(asset('js/reinscripcion.js')) ?>" defer></script>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    <?php endif; ?>

<?php
// =====================================================================
elseif ($pagina === 'recibos'):
    $st = $pdo->prepare("
        SELECT r.*, p.nombre AS periodo,
               (SELECT COUNT(*) FROM reinscripciones_detalle rd WHERE rd.reinscripcion_id = r.id) AS materias
        FROM reinscripciones r
        LEFT JOIN periodos_inscripcion p ON p.id = r.periodo_id
        WHERE r.alumno_id = ?
        ORDER BY r.fecha_solicitud DESC, r.id DESC
    ");
    $st->execute([$alumnoId]);
    $recibos = $st->fetchAll();
    ?>
    <section class="card">
        <div class="card-header"><div><h2><?= icon('receipt') ?>Mis recibos</h2><p>Fichas de pago de todas tus reinscripciones</p></div></div>
        <?php if (!$recibos): ?>
            <div class="empty"><?= icon('receipt') ?><h3>Sin recibos</h3><p>Cuando solicites una reinscripción aquí aparecerá tu ficha de pago.</p></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Folio</th><th>Periodo</th><th>Emisión</th><th>Fecha límite</th><th class="text-right">Materias</th><th class="text-right">Monto</th><th>Estado</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($recibos as $r): $est = ri_estado($r['estado']); ?>
                        <tr>
                            <td class="nowrap"><strong><?= e($r['folio']) ?></strong></td>
                            <td><?= e($r['periodo'] ?? '—') ?></td>
                            <td class="nowrap"><?= e(fecha($r['fecha_solicitud'])) ?></td>
                            <td class="nowrap"><?= e(fecha($r['fecha_limite_pago'])) ?></td>
                            <td class="text-right"><?= (int)$r['materias'] ?></td>
                            <td class="text-right"><?= e(dinero($r['monto'])) ?></td>
                            <td><?= badge($est['texto'], $est['badge']) ?></td>
                            <td class="actions">
                                <a class="btn btn-secondary btn-sm" href="<?= e(base_url('alumno/recibo.php?id=' . (int)$r['id'])) ?>"><?= icon('eye') ?>Ver</a>
                                <a class="icon-btn" title="Descargar PDF" aria-label="Descargar PDF" href="<?= e(base_url('alumno/recibo.php?id=' . (int)$r['id'] . '&pdf=1')) ?>"><?= icon('download') ?></a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
<?php endif;

layout_end();
