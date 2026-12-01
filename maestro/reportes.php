<?php
/**
 * Reportes del docente: por clase (materia + grupo) y resumen de todas sus clases.
 * Exporta a Excel (CSV UTF-8 con BOM) y PDF (dompdf); también se puede imprimir.
 */
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/_docente.php';
$user = require_role('docente');
$uid = $user['id'];

$vista = ($_GET['vista'] ?? '') === 'resumen' ? 'resumen' : 'clase';
$export = in_array($_GET['export'] ?? '', ['csv', 'pdf'], true) ? $_GET['export'] : null;

$clases = docente_clases($pdo, $uid);
[$clase, $ajena] = clase_solicitada($clases, $_GET);

$docenteNombre = trim($user['nombre'] . ' ' . $user['apellido']);
$generado = date('d/m/Y H:i');

// ---------------------------------------------------------------- Datos
$alumnos = $resumen = $filasResumen = [];
if ($vista === 'clase' && $clase) {
    $alumnos = clase_calificaciones($pdo, (int)$clase['materia_id'], (int)$clase['grupo_id']);
    $resumen = clase_resumen($alumnos);
}
if ($vista === 'resumen') {
    foreach ($clases as $c) {
        $filasResumen[] = $c + clase_resumen(clase_calificaciones($pdo, (int)$c['materia_id'], (int)$c['grupo_id']));
    }
}

function pct(int $parte, int $total): string
{
    return $total > 0 ? number_format($parte * 100 / $total, 1) . '%' : '—';
}

function nombre_archivo(string ...$partes): string
{
    $s = implode('_', $partes);
    $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
                    'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N']);
    $s = preg_replace('/[^A-Za-z0-9_-]+/', '_', $s);
    return trim($s, '_') . '_' . date('Ymd_His');
}

