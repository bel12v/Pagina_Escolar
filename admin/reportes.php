<?php
require_once __DIR__ . '/../includes/layout.php';
require_role('admin');

/**
 * Catálogo de reportes. Cada uno devuelve:
 *   ['titulo', 'descripcion', 'columnas' => [..], 'alinear' => [indice => 'right'], 'filas' => [[..]], 'totales' => [..]|null]
 * Las filas ya vienen sin duplicados (consultas agrupadas o claves únicas).
 */
const REPORTES = [
    'usuarios'        => 'Usuarios por rol',
    'grupos'          => 'Alumnos por grupo',
    'reinscripciones' => 'Reinscripciones',
    'calificaciones'  => 'Calificaciones',
    'listado'         => 'Listado de usuarios',
];

function reporte(PDO $pdo, string $clave): array
{
    switch ($clave) {
        case 'usuarios':
            $filas = [];
            $tot = [0, 0, 0];
            $st = $pdo->query("
                SELECT rol, SUM(estado = 'vigente') AS vigentes, SUM(estado = 'inactivo') AS inactivos, COUNT(*) AS total
                FROM usuarios GROUP BY rol ORDER BY FIELD(rol, 'admin', 'docente', 'alumno')");
            foreach ($st as $r) {
                $filas[] = [ROLES[$r['rol']] ?? $r['rol'], (int)$r['vigentes'], (int)$r['inactivos'], (int)$r['total']];
                $tot[0] += $r['vigentes']; $tot[1] += $r['inactivos']; $tot[2] += $r['total'];
            }
            return ['titulo' => 'Usuarios por rol y estado', 'descripcion' => 'Cuentas registradas en el sistema.',
                'columnas' => ['Rol', 'Vigentes', 'Inactivos', 'Total'], 'alinear' => [1 => 'right', 2 => 'right', 3 => 'right'],
                'filas' => $filas, 'totales' => ['Total', ...$tot]];

        case 'grupos':
            $filas = [];
            $tot = [0, 0, 0];
            $st = $pdo->query("
                SELECT g.nombre, g.grado, g.salon,
                       SUM(u.estado = 'vigente') AS vigentes, SUM(u.estado = 'inactivo') AS inactivos,
                       (SELECT COUNT(DISTINCT gm.materia_id) FROM grupo_materias gm WHERE gm.grupo_id = g.id) AS materias
                FROM grupos g
                LEFT JOIN alumnos a ON a.grupo_id = g.id
                LEFT JOIN usuarios u ON u.id = a.id
                GROUP BY g.id, g.nombre, g.grado, g.salon
                ORDER BY g.grado, g.nombre");
            foreach ($st as $r) {
                $filas[] = [$r['nombre'], $r['grado'] ?? '', $r['salon'] ?? '', (int)$r['materias'], (int)$r['vigentes'], (int)$r['inactivos']];
                $tot[0] += $r['vigentes']; $tot[1] += $r['inactivos'];
            }
            $sin = $pdo->query("
                SELECT SUM(u.estado = 'vigente') AS vigentes, SUM(u.estado = 'inactivo') AS inactivos
                FROM alumnos a JOIN usuarios u ON u.id = a.id WHERE a.grupo_id IS NULL")->fetch();
            if ((int)$sin['vigentes'] + (int)$sin['inactivos'] > 0) {
                $filas[] = ['Sin grupo', '', '', 0, (int)$sin['vigentes'], (int)$sin['inactivos']];
                $tot[0] += $sin['vigentes']; $tot[1] += $sin['inactivos'];
            }
            return ['titulo' => 'Alumnos por grupo', 'descripcion' => 'Alumnos vigentes e inactivos por grupo y materias que imparte cada grupo.',
                'columnas' => ['Grupo', 'Grado', 'Salón', 'Materias', 'Alumnos vigentes', 'Alumnos inactivos'],
                'alinear' => [3 => 'right', 4 => 'right', 5 => 'right'],
                'filas' => $filas, 'totales' => ['Total', '', '', '', (int)$tot[0], (int)$tot[1]]];

        case 'reinscripciones':
            $filas = [];
            $totN = 0; $totM = 0.0;
            $st = $pdo->query("
                SELECT COALESCE(p.nombre, 'Sin periodo') AS periodo, r.estado, COUNT(*) AS solicitudes, SUM(r.monto) AS monto
                FROM reinscripciones r
                LEFT JOIN periodos_inscripcion p ON p.id = r.periodo_id
                GROUP BY r.periodo_id, p.nombre, p.fecha_inicio, r.estado
                ORDER BY p.fecha_inicio DESC, FIELD(r.estado, 'pagado', 'pendiente', 'cancelado')");
            foreach ($st as $r) {
                $filas[] = [$r['periodo'], ucfirst((string)$r['estado']), (int)$r['solicitudes'], dinero($r['monto'])];
                $totN += $r['solicitudes'];
                if ($r['estado'] === 'pagado') $totM += (float)$r['monto'];
            }
            return ['titulo' => 'Reinscripciones por periodo y estado', 'descripcion' => 'Número de solicitudes y montos. El total cobrado considera solo las pagadas.',
                'columnas' => ['Periodo', 'Estado', 'Solicitudes', 'Monto'], 'alinear' => [2 => 'right', 3 => 'right'],
                'filas' => $filas, 'totales' => ['Total', 'Cobrado (pagadas)', $totN, dinero($totM)]];

        case 'calificaciones':
            // Calificaciones por unidad de cada alumno en cada materia
            $notas = [];
            foreach ($pdo->query('SELECT alumno_id, materia_id, calificacion FROM calificaciones') as $c) {
                $notas[$c['alumno_id']][$c['materia_id']][] = $c['calificacion'];
            }
            $st = $pdo->query("
                SELECT am.alumno_id, am.materia_id, g.nombre AS grupo, m.nombre AS materia
                FROM alumno_materias am
                JOIN grupos g ON g.id = am.grupo_id
                JOIN materias m ON m.id = am.materia_id
                ORDER BY g.nombre, m.nombre");
            $agr = [];
            foreach ($st as $r) {
                $k = $r['grupo'] . "\0" . $r['materia'];
                $agr[$k] ??= ['grupo' => $r['grupo'], 'materia' => $r['materia'], 'inscritos' => 0, 'proms' => [], 'aprob' => 0, 'reprob' => 0];
                $agr[$k]['inscritos']++;
                $p = promedio($notas[$r['alumno_id']][$r['materia_id']] ?? []);   // solo unidades capturadas
                if ($p !== null) {
                    $agr[$k]['proms'][] = $p;
                    $p >= CALIFICACION_APROBATORIA ? $agr[$k]['aprob']++ : $agr[$k]['reprob']++;
                }
            }
            $filas = [];
            foreach ($agr as $a) {
                $prom = promedio($a['proms']);
                $filas[] = [$a['grupo'], $a['materia'], $a['inscritos'], count($a['proms']),
                    $prom === null ? '—' : number_format($prom, 2), $a['aprob'], $a['reprob']];
            }
            return ['titulo' => 'Calificaciones por grupo y materia', 'descripcion' => 'Promedio del grupo calculado con las unidades capturadas de cada alumno. Aprobatoria: ' . number_format(CALIFICACION_APROBATORIA, 1) . '.',
                'columnas' => ['Grupo', 'Materia', 'Inscritos', 'Con calificación', 'Promedio', 'Aprobados', 'Reprobados'],
                'alinear' => [2 => 'right', 3 => 'right', 4 => 'right', 5 => 'right', 6 => 'right'],
                'filas' => $filas, 'totales' => null];

        case 'listado':
        default:
            $filas = [];
            $st = $pdo->query('SELECT id, nombre, apellido, email, telefono, rol, estado, fecha_registro FROM usuarios ORDER BY rol, apellido, nombre');
            foreach ($st as $u) {
                $filas[] = [(int)$u['id'], trim($u['nombre'] . ' ' . $u['apellido']), $u['email'], $u['telefono'] ?? '',
                    ROLES[$u['rol']] ?? $u['rol'], ucfirst((string)$u['estado']), fecha($u['fecha_registro'])];
            }
            return ['titulo' => 'Listado de usuarios', 'descripcion' => 'Todas las cuentas del sistema (sin contraseñas).',
                'columnas' => ['ID', 'Nombre', 'Correo', 'Teléfono', 'Rol', 'Estado', 'Registro'], 'alinear' => [0 => 'right'],
                'filas' => $filas, 'totales' => null];
    }
}

$clave = (string)($_GET['r'] ?? 'usuarios');
if (!isset(REPORTES[$clave])) $clave = 'usuarios';
$rep = reporte($pdo, $clave);
$nombreArchivo = 'reporte_' . $clave . '_' . date('Y-m-d');

// ---------- Exportar a Excel (CSV UTF-8 con BOM; se genera en memoria, sin archivos temporales) ----------
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $nombreArchivo . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $limpiar = static function (array $fila): array {
        // Evita que Excel interprete fórmulas (inyección CSV)
        return array_map(static fn($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v, $fila);
    };
    fputcsv($out, $limpiar($rep['columnas']));
    foreach ($rep['filas'] as $f) fputcsv($out, $limpiar($f));
    if ($rep['totales']) fputcsv($out, $limpiar($rep['totales']));
    fclose($out);
    exit;
}

/** Tabla HTML del reporte (se usa en la página y en el PDF). */
function tabla_reporte(array $rep, string $clase = 'table'): string
{
    $al = static fn(int $i) => ($rep['alinear'][$i] ?? '') === 'right' ? ' class="text-right" style="text-align:right"' : '';
    $h = '<table class="' . e($clase) . '"><thead><tr>';
    foreach ($rep['columnas'] as $i => $c) $h .= '<th' . $al($i) . '>' . e($c) . '</th>';
    $h .= '</tr></thead><tbody>';
    if (!$rep['filas']) {
        $h .= '<tr><td colspan="' . count($rep['columnas']) . '" class="text-center muted">Sin datos</td></tr>';
    }
    foreach ($rep['filas'] as $f) {
        $h .= '<tr>';
        foreach ($f as $i => $v) $h .= '<td' . $al($i) . '>' . e($v) . '</td>';
        $h .= '</tr>';
    }
    $h .= '</tbody>';
    if ($rep['totales']) {
        $h .= '<tfoot><tr>';
        foreach ($rep['totales'] as $i => $v) $h .= '<td' . $al($i) . '>' . e($v) . '</td>';
        $h .= '</tr></tfoot>';
    }
    return $h . '</table>';
}

// ---------- Exportar a PDF (dompdf; se envía directo al navegador) ----------
if (($_GET['export'] ?? '') === 'pdf') {
    require_once APP_ROOT . '/libraries/dompdf/dompdf/autoload.inc.php';
    $tmp = sys_get_temp_dir() . '/cobach_dompdf';
    if (!is_dir($tmp)) @mkdir($tmp, 0700, true);
    $opciones = new Dompdf\Options();
    $opciones->set('isRemoteEnabled', false);
    $opciones->set('tempDir', $tmp);
    $opciones->set('fontCache', is_dir($tmp) ? $tmp : sys_get_temp_dir());
    $opciones->set('defaultFont', 'DejaVu Sans');
    $pdf = new Dompdf\Dompdf($opciones);
    $html = '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><style>
        body { font-family: "DejaVu Sans", sans-serif; font-size: 10px; color: #111827; }
        h1 { font-size: 16px; margin: 0 0 2px; color: #1f5f35; }
        p { margin: 0 0 10px; color: #4b5563; }
        table { width: 100%; border-collapse: collapse; }
        th { background: #f3f4f6; text-align: left; font-size: 9px; text-transform: uppercase; }
        th, td { border: 1px solid #d1d5db; padding: 5px 6px; }
        tfoot td { font-weight: bold; background: #f9fafb; }
        .pie { margin-top: 10px; font-size: 8px; color: #6b7280; }
    </style></head><body>'
        . '<h1>' . e(APP_NAME . ' - ' . $rep['titulo']) . '</h1>'
        . '<p>' . e($rep['descripcion']) . '</p>'
        . tabla_reporte($rep, '')
        . '<div class="pie">Generado el ' . e(date('d/m/Y H:i')) . '</div></body></html>';
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->setPaper('letter', count($rep['columnas']) > 5 ? 'landscape' : 'portrait');
    $pdf->render();
    $pdf->stream($nombreArchivo . '.pdf', ['Attachment' => true]);
    exit;
}

// ---------- Vista ----------
$c = $pdo->query("
    SELECT (SELECT COUNT(*) FROM usuarios) AS usuarios,
           (SELECT COUNT(*) FROM usuarios WHERE rol = 'alumno' AND estado = 'vigente') AS alumnos,
           (SELECT COUNT(*) FROM usuarios WHERE rol = 'docente' AND estado = 'vigente') AS docentes,
           (SELECT COUNT(*) FROM reinscripciones WHERE estado = 'pendiente') AS pendientes,
           (SELECT COALESCE(SUM(monto), 0) FROM reinscripciones WHERE estado = 'pagado') AS cobrado
")->fetch();

$url = fn(array $q) => e(base_url('admin/reportes.php?' . http_build_query($q)));

layout_start('Reportes', 'reportes', [
    'subtitle' => 'Estadísticas del plantel para consultar, exportar o imprimir',
    'actions'  => '<a class="btn btn-secondary" href="' . $url(['r' => $clave, 'export' => 'csv']) . '">' . icon('download') . 'Excel</a>'
                . '<a class="btn btn-secondary" href="' . $url(['r' => $clave, 'export' => 'pdf']) . '">' . icon('file') . 'PDF</a>'
                . '<button type="button" class="btn btn-primary" data-print>' . icon('printer') . 'Imprimir</button>',
]);
?>
<div class="stats no-print">
    <div class="stat"><div class="stat-icon"><?= icon('users') ?></div><div><div class="stat-value"><?= (int)$c['usuarios'] ?></div><div class="stat-label">Usuarios registrados</div></div></div>
    <div class="stat"><div class="stat-icon"><?= icon('student') ?></div><div><div class="stat-value"><?= (int)$c['alumnos'] ?></div><div class="stat-label">Alumnos vigentes</div></div></div>
    <div class="stat"><div class="stat-icon info"><?= icon('teacher') ?></div><div><div class="stat-value"><?= (int)$c['docentes'] ?></div><div class="stat-label">Docentes vigentes</div></div></div>
    <div class="stat"><div class="stat-icon warning"><?= icon('wallet') ?></div><div><div class="stat-value"><?= (int)$c['pendientes'] ?></div><div class="stat-label">Pagos pendientes</div></div></div>
    <div class="stat"><div class="stat-icon"><?= icon('receipt') ?></div><div><div class="stat-value"><?= e(dinero($c['cobrado'])) ?></div><div class="stat-label">Total cobrado</div></div></div>
</div>

<nav class="tabs no-print" aria-label="Reportes">
    <?php foreach (REPORTES as $k => $txt): ?>
        <a class="tab<?= $k === $clave ? ' active' : '' ?>" href="<?= $url(['r' => $k]) ?>"<?= $k === $clave ? ' aria-current="page"' : '' ?>><?= e($txt) ?></a>
    <?php endforeach; ?>
</nav>

<section class="card">
    <div class="card-header">
        <div><h2><?= icon('chart') ?> <?= e($rep['titulo']) ?></h2><p><?= e($rep['descripcion']) ?></p></div>
        <span class="muted small"><?= count($rep['filas']) ?> fila(s) &middot; <?= e(date('d/m/Y H:i')) ?></span>
    </div>
    <?php if ($clave === 'listado'): ?>
        <div class="card-body no-print">
            <label class="input-icon"><?= icon('search') ?><input type="search" class="input" placeholder="Filtrar usuarios" data-filter="#tablaReporte" aria-label="Filtrar usuarios"></label>
        </div>
    <?php endif; ?>
    <div class="table-wrap" id="tablaReporte">
        <?= tabla_reporte($rep) ?>
    </div>
</section>
<?php layout_end(); ?>
