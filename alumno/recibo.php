<?php
/**
 * Recibo / ficha de pago de una reinscripción.
 *   alumno/recibo.php?id=N        vista imprimible
 *   alumno/recibo.php?id=N&pdf=1  descarga en PDF (dompdf)
 * El alumno solo puede ver sus propios recibos; el administrador puede ver cualquiera.
 */
require_once __DIR__ . '/../includes/layout.php';
require_once APP_ROOT . '/includes/reinscripcion.php';
$user = require_role(['alumno', 'admin']);

$id = input_int('id', 0, $_GET);
$r = $id > 0 ? ri_obtener($pdo, $id) : null;
if (!$r || ($user['rol'] === 'alumno' && (int)$r['alumno_id'] !== $user['id'])) {
    flash('error', 'El recibo solicitado no existe.');
    redirect($user['rol'] === 'admin' ? 'admin/reinscripciones.php' : 'alumno/index.php?pagina=recibos');
}

$detalles = ri_detalles($pdo, $id);
$pagos    = ri_pagos($pdo, $id);
$est      = ri_estado($r['estado']);
$pagado   = (float)$r['pagado'];
$saldo    = max(0.0, round((float)$r['monto'] - $pagado, 2));
$alumnoNombre = trim(($r['nombre'] ?? '') . ' ' . ($r['apellido'] ?? ''));
$referencia = ($r['folio'] ?? '') . ($r['matricula'] ? '-' . $r['matricula'] : '');
$concepto = 'Aportación de reinscripción' . ($r['periodo'] ? ' - ' . $r['periodo'] : '');
$volver = $user['rol'] === 'admin'
    ? base_url('admin/reinscripcion_detalle.php?id=' . $id)
    : base_url('alumno/index.php?pagina=recibos');

