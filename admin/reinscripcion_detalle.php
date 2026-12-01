<?php
require_once __DIR__ . '/../includes/layout.php';
require_once APP_ROOT . '/includes/reinscripcion.php';
$user = require_role('admin');

$id = input_int('id', 0, is_post() ? $_POST : $_GET);

if (is_post()) {
    csrf_verify();
    $accion = input_str('accion');
    try {
        if ($accion === 'registrar_pago') {
            $montoS = input_str('monto');
            if (!is_numeric($montoS)) throw new ReinscripcionError('Escribe un monto válido.');
            $res = ri_registrar_pago($pdo, $id, $user['id'], round((float)$montoS, 2), input_str('fecha_pago'), input_str('referencia'), input_str('metodo_pago'));
            if ($res['liquidada']) {
                $msg = 'Pago registrado. La solicitud quedó pagada y el alumno fue inscrito en ' . $res['inscritas'] . ' materia(s).';
                if ($res['sin_grupo']) {
                    $msg .= ' ' . $res['sin_grupo'] . ' materia(s) de la oferta no tienen grupo y deben inscribirse manualmente en "Inscripciones".';
                    flash('warning', $msg);
                } else {
                    flash('success', $msg);
                }
            } else {
                flash('success', 'Pago parcial registrado. Saldo pendiente: ' . dinero($res['saldo']) . '.');
            }
        } elseif ($accion === 'cancelar') {
            ri_cancelar($pdo, $id);
            flash('success', 'Solicitud cancelada. Los lugares apartados se liberaron.');
        } else {
            flash('error', 'Acción no reconocida.');
        }
    } catch (Throwable $ex) {
        flash('error', ri_mensaje_error($ex));
    }
    redirect('admin/reinscripcion_detalle.php?id=' . $id);
}

$r = $id > 0 ? ri_obtener($pdo, $id) : null;
if (!$r) {
    flash('error', 'La solicitud no existe.');
    redirect('admin/reinscripciones.php');
}
$detalles = ri_detalles($pdo, $id);
$pagos    = ri_pagos($pdo, $id);
$est      = ri_estado($r['estado']);
$saldo    = max(0.0, round((float)$r['monto'] - (float)$r['pagado'], 2));
$vencida  = $r['estado'] === 'pendiente' && $r['fecha_limite_pago'] && $r['fecha_limite_pago'] < date('Y-m-d');