// ---------------------------------------------------------------- Exportaciones
if ($export !== null) {
    if ($vista === 'clase' && !$clase) {
        flash('error', 'Elige una de tus clases para exportar el reporte.');
        redirect('maestro/reportes.php');
    }

    // Filas en común para CSV y PDF
    if ($vista === 'clase') {
        $titulo = 'Calificaciones — ' . clase_label($clase);
        $encabezados = ['Matrícula', 'Alumno'];
        for ($u = 1; $u <= UNIDADES; $u++) $encabezados[] = 'U' . $u;
        array_push($encabezados, 'Promedio', 'Estado');
        $filas = [];
        foreach ($alumnos as $a) {
            $f = [$a['matricula'] ?? '', trim($a['apellido'] . ' ' . $a['nombre'])];
            for ($u = 1; $u <= UNIDADES; $u++) $f[] = $a['u'][$u] === null ? '' : number_format($a['u'][$u], 2, '.', '');
            $f[] = $a['promedio'] === null ? '' : number_format($a['promedio'], 2, '.', '');
            $f[] = $a['estado_texto'];
            $filas[] = $f;
        }
        $archivo = nombre_archivo('calificaciones', $clase['materia'], $clase['grupo']);
    } else {
        $titulo = 'Resumen de clases';
        $encabezados = ['Materia', 'Grupo', 'Alumnos', 'Aprobados', 'Reprobados', 'Sin calificar', 'Promedio del grupo', '% aprobación'];
        $filas = [];
        foreach ($filasResumen as $r) {
            $filas[] = [$r['materia'], $r['grupo'], $r['total'], $r['aprobados'], $r['reprobados'], $r['sin_calificar'],
                $r['promedio'] === null ? '' : number_format($r['promedio'], 2, '.', ''),
                pct($r['aprobados'], $r['aprobados'] + $r['reprobados'])];
        }
        $archivo = nombre_archivo('resumen', $docenteNombre);
    }

    if ($export === 'csv') {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $archivo . '.csv"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, [$titulo]);
        fputcsv($out, ['Docente', $docenteNombre]);
        fputcsv($out, ['Generado', $generado]);
        fputcsv($out, []);
        fputcsv($out, $encabezados);
        foreach ($filas as $f) {
            // Evita inyección de fórmulas al abrir en Excel
            fputcsv($out, array_map(static fn($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, $f));
        }
        if ($vista === 'clase') {
            fputcsv($out, []);
            fputcsv($out, ['Alumnos', $resumen['total']]);
            fputcsv($out, ['Aprobados', $resumen['aprobados']]);
            fputcsv($out, ['Reprobados', $resumen['reprobados']]);
            fputcsv($out, ['Sin calificar', $resumen['sin_calificar']]);
            fputcsv($out, ['Promedio del grupo', $resumen['promedio'] === null ? '' : number_format($resumen['promedio'], 2, '.', '')]);
        }
        fclose($out);
        exit;
    }

    // PDF con dompdf
    $th = '';
    foreach ($encabezados as $i => $h) $th .= '<th' . ($i >= 2 ? ' class="c"' : '') . '>' . e($h) . '</th>';
    $tb = '';
    foreach ($filas as $f) {
        $tb .= '<tr>';
        foreach ($f as $i => $v) {
            $cls = $i >= 2 ? ' class="c"' : '';
            $tb .= '<td' . $cls . '>' . e($v === '' ? '—' : $v) . '</td>';
        }
        $tb .= '</tr>';
    }
    if ($tb === '') $tb = '<tr><td colspan="' . count($encabezados) . '" class="c">Sin datos</td></tr>';
    $pie = '';
    if ($vista === 'clase') {
        $pie = '<p class="res">Alumnos: <b>' . $resumen['total'] . '</b> &nbsp; Aprobados: <b>' . $resumen['aprobados']
             . '</b> &nbsp; Reprobados: <b>' . $resumen['reprobados'] . '</b> &nbsp; Sin calificar: <b>' . $resumen['sin_calificar']
             . '</b> &nbsp; Promedio del grupo: <b>' . e(nota_texto($resumen['promedio'])) . '</b></p>';
    }
    $html = '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><style>
        @page { margin: 28px 32px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111827; }
        h1 { font-size: 15px; color: #1d5130; margin: 0 0 2px; }
        .meta { color: #6b7280; margin: 0 0 12px; }
        table { width: 100%; border-collapse: collapse; }
        th { background: #e4f1e8; color: #1d5130; text-align: left; padding: 5px 6px; border-bottom: 1px solid #9ca3af; }
        td { padding: 4px 6px; border-bottom: 1px solid #e5e7eb; }
        .c { text-align: center; }
        .res { margin-top: 12px; }
        </style></head><body>'
        . '<h1>' . e(APP_NAME) . ' — ' . e($titulo) . '</h1>'
        . '<p class="meta">Docente: ' . e($docenteNombre) . ' &nbsp;·&nbsp; Generado: ' . e($generado)
        . ' &nbsp;·&nbsp; Calificación aprobatoria: ' . e(number_format(CALIFICACION_APROBATORIA, 1)) . '</p>'
        . '<table><thead><tr>' . $th . '</tr></thead><tbody>' . $tb . '</tbody></table>' . $pie
        . '</body></html>';

    try {
        require_once APP_ROOT . '/libraries/dompdf/dompdf/autoload.inc.php';
        $dompdf = new Dompdf\Dompdf(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans']);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('letter', 'landscape');
        $dompdf->render();
        $dompdf->stream($archivo . '.pdf', ['Attachment' => true]);
    } catch (Throwable $ex) {
        error_log('PDF reporte docente: ' . $ex->getMessage());
        flash('error', 'No se pudo generar el PDF. Usa la opción Imprimir o Exportar a Excel.');
        redirect('maestro/reportes.php?' . http_build_query(array_diff_key($_GET, ['export' => 1])));
    }
    exit;
}

// ---------------------------------------------------------------- Vista
$base = ['vista' => $vista];
if ($vista === 'clase' && $clase) {
    $base += ['materia_id' => $clase['materia_id'], 'grupo_id' => $clase['grupo_id']];
}
$urlExport = static fn(string $tipo) => base_url('maestro/reportes.php?' . http_build_query($base + ['export' => $tipo]));
$puedeExportar = $vista === 'resumen' ? (bool)$clases : (bool)$clase;

$acciones = '';
if ($puedeExportar) {
    $acciones = '<a class="btn btn-secondary" href="' . e($urlExport('csv')) . '">' . icon('download') . 'Excel</a>'
              . '<a class="btn btn-secondary" href="' . e($urlExport('pdf')) . '">' . icon('file') . 'PDF</a>'
              . '<button type="button" class="btn btn-primary" data-print>' . icon('printer') . 'Imprimir</button>';
}

$qClase = $clase ? ['materia_id' => $clase['materia_id'], 'grupo_id' => $clase['grupo_id']] : [];

layout_start('Reportes', 'reportes', [
    'subtitle' => $vista === 'resumen' ? 'Resumen de todas tus clases' : ($clase ? clase_label($clase) : 'Reporte por clase'),
    'actions'  => $acciones,
    'styles'   => ['css/docente.css'],
]);
?>
<nav class="tabs no-print" aria-label="Tipo de reporte">
    <a class="tab<?= $vista === 'clase' ? ' active' : '' ?>" href="<?= e(base_url('maestro/reportes.php?' . http_build_query($qClase))) ?>">Por clase</a>
    <a class="tab<?= $vista === 'resumen' ? ' active' : '' ?>" href="<?= e(base_url('maestro/reportes.php?vista=resumen')) ?>">Resumen del docente</a>
</nav>

<?php if (!$clases): ?>
    <section class="card"><div class="empty"><?= icon('chart') ?><h3>Sin clases asignadas</h3><p>No hay datos para generar reportes.</p></div></section>

<?php elseif ($vista === 'resumen'): ?>
    <section class="card">
        <div class="card-header"><div><h2>Resumen de clases</h2><p><?= e($docenteNombre) ?> · Generado el <?= e($generado) ?></p></div></div>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Materia</th><th>Grupo</th><th class="text-center">Alumnos</th><th class="text-center">Aprobados</th><th class="text-center">Reprobados</th><th class="text-center">Sin calificar</th><th class="text-center">Promedio</th><th class="text-center">% aprobación</th><th class="no-print"></th></tr></thead>
                <tbody>
                <?php foreach ($filasResumen as $r): ?>
                    <tr>
                        <td><strong><?= e($r['materia']) ?></strong></td>
                        <td class="nowrap"><?= e($r['grupo']) ?></td>
                        <td class="text-center"><?= (int)$r['total'] ?></td>
                        <td class="text-center"><?= (int)$r['aprobados'] ?></td>
                        <td class="text-center"><?= (int)$r['reprobados'] ?></td>
                        <td class="text-center"><?= (int)$r['sin_calificar'] ?></td>
                        <td class="text-center<?= $r['promedio'] !== null && $r['promedio'] < CALIFICACION_APROBATORIA ? ' nota-baja' : '' ?>"><?= e(nota_texto($r['promedio'])) ?></td>
                        <td class="text-center"><?= e(pct((int)$r['aprobados'], (int)$r['aprobados'] + (int)$r['reprobados'])) ?></td>
                        <td class="actions no-print"><a class="btn btn-secondary btn-sm" href="<?= e(base_url('maestro/reportes.php?' . http_build_query(['materia_id' => $r['materia_id'], 'grupo_id' => $r['grupo_id']]))) ?>"><?= icon('eye') ?>Detalle</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

<?php else: ?>
    <section class="card no-print">
        <div class="card-body">
            <form method="get" class="toolbar">
                <label for="clase" class="label">Clase</label>
                <select id="clase" name="clase" class="select" data-autosubmit style="max-width:420px">
                    <?php if (!$clase): ?><option value="">Elige una clase</option><?php endif; ?>
                    <?php foreach ($clases as $c): $k = clase_key((int)$c['materia_id'], (int)$c['grupo_id']); ?>
                        <option value="<?= e($k) ?>"<?= $clase && $k === clase_key((int)$clase['materia_id'], (int)$clase['grupo_id']) ? ' selected' : '' ?>><?= e(clase_label($c)) ?></option>
                    <?php endforeach; ?>
                </select>
                <noscript><button class="btn btn-secondary">Ver</button></noscript>
            </form>
        </div>
    </section>

    <?php if ($ajena): ?>
        <div class="alert alert-error" role="alert"><?= icon('alert-circle') ?><div>La clase solicitada no existe o no la impartes. Elige una de tus clases.</div></div>
    <?php elseif ($clase): ?>
        <div class="stats">
            <div class="stat"><div class="stat-icon"><?= icon('users') ?></div><div><div class="stat-value"><?= $resumen['total'] ?></div><div class="stat-label">Alumnos</div></div></div>
            <div class="stat"><div class="stat-icon"><?= icon('check-circle') ?></div><div><div class="stat-value"><?= $resumen['aprobados'] ?></div><div class="stat-label">Aprobados</div></div></div>
            <div class="stat"><div class="stat-icon danger"><?= icon('alert-circle') ?></div><div><div class="stat-value"><?= $resumen['reprobados'] ?></div><div class="stat-label">Reprobados</div></div></div>
            <div class="stat"><div class="stat-icon warning"><?= icon('clock') ?></div><div><div class="stat-value"><?= $resumen['sin_calificar'] ?></div><div class="stat-label">Sin calificar</div></div></div>
            <div class="stat"><div class="stat-icon info"><?= icon('award') ?></div><div><div class="stat-value"><?= e(nota_texto($resumen['promedio'])) ?></div><div class="stat-label">Promedio del grupo</div></div></div>
        </div>

        <section class="card">
            <div class="card-header">
                <div><h2><?= e($clase['materia']) ?> — <?= e($clase['grupo']) ?></h2><p><?= e($docenteNombre) ?> · Generado el <?= e($generado) ?></p></div>
                <a class="btn btn-secondary btn-sm no-print" href="<?= e(base_url('maestro/alumnos.php?' . http_build_query($qClase))) ?>"><?= icon('edit') ?>Editar calificaciones</a>
            </div>
            <?php if (!$alumnos): ?>
                <div class="empty"><?= icon('users') ?><h3>Sin alumnos inscritos</h3></div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Matrícula</th><th>Alumno</th><?php for ($u = 1; $u <= UNIDADES; $u++): ?><th class="text-center">U<?= $u ?></th><?php endfor; ?><th class="text-center">Promedio</th><th>Estado</th></tr></thead>
                        <tbody>
                        <?php foreach ($alumnos as $a): ?>
                            <tr>
                                <td class="nowrap"><?= e($a['matricula'] ?: '—') ?></td>
                                <td><strong><?= e(trim($a['apellido'] . ' ' . $a['nombre'])) ?></strong></td>
                                <?php for ($u = 1; $u <= UNIDADES; $u++): $n = $a['u'][$u]; ?>
                                    <td class="text-center<?= $n !== null && $n < CALIFICACION_APROBATORIA ? ' nota-baja' : '' ?>"><?= e(nota_texto($n)) ?></td>
                                <?php endfor; ?>
                                <td class="text-center"><strong><?= e(nota_texto($a['promedio'])) ?></strong></td>
                                <td><?= badge($a['estado_texto'], $a['estado_tipo']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
<?php endif; ?>
<?php layout_end(); ?>