// ---------------------------------------------------------------- PDF
if (($_GET['pdf'] ?? '') === '1') {
    require_once APP_ROOT . '/libraries/dompdf/dompdf/autoload.inc.php';
    $logo = APP_ROOT . '/assets/images/logo.jpeg';
    $logoSrc = is_file($logo) ? 'data:image/jpeg;base64,' . base64_encode((string)file_get_contents($logo)) : '';
    $color = ['paid' => '#15803d', 'pending' => '#b45309', 'cancelled' => '#b91c1c'][$est['clase']] ?? '#374151';

    ob_start(); ?>
<!DOCTYPE html>
<html lang="es"><head><meta charset="UTF-8"><title>Recibo <?= e($r['folio']) ?></title>
<style>
    @page { margin: 28px 32px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1f2937; }
    .head { width: 100%; border-bottom: 2px solid #1d5130; padding-bottom: 10px; margin-bottom: 14px; }
    .head td { vertical-align: top; }
    .folio { text-align: right; }
    .folio strong { font-size: 15px; color: #1d5130; }
    h1 { font-size: 15px; margin: 0 0 4px; color: #1d5130; }
    h3 { font-size: 10px; text-transform: uppercase; color: #6b7280; margin: 14px 0 6px; letter-spacing: 1px; }
    .grid { width: 100%; border-collapse: collapse; }
    .grid td { padding: 3px 0; vertical-align: top; width: 50%; }
    .lbl { color: #6b7280; font-size: 9px; display: block; }
    table.t { width: 100%; border-collapse: collapse; }
    table.t th { background: #f3f4f6; text-align: left; font-size: 9px; text-transform: uppercase; padding: 5px 6px; border-bottom: 1px solid #d1d5db; }
    table.t td { padding: 5px 6px; border-bottom: 1px solid #e5e7eb; }
    .right { text-align: right; }
    .total { margin-top: 12px; background: #f2f8f4; padding: 10px 12px; font-size: 14px; font-weight: bold; }
    .stamp { display: inline-block; padding: 6px 14px; border: 2px solid <?= $color ?>; color: <?= $color ?>; font-weight: bold; font-size: 14px; letter-spacing: 2px; }
    .note { margin-top: 16px; font-size: 9px; color: #6b7280; border-top: 1px dashed #d1d5db; padding-top: 8px; }
</style></head>
<body>
    <table class="head"><tr>
        <td><?php if ($logoSrc): ?><img src="<?= $logoSrc ?>" style="max-width:200px;max-height:60px"><?php endif; ?>
            <h1>Ficha de pago de reinscripción</h1><div><?= e(APP_NAME) ?></div></td>
        <td class="folio"><span class="lbl">Folio</span><strong><?= e($r['folio']) ?></strong><br><br><span class="stamp"><?= e($est['sello']) ?></span></td>
    </tr></table>

    <h3>Datos del alumno</h3>
    <table class="grid">
        <tr><td><span class="lbl">Nombre</span><?= e($alumnoNombre) ?></td><td><span class="lbl">Matrícula</span><?= e($r['matricula'] ?? '—') ?></td></tr>
        <tr><td><span class="lbl">Grado / Grupo</span><?= e(($r['grado'] ?? '—') . ' / ' . ($r['grupo'] ?? 'Sin grupo')) ?></td><td><span class="lbl">Correo</span><?= e($r['email'] ?? '') ?></td></tr>
    </table>

    <h3>Datos del pago</h3>
    <table class="grid">
        <tr><td><span class="lbl">Concepto</span><?= e($concepto) ?></td><td><span class="lbl">Referencia de pago</span><?= e($referencia) ?></td></tr>
        <tr><td><span class="lbl">Fecha de emisión</span><?= e(fecha($r['fecha_solicitud'])) ?></td><td><span class="lbl">Fecha límite de pago</span><?= e(fecha($r['fecha_limite_pago'])) ?></td></tr>
        <?php if ($r['estado'] === 'pagado'): ?><tr><td><span class="lbl">Fecha de pago</span><?= e(fecha($r['fecha_pago'])) ?></td><td><span class="lbl">Validado por</span><?= e($r['validador'] ?: '—') ?></td></tr><?php endif; ?>
    </table>

    <h3>Materias solicitadas</h3>
    <table class="t">
        <thead><tr><th>Clave</th><th>Materia</th><th>Grupo</th><th>Horario</th></tr></thead>
        <tbody>
        <?php foreach ($detalles as $d): ?>
            <tr><td><?= e($d['clave']) ?></td><td><?= e($d['materia']) ?></td><td><?= e($d['grupo'] ?? '—') ?></td><td><?= e(ri_horario_texto($d['dias'], $d['horario'])) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$detalles): ?><tr><td colspan="4">Sin materias registradas.</td></tr><?php endif; ?>
        </tbody>
    </table>

    <?php if ($pagos): ?>
        <h3>Pagos registrados</h3>
        <table class="t">
            <thead><tr><th>Fecha</th><th>Método</th><th>Referencia</th><th class="right">Monto</th></tr></thead>
            <tbody>
            <?php foreach ($pagos as $p): ?>
                <tr><td><?= e(fecha($p['fecha_pago'])) ?></td><td><?= e($p['metodo_pago'] ?: '—') ?></td><td><?= e($p['referencia'] ?: '—') ?></td><td class="right"><?= e(dinero($p['monto_pagado'])) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <table class="total" width="100%"><tr>
        <td>Total a pagar</td><td class="right"><?= e(dinero($r['monto'])) ?></td>
    </tr><?php if ($pagado > 0 && $r['estado'] !== 'cancelado'): ?><tr><td style="font-size:11px">Pagado / Saldo</td><td class="right" style="font-size:11px"><?= e(dinero($pagado)) ?> / <?= e(dinero($saldo)) ?></td></tr><?php endif; ?></table>

    <div class="note">
        Presenta esta ficha y tu comprobante en control escolar. La reinscripción queda confirmada únicamente cuando el pago se registra en el sistema.
        Documento generado el <?= e(date('d/m/Y H:i')) ?>.
    </div>
</body></html>
<?php
    $html = (string)ob_get_clean();
    $opciones = new Dompdf\Options();
    $opciones->set('isRemoteEnabled', false);
    $opciones->set('chroot', APP_ROOT);
    $opciones->set('defaultFont', 'DejaVu Sans');
    $pdf = new Dompdf\Dompdf($opciones);
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->setPaper('letter', 'portrait');
    $pdf->render();
    $pdf->stream('recibo-' . preg_replace('/[^A-Za-z0-9\-]/', '', (string)$r['folio']) . '.pdf', ['Attachment' => true]);
    exit;
}

// ---------------------------------------------------------------- HTML
html_head('Recibo ' . ($r['folio'] ?? ''), 'receipt-page', ['css/reinscripcion.css']);
?>
<div class="receipt-toolbar no-print">
    <a class="btn btn-ghost" href="<?= e($volver) ?>"><?= icon('arrow-left') ?>Volver</a>
    <div class="toolbar">
        <button type="button" class="btn btn-secondary" data-print><?= icon('printer') ?>Imprimir</button>
        <a class="btn btn-primary" href="<?= e(base_url('alumno/recibo.php?id=' . $id . '&pdf=1')) ?>"><?= icon('download') ?>Descargar PDF</a>
    </div>
</div>

<article class="receipt">
    <header class="receipt-head">
        <div>
            <img src="<?= e(asset('images/logo.jpeg')) ?>" alt="<?= e(APP_NAME) ?>">
            <h1 class="receipt-title">Ficha de pago de reinscripción</h1>
        </div>
        <div class="receipt-folio">
            <span class="muted small">Folio</span>
            <strong><?= e($r['folio']) ?></strong>
            <div class="mt"><span class="receipt-stamp <?= e($est['clase']) ?>"><?= e($est['sello']) ?></span></div>
        </div>
    </header>

    <section class="receipt-section">
        <h3>Datos del alumno</h3>
        <dl class="dl">
            <div><dt>Nombre</dt><dd><?= e($alumnoNombre) ?></dd></div>
            <div><dt>Matrícula</dt><dd><?= e($r['matricula'] ?? '—') ?></dd></div>
            <div><dt>Grado / Grupo</dt><dd><?= e(($r['grado'] ?? '—') . ' / ' . ($r['grupo'] ?? 'Sin grupo')) ?></dd></div>
            <div><dt>Correo</dt><dd><?= e($r['email'] ?? '') ?></dd></div>
        </dl>
    </section>

    <section class="receipt-section">
        <h3>Datos del pago</h3>
        <dl class="dl">
            <div><dt>Concepto</dt><dd><?= e($concepto) ?></dd></div>
            <div><dt>Referencia de pago</dt><dd><?= e($referencia) ?></dd></div>
            <div><dt>Fecha de emisión</dt><dd><?= e(fecha($r['fecha_solicitud'])) ?></dd></div>
            <div><dt>Fecha límite de pago</dt><dd><?= e(fecha($r['fecha_limite_pago'])) ?></dd></div>
            <?php if ($r['estado'] === 'pagado'): ?>
                <div><dt>Fecha de pago</dt><dd><?= e(fecha($r['fecha_pago'])) ?></dd></div>
                <div><dt>Validado por</dt><dd><?= e($r['validador'] ?: '—') ?></dd></div>
            <?php endif; ?>
        </dl>
    </section>

    <section class="receipt-section">
        <h3>Materias solicitadas</h3>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Clave</th><th>Materia</th><th>Grupo</th><th>Horario</th></tr></thead>
                <tbody>
                <?php foreach ($detalles as $d): ?>
                    <tr><td class="nowrap"><?= e($d['clave']) ?></td><td><?= e($d['materia']) ?></td><td><?= e($d['grupo'] ?? '—') ?></td><td><?= e(ri_horario_texto($d['dias'], $d['horario'])) ?></td></tr>
                <?php endforeach; ?>
                <?php if (!$detalles): ?><tr><td colspan="4" class="muted">Sin materias registradas.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <?php if ($pagos): ?>
    <section class="receipt-section">
        <h3>Pagos registrados</h3>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Fecha</th><th>Método</th><th>Referencia</th><th class="text-right">Monto</th></tr></thead>
                <tbody>
                <?php foreach ($pagos as $p): ?>
                    <tr><td class="nowrap"><?= e(fecha($p['fecha_pago'])) ?></td><td><?= e($p['metodo_pago'] ?: '—') ?></td><td><?= e($p['referencia'] ?: '—') ?></td><td class="text-right"><?= e(dinero($p['monto_pagado'])) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <div class="receipt-total"><span>Total a pagar</span><span><?= e(dinero($r['monto'])) ?></span></div>
    <?php if ($pagado > 0 && $r['estado'] !== 'cancelado'): ?>
        <p class="text-right small mt">Pagado: <?= e(dinero($pagado)) ?> &middot; Saldo: <?= e(dinero($saldo)) ?></p>
    <?php endif; ?>

    <p class="receipt-note">
        Presenta esta ficha y tu comprobante en control escolar. La reinscripción queda confirmada únicamente cuando el pago se registra en el sistema.
        Documento consultado el <?= e(date('d/m/Y H:i')) ?>.
    </p>
</article>
</body>
</html>
