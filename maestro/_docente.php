<?php
/**
 * Utilidades del panel del docente (las usan index, horario, alumnos y reportes).
 * Una "clase" es el par (materia, grupo) que el docente imparte según grupo_materias.
 * grupo_materias tiene una fila por sesión (día), por eso aquí se agrupa por (materia, grupo).
 */

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/layout.php';

const UNIDADES = 6;
const DIAS_SEMANA = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'];

/** Clases (materia + grupo) del docente, sin duplicados, con nº de sesiones y alumnos inscritos. */
function docente_clases(PDO $pdo, int $docenteId): array
{
    $st = $pdo->prepare("
        SELECT gm.materia_id, gm.grupo_id, m.nombre AS materia, m.clave, g.nombre AS grupo, g.grado,
               COUNT(*) AS sesiones,
               GROUP_CONCAT(DISTINCT gm.salon ORDER BY gm.salon SEPARATOR ', ') AS salones,
               (SELECT COUNT(*) FROM alumno_materias am
                 WHERE am.materia_id = gm.materia_id AND am.grupo_id = gm.grupo_id) AS alumnos
        FROM grupo_materias gm
        JOIN materias m ON m.id = gm.materia_id
        JOIN grupos g   ON g.id = gm.grupo_id
        WHERE gm.maestro_id = ?
        GROUP BY gm.materia_id, gm.grupo_id, m.nombre, m.clave, g.nombre, g.grado
        ORDER BY m.nombre, g.nombre
    ");
    $st->execute([$docenteId]);
    return $st->fetchAll();
}

function clase_key(int $materiaId, int $grupoId): string
{
    return $materiaId . '-' . $grupoId;
}

/** Etiqueta legible de una clase. */
function clase_label(array $c): string
{
    return $c['materia'] . ' — ' . $c['grupo'];
}

/**
 * Clase pedida en la URL (?clase=M-G o ?materia_id=M&grupo_id=G) validada contra las del docente.
 * Devuelve [clase|null, solicitadaPeroAjena(bool)]. Sin parámetros devuelve la primera clase.
 */
function clase_solicitada(array $clases, array $src): array
{
    $mid = input_int('materia_id', null, $src);
    $gid = input_int('grupo_id', null, $src);
    $k = is_string($src['clase'] ?? null) ? $src['clase'] : '';
    if (($mid === null || $gid === null) && preg_match('/^(\d+)-(\d+)$/', $k, $mm)) {
        [$mid, $gid] = [(int)$mm[1], (int)$mm[2]];
    }
    if ($mid === null || $gid === null) {
        return [$clases[0] ?? null, false];
    }
    foreach ($clases as $c) {
        if ((int)$c['materia_id'] === $mid && (int)$c['grupo_id'] === $gid) {
            return [$c, false];
        }
    }
    return [null, true];
}

/** Verifica en BD que (materia, grupo) pertenece al docente. */
function docente_imparte(PDO $pdo, int $docenteId, int $materiaId, int $grupoId): bool
{
    $st = $pdo->prepare('SELECT 1 FROM grupo_materias WHERE maestro_id = ? AND materia_id = ? AND grupo_id = ? LIMIT 1');
    $st->execute([$docenteId, $materiaId, $grupoId]);
    return (bool)$st->fetchColumn();
}

/** Estado según el promedio: [texto, tipo de badge]. */
function estado_calificacion(?float $prom): array
{
    if ($prom === null) return ['Sin calificar', 'neutral'];
    return $prom >= CALIFICACION_APROBATORIA ? ['Aprobado', 'success'] : ['Reprobado', 'danger'];
}

/** Alumnos inscritos en la clase con sus calificaciones por unidad, promedio y estado. */
function clase_calificaciones(PDO $pdo, int $materiaId, int $grupoId): array
{
    $st = $pdo->prepare("
        SELECT u.id, u.nombre, u.apellido, u.foto, u.estado, a.matricula
        FROM alumno_materias am
        JOIN usuarios u     ON u.id = am.alumno_id
        LEFT JOIN alumnos a ON a.id = u.id
        WHERE am.materia_id = ? AND am.grupo_id = ?
        ORDER BY u.apellido, u.nombre
    ");
    $st->execute([$materiaId, $grupoId]);
    $alumnos = [];
    foreach ($st->fetchAll() as $r) {
        $r['u'] = array_fill(1, UNIDADES, null);
        $alumnos[(int)$r['id']] = $r;
    }
    if (!$alumnos) return [];

    $st = $pdo->prepare("
        SELECT c.alumno_id, c.unidad, c.calificacion
        FROM calificaciones c
        JOIN alumno_materias am ON am.alumno_id = c.alumno_id AND am.materia_id = c.materia_id
        WHERE am.materia_id = ? AND am.grupo_id = ? AND c.unidad BETWEEN 1 AND " . UNIDADES
    );
    $st->execute([$materiaId, $grupoId]);
    foreach ($st->fetchAll() as $c) {
        $alumnos[(int)$c['alumno_id']]['u'][(int)$c['unidad']] = (float)$c['calificacion'];
    }
    foreach ($alumnos as &$a) {
        $a['promedio'] = promedio($a['u']);
        $a['capturadas'] = count(array_filter($a['u'], static fn($v) => $v !== null));
        [$a['estado_texto'], $a['estado_tipo']] = estado_calificacion($a['promedio']);
    }
    unset($a);
    return $alumnos;
}

/** Totales de una clase a partir de clase_calificaciones(). */
function clase_resumen(array $alumnos): array
{
    $proms = array_values(array_filter(array_column($alumnos, 'promedio'), static fn($p) => $p !== null));
    $aprob = count(array_filter($proms, static fn($p) => $p >= CALIFICACION_APROBATORIA));
    return [
        'total'        => count($alumnos),
        'aprobados'    => $aprob,
        'reprobados'   => count($proms) - $aprob,
        'sin_calificar'=> count($alumnos) - count($proms),
        'promedio'     => $proms ? round(array_sum($proms) / count($proms), 2) : null,
    ];
}

/** Calificación para mostrar en un input: 9.30 -> "9.3", 10.00 -> "10". */
function nota_input(?float $v): string
{
    if ($v === null) return '';
    return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
}

function nota_texto(?float $v): string
{
    return $v === null ? '—' : number_format($v, 2);
}

function hora(?string $t): string
{
    return $t ? substr($t, 0, 5) : '—';
}

/** Nombre del día de hoy en español (null en fin de semana). */
function dia_hoy(): ?string
{
    return DIAS_SEMANA[(int)date('N') - 1] ?? null;
}