layout_start('Solicitud ' . $r['folio'], 'reinscripciones', [
    'subtitle' => trim($r['nombre'] . ' ' . $r['apellido']) . ' · ' . ($r['periodo'] ?? ''),
    'styles'   => ['css/reinscripcion.css'],
    'actions'  => '<a class="btn btn-ghost" href="' . e(base_url('admin/reinscripciones.php')) . '">' . icon('arrow-left') . 'Volver</a>'
                . '<a class="btn btn-secondary" href="' . e(base_url('alumno/recibo.php?id=' . $id)) . '">' . icon('receipt') . 'Ver recibo</a>',
]);
?>
<div class="grid grid-sidebar">
    <div>
        <section class="card">
            <div class="card-header">
                <div class="person">
                    <img class="avatar" src="<?= e(avatar_url($r['foto'])) ?>" alt="">
                    <div><strong><?= e(trim($r['nombre'] . ' ' . $r['apellido'])) ?></strong><span><?= e($r['matricula'] ?? '') ?> · <?= e($r['email'] ?? '') ?></span></div>
                </div>
                <?= badge($est['texto'], $est['badge']) ?>
            </div>
            <div class="card-body">
                <?php if ($vencida): ?>
                    <div class="alert alert-warning" role="status"><?= icon('alert-triangle') ?><div>La fecha límite de pago venció el <?= e(fecha($r['fecha_limite_pago'])) ?>. Puedes registrar el pago o cancelar la solicitud para liberar los lugares.</div></div>
                <?php endif; ?>
                <dl class="dl">
                    <div><dt>Folio</dt><dd><?= e($r['folio']) ?></dd></div>
                    <div><dt>Periodo</dt><dd><?= e($r['periodo'] ?? '—') ?></dd></div>
                    <div><dt>Grado / Grupo actual</dt><dd><?= e(($r['grado'] ?? '—') . ' / ' . ($r['grupo'] ?? 'Sin grupo')) ?></dd></div>
                    <div><dt>Fecha de solicitud</dt><dd><?= e(fecha($r['fecha_solicitud'], 'd/m/Y H:i')) ?></dd></div>
                    <div><dt>Fecha límite de pago</dt><dd><?= e(fecha($r['fecha_limite_pago'])) ?></dd></div>
                    <div><dt>Monto</dt><dd><?= e(dinero($r['monto'])) ?></dd></div>
                    <?php if ($r['estado'] === 'pagado'): ?>
                        <div><dt>Pagada el</dt><dd><?= e(fecha($r['fecha_pago'], 'd/m/Y H:i')) ?></dd></div>
                        <div><dt>Validada por</dt><dd><?= e($r['validador'] ?: '—') ?></dd></div>
                    <?php endif; ?>
                </dl>
            </div>
        </section>

        <section class="card">
            <div class="card-header"><h2><?= icon('book') ?>Materias solicitadas (<?= count($detalles) ?>)</h2></div>
            <?php if (!$detalles): ?>
                <div class="empty"><?= icon('book') ?><h3>Sin materias</h3></div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Materia</th><th>Grupo</th><th>Maestro</th><th>Horario</th><th>Estado</th></tr></thead>
                        <tbody>
                        <?php foreach ($detalles as $d): ?>
                            <tr>
                                <td><strong><?= e($d['materia']) ?></strong><div class="small muted"><?= e($d['clave']) ?></div></td>
                                <td><?= $d['grupo'] ? e($d['grupo']) : badge('Sin grupo', 'warning') ?></td>
                                <td><?= e($d['maestro'] ?: '—') ?></td>
                                <td><?= e(ri_horario_texto($d['dias'], $d['horario'])) ?></td>
                                <td><?= $d['estado'] === 'inscrito' ? badge('Inscrito', 'success') : ($d['estado'] === 'cancelado' ? badge('Cancelada', 'danger') : badge('Apartada', 'warning')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="card">
            <div class="card-header"><h2><?= icon('wallet') ?>Pagos registrados</h2><span class="muted small">Pagado <?= e(dinero($r['pagado'])) ?> de <?= e(dinero($r['monto'])) ?></span></div>
            <?php if (!$pagos): ?>
                <div class="empty"><?= icon('wallet') ?><h3>Sin pagos</h3><p>Aún no se registra ningún pago.</p></div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Fecha</th><th>Método</th><th>Referencia</th><th>Registró</th><th class="text-right">Monto</th></tr></thead>
                        <tbody>
                        <?php foreach ($pagos as $p): ?>
                            <tr>
                                <td class="nowrap"><?= e(fecha($p['fecha_pago'])) ?></td>
                                <td><?= e($p['metodo_pago'] ?: '—') ?></td>
                                <td><?= e($p['referencia'] ?: '—') ?></td>
                                <td><?= e($p['registrador'] ?: '—') ?><div class="small muted"><?= e(fecha($p['fecha_registro'], 'd/m/Y H:i')) ?></div></td>
                                <td class="text-right"><?= e(dinero($p['monto_pagado'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </div>

    <div>
        <?php if ($r['estado'] === 'pendiente'): ?>
            <section class="card">
                <div class="card-header"><div><h2><?= icon('wallet') ?>Registrar pago</h2><p>Saldo pendiente: <strong><?= e(dinero($saldo)) ?></strong></p></div></div>
                <form method="post" class="card-body" data-confirm="¿Registrar este pago? Si cubre el saldo, el alumno quedará inscrito.">
                    <?= csrf_field() ?>
                    <input type="hidden" name="accion" value="registrar_pago">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <div class="field"><label for="pg-monto">Monto</label><input class="input" type="number" id="pg-monto" name="monto" min="0.01" max="<?= e(number_format($saldo, 2, '.', '')) ?>" step="0.01" required value="<?= e(number_format($saldo, 2, '.', '')) ?>"></div>
                    <div class="field"><label for="pg-fecha">Fecha de pago</label><input class="input" type="date" id="pg-fecha" name="fecha_pago" max="<?= e(date('Y-m-d')) ?>" required value="<?= e(date('Y-m-d')) ?>"></div>
                    <div class="field"><label for="pg-metodo">Método</label>
                        <select class="select" id="pg-metodo" name="metodo_pago" required>
                            <?php foreach (RI_METODOS_PAGO as $m): ?><option value="<?= e($m) ?>"><?= e($m) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field"><label for="pg-ref">Referencia o número de operación</label><input class="input" id="pg-ref" name="referencia" maxlength="100" placeholder="Opcional"></div>
                    <button class="btn btn-primary btn-block"><?= icon('check') ?>Registrar pago</button>
                </form>
            </section>

            <section class="card">
                <div class="card-header"><h2><?= icon('alert-triangle') ?>Cancelar solicitud</h2></div>
                <form method="post" class="card-body" data-confirm="¿Cancelar la solicitud <?= e($r['folio']) ?>? Se liberarán los lugares apartados y no se podrá reactivar.">
                    <?= csrf_field() ?>
                    <input type="hidden" name="accion" value="cancelar">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <p class="muted small mb">Libera los lugares apartados en la oferta. Úsalo si el alumno no pagó a tiempo o desistió.</p>
                    <button class="btn btn-danger btn-block"><?= icon('x') ?>Cancelar solicitud</button>
                </form>
            </section>
        <?php else: ?>
            <section class="card">
                <div class="card-body">
                    <div class="empty">
                        <?= icon($r['estado'] === 'pagado' ? 'check-circle' : 'x') ?>
                        <h3><?= e($est['texto']) ?></h3>
                        <p><?= $r['estado'] === 'pagado' ? 'El alumno ya quedó inscrito en sus materias.' : 'Esta solicitud ya no admite cambios.' ?></p>
                    </div>
                </div>
            </section>
        <?php endif; ?>
    </div>
</div>
<?php layout_end(); ?>
