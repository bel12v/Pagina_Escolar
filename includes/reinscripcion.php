<?php
/**
 * Lógica compartida de reinscripciones (alumno y administrador).
 *   require_once APP_ROOT . '/includes/reinscripcion.php';
 *
 * Reglas:
 *  - Solo puede haber un periodo activo; está "abierto" si además hoy cae entre sus fechas.
 *  - El monto se toma del periodo (periodos_inscripcion.monto) al crear la solicitud.
 *  - Los cupos se apartan de forma atómica (UPDATE ... WHERE cupo_actual < cupo_maximo).
 *  - Al cubrir el monto con pagos la solicitud pasa a 'pagado' e inscribe al alumno (alumno_materias).
 */

require_once __DIR__ . '/bootstrap.php';

/** Error de negocio con mensaje apto para mostrar al usuario. */
final class ReinscripcionError extends RuntimeException {}

const RI_ESTADOS = [
    'pendiente' => ['texto' => 'Pendiente de pago', 'badge' => 'warning', 'sello' => 'PENDIENTE DE PAGO', 'clase' => 'pending'],
    'pagado'    => ['texto' => 'Pagada',            'badge' => 'success', 'sello' => 'PAGADO',            'clase' => 'paid'],
    'cancelado' => ['texto' => 'Cancelada',         'badge' => 'danger',  'sello' => 'CANCELADO',         'clase' => 'cancelled'],
];

const RI_METODOS_PAGO = ['Efectivo', 'Transferencia', 'Depósito bancario', 'Tarjeta'];

function ri_estado(string $estado): array
{
    return RI_ESTADOS[$estado] ?? ['texto' => ucfirst($estado), 'badge' => 'neutral', 'sello' => strtoupper($estado), 'clase' => 'pending'];
}

/** Periodo activo y vigente hoy (o null). */
function ri_periodo_abierto(PDO $pdo): ?array
{
    $p = $pdo->query("
        SELECT * FROM periodos_inscripcion
        WHERE activo = 1 AND NOW() BETWEEN fecha_inicio AND fecha_fin
        ORDER BY fecha_inicio DESC LIMIT 1
    ")->fetch();
    return $p ?: null;
}

/** Próximo periodo programado o, si no hay, el último que existió. */
function ri_periodo_referencia(PDO $pdo): array
{
    $prox = $pdo->query("SELECT * FROM periodos_inscripcion WHERE fecha_inicio > NOW() ORDER BY fecha_inicio LIMIT 1")->fetch();
    $ult  = $pdo->query("SELECT * FROM periodos_inscripcion WHERE fecha_inicio <= NOW() ORDER BY fecha_fin DESC LIMIT 1")->fetch();
    return ['proximo' => $prox ?: null, 'ultimo' => $ult ?: null];
}

/** Oferta de un periodo con nombre de materia, grupo y maestro. */
function ri_oferta(PDO $pdo, int $periodoId): array
{
    $st = $pdo->prepare("
        SELECT md.*, m.nombre AS materia, m.clave, g.nombre AS grupo,
               CONCAT_WS(' ', u.nombre, u.apellido) AS maestro,
               (md.cupo_maximo - md.cupo_actual) AS disponibles,
               (SELECT COUNT(*) FROM reinscripciones_detalle rd WHERE rd.materia_disponible_id = md.id) AS solicitudes
        FROM materias_disponibles md
        JOIN materias m ON m.id = md.materia_id
        LEFT JOIN grupos g ON g.id = md.grupo_id
        LEFT JOIN usuarios u ON u.id = md.maestro_id
        WHERE md.periodo_id = ?
        ORDER BY g.nombre IS NULL, g.nombre, m.nombre
    ");
    $st->execute([$periodoId]);
    return $st->fetchAll();
}

/** Devuelve horario, días, salón y maestro de una materia en un grupo (grupo_materias tiene una fila por sesión). */
function ri_datos_grupo_materia(PDO $pdo, int $grupoId, int $materiaId): ?array
{
    $st = $pdo->prepare("
        SELECT gm.dia, gm.hora_inicio, gm.hora_fin, gm.salon, gm.maestro_id
        FROM grupo_materias gm
        WHERE gm.grupo_id = ? AND gm.materia_id = ?
        ORDER BY FIELD(gm.dia, 'Lunes','Martes','Miércoles','Jueves','Viernes'), gm.hora_inicio
    ");
    $st->execute([$grupoId, $materiaId]);
    $filas = $st->fetchAll();
    if (!$filas) return null;

    $dias = [];
    $tramos = [];
    foreach ($filas as $f) {
        if ($f['dia']) $dias[] = $f['dia'];
        $h = ($f['hora_inicio'] && $f['hora_fin']) ? substr($f['hora_inicio'], 0, 5) . '-' . substr($f['hora_fin'], 0, 5) : '';
        $tramos[] = ['dia' => $f['dia'], 'h' => $h];
    }
    $horas = array_values(array_unique(array_filter(array_column($tramos, 'h'))));
    if (count($horas) <= 1) {
        $horario = $horas[0] ?? '';
    } else {
        $horario = implode('; ', array_map(static fn($t) => mb_substr((string)$t['dia'], 0, 3) . ' ' . $t['h'], $tramos));
    }
    $salones = array_values(array_unique(array_filter(array_column($filas, 'salon'))));
    return [
        'maestro_id' => (int)$filas[0]['maestro_id'] ?: null,
        'salon'      => mb_substr(implode(', ', $salones), 0, 20),
        'dias'       => mb_substr(implode(', ', array_unique($dias)), 0, 100),
        'horario'    => mb_substr($horario, 0, 50),
    ];
}

/** Texto de horario para mostrar (evita repetir los días cuando el horario ya los incluye). */
function ri_horario_texto(?string $dias, ?string $horario): string
{
    $dias = trim((string)$dias);
    $horario = trim((string)$horario);
    if ($horario !== '' && str_contains($horario, ';')) return $horario;
    $txt = trim($dias . ' ' . $horario);
    return $txt !== '' ? $txt : '—';
}

/** Solicitud con datos del alumno y del periodo. */
function ri_obtener(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare("
        SELECT r.*, p.nombre AS periodo, p.fecha_inicio, p.fecha_fin,
               u.nombre, u.apellido, u.email, u.telefono, u.foto,
               a.matricula, a.grado, g.nombre AS grupo,
               CONCAT_WS(' ', v.nombre, v.apellido) AS validador,
               (SELECT COALESCE(SUM(monto_pagado), 0) FROM reinscripciones_pagos rp WHERE rp.reinscripcion_id = r.id) AS pagado
        FROM reinscripciones r
        LEFT JOIN periodos_inscripcion p ON p.id = r.periodo_id
        LEFT JOIN usuarios u ON u.id = r.alumno_id
        LEFT JOIN alumnos a ON a.id = r.alumno_id
        LEFT JOIN grupos g ON g.id = a.grupo_id
        LEFT JOIN usuarios v ON v.id = r.validado_por
        WHERE r.id = ?
    ");
    $st->execute([$id]);
    $r = $st->fetch();
    return $r ?: null;
}

function ri_detalles(PDO $pdo, int $reinscripcionId): array
{
    $st = $pdo->prepare("
        SELECT rd.id, rd.estado, rd.materia_disponible_id, md.materia_id, md.grupo_id, md.horario, md.dias, md.salon,
               m.nombre AS materia, m.clave, g.nombre AS grupo, CONCAT_WS(' ', u.nombre, u.apellido) AS maestro
        FROM reinscripciones_detalle rd
        JOIN materias_disponibles md ON md.id = rd.materia_disponible_id
        JOIN materias m ON m.id = md.materia_id
        LEFT JOIN grupos g ON g.id = md.grupo_id
        LEFT JOIN usuarios u ON u.id = md.maestro_id
        WHERE rd.reinscripcion_id = ?
        ORDER BY m.nombre
    ");
    $st->execute([$reinscripcionId]);
    return $st->fetchAll();
}

function ri_pagos(PDO $pdo, int $reinscripcionId): array
{
    $st = $pdo->prepare("
        SELECT rp.*, CONCAT_WS(' ', u.nombre, u.apellido) AS registrador
        FROM reinscripciones_pagos rp
        LEFT JOIN usuarios u ON u.id = rp.registrado_por
        WHERE rp.reinscripcion_id = ?
        ORDER BY rp.fecha_pago, rp.id
    ");
    $st->execute([$reinscripcionId]);
    return $st->fetchAll();
}

/** Devuelve un lugar apartado de cada materia de la solicitud. */
function ri_liberar_cupos(PDO $pdo, int $reinscripcionId): void
{
    $pdo->prepare("
        UPDATE materias_disponibles md
        JOIN reinscripciones_detalle rd ON rd.materia_disponible_id = md.id
        SET md.cupo_actual = GREATEST(md.cupo_actual - 1, 0)
        WHERE rd.reinscripcion_id = ?
    ")->execute([$reinscripcionId]);
}

/**
 * Crea o actualiza (si sigue pendiente) la solicitud del alumno en el periodo abierto.
 * @param int[] $ofertaIds IDs de materias_disponibles elegidos.
 * @return array{id:int, nueva:bool}
 */
function ri_guardar_solicitud(PDO $pdo, int $alumnoId, array $ofertaIds): array
{
    $ofertaIds = array_values(array_unique(array_filter(array_map('intval', $ofertaIds), static fn($v) => $v > 0)));
    if (!$ofertaIds) {
        throw new ReinscripcionError('Selecciona al menos una materia.');
    }
    if (count($ofertaIds) > 15) {
        throw new ReinscripcionError('Seleccionaste demasiadas materias.');
    }

    $pdo->beginTransaction();
    try {
        $periodo = $pdo->query("
            SELECT * FROM periodos_inscripcion
            WHERE activo = 1 AND NOW() BETWEEN fecha_inicio AND fecha_fin
            ORDER BY fecha_inicio DESC LIMIT 1 FOR UPDATE
        ")->fetch();
        if (!$periodo) {
            throw new ReinscripcionError('El periodo de reinscripción no está abierto.');
        }
        $periodoId = (int)$periodo['id'];

        // Las materias elegidas deben pertenecer a la oferta de este periodo
        $marcas = implode(',', array_fill(0, count($ofertaIds), '?'));
        $st = $pdo->prepare("
            SELECT md.id, md.materia_id, m.nombre
            FROM materias_disponibles md JOIN materias m ON m.id = md.materia_id
            WHERE md.periodo_id = ? AND md.id IN ($marcas)
        ");
        $st->execute(array_merge([$periodoId], $ofertaIds));
        $oferta = $st->fetchAll();
        if (count($oferta) !== count($ofertaIds)) {
            throw new ReinscripcionError('Alguna de las materias elegidas ya no forma parte de la oferta. Recarga la página.');
        }
        $porMateria = [];
        foreach ($oferta as $o) {
            if (isset($porMateria[$o['materia_id']])) {
                throw new ReinscripcionError('Elegiste "' . $o['nombre'] . '" en dos grupos. Elige solo uno.');
            }
            $porMateria[$o['materia_id']] = true;
        }
        $nombres = array_column($oferta, 'nombre', 'id');

        // Solicitud existente en el periodo (bloqueada para evitar dobles envíos)
        $st = $pdo->prepare("SELECT * FROM reinscripciones WHERE alumno_id = ? AND periodo_id = ? FOR UPDATE");
        $st->execute([$alumnoId, $periodoId]);
        $actual = $st->fetch();

        if ($actual) {
            if ($actual['estado'] !== 'pendiente') {
                throw new ReinscripcionError('Tu solicitud ya está ' . mb_strtolower(ri_estado($actual['estado'])['texto']) . ' y no se puede modificar.');
            }
            $rid = (int)$actual['id'];
            ri_liberar_cupos($pdo, $rid);
            $pdo->prepare("DELETE FROM reinscripciones_detalle WHERE reinscripcion_id = ?")->execute([$rid]);
        } else {
            $pdo->prepare("
                INSERT INTO reinscripciones (alumno_id, periodo_id, monto, estado, fecha_limite_pago)
                VALUES (?, ?, ?, 'pendiente', DATE_ADD(CURDATE(), INTERVAL ? DAY))
            ")->execute([$alumnoId, $periodoId, $periodo['monto'], (int)$periodo['dias_vigencia_pago']]);
            $rid = (int)$pdo->lastInsertId();
            $pdo->prepare("UPDATE reinscripciones SET folio = CONCAT('RI-', YEAR(fecha_solicitud), '-', LPAD(id, 5, '0')) WHERE id = ?")
                ->execute([$rid]);
        }

        $apartar = $pdo->prepare("UPDATE materias_disponibles SET cupo_actual = cupo_actual + 1 WHERE id = ? AND cupo_actual < cupo_maximo");
        $detalle = $pdo->prepare("INSERT INTO reinscripciones_detalle (reinscripcion_id, materia_disponible_id, estado) VALUES (?, ?, 'pendiente')");
        foreach ($ofertaIds as $mdId) {
            $apartar->execute([$mdId]);
            if ($apartar->rowCount() === 0) {
                throw new ReinscripcionError('La materia "' . ($nombres[$mdId] ?? '') . '" ya no tiene cupo. Elige otro grupo.');
            }
            $detalle->execute([$rid, $mdId]);
        }

        $pdo->commit();
        return ['id' => $rid, 'nueva' => !$actual];
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }
}

/**
 * Inscribe al alumno en las materias de una solicitud pagada (dentro de una transacción abierta).
 * @return array{inscritas:int, sin_grupo:int}
 */
function ri_inscribir(PDO $pdo, int $reinscripcionId): array
{
    $st = $pdo->prepare("SELECT alumno_id FROM reinscripciones WHERE id = ?");
    $st->execute([$reinscripcionId]);
    $alumnoId = (int)$st->fetchColumn();

    $detalles = ri_detalles($pdo, $reinscripcionId);
    $inscribir = $pdo->prepare("
        INSERT INTO alumno_materias (alumno_id, materia_id, grupo_id) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE grupo_id = VALUES(grupo_id)
    ");
    $marcar = $pdo->prepare("UPDATE reinscripciones_detalle SET estado = 'inscrito' WHERE id = ?");
    $inscritas = 0;
    $sinGrupo = 0;
    $grupos = [];
    foreach ($detalles as $d) {
        if (!$d['grupo_id']) { $sinGrupo++; continue; }
        $inscribir->execute([$alumnoId, $d['materia_id'], $d['grupo_id']]);
        $marcar->execute([$d['id']]);
        $grupos[(int)$d['grupo_id']] = true;
        $inscritas++;
    }
    if ($inscritas > 0 && $sinGrupo === 0 && count($grupos) === 1) {
        $pdo->prepare("UPDATE alumnos SET grupo_id = ? WHERE id = ?")->execute([array_key_first($grupos), $alumnoId]);
    }
    return ['inscritas' => $inscritas, 'sin_grupo' => $sinGrupo];
}

/**
 * Registra un pago. Si con él se cubre el monto, marca la solicitud como pagada e inscribe al alumno.
 * @return array{liquidada:bool, saldo:float, inscritas:int, sin_grupo:int}
 */
function ri_registrar_pago(PDO $pdo, int $reinscripcionId, int $adminId, float $monto, string $fechaPago, string $referencia, string $metodo): array
{
    if ($monto <= 0) throw new ReinscripcionError('El monto del pago debe ser mayor a cero.');
    $f = DateTime::createFromFormat('!Y-m-d', $fechaPago);
    if (!$f || $f->format('Y-m-d') !== $fechaPago) throw new ReinscripcionError('La fecha de pago no es válida.');
    if ($f > new DateTime('today')) throw new ReinscripcionError('La fecha de pago no puede ser futura.');
    if (!in_array($metodo, RI_METODOS_PAGO, true)) throw new ReinscripcionError('Elige un método de pago válido.');
    if (mb_strlen($referencia) > 100) throw new ReinscripcionError('La referencia es demasiado larga (máximo 100 caracteres).');

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT * FROM reinscripciones WHERE id = ? FOR UPDATE");
        $st->execute([$reinscripcionId]);
        $r = $st->fetch();
        if (!$r) throw new ReinscripcionError('La solicitud no existe.');
        if ($r['estado'] !== 'pendiente') {
            throw new ReinscripcionError('Solo se pueden registrar pagos en solicitudes pendientes (esta está ' . mb_strtolower(ri_estado($r['estado'])['texto']) . ').');
        }
        $st = $pdo->prepare("SELECT COALESCE(SUM(monto_pagado), 0) FROM reinscripciones_pagos WHERE reinscripcion_id = ?");
        $st->execute([$reinscripcionId]);
        $pagado = (float)$st->fetchColumn();
        $saldo = round((float)$r['monto'] - $pagado, 2);
        if ($monto - $saldo > 0.001) {
            throw new ReinscripcionError('El pago (' . dinero($monto) . ') excede el saldo pendiente (' . dinero($saldo) . ').');
        }

        $pdo->prepare("
            INSERT INTO reinscripciones_pagos (reinscripcion_id, monto_pagado, fecha_pago, referencia, metodo_pago, estado_pago, registrado_por)
            VALUES (?, ?, ?, ?, ?, 'aplicado', ?)
        ")->execute([$reinscripcionId, $monto, $fechaPago, $referencia !== '' ? $referencia : null, $metodo, $adminId]);

        $saldo = round($saldo - $monto, 2);
        $res = ['liquidada' => false, 'saldo' => $saldo, 'inscritas' => 0, 'sin_grupo' => 0];
        if ($saldo <= 0.001) {
            $pdo->prepare("UPDATE reinscripciones SET estado = 'pagado', fecha_pago = NOW(), validado_por = ? WHERE id = ?")
                ->execute([$adminId, $reinscripcionId]);
            $res = array_merge($res, ['liquidada' => true, 'saldo' => 0.0], ri_inscribir($pdo, $reinscripcionId));
        }
        $pdo->commit();
        return $res;
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }
}

/** Cancela una solicitud pendiente y libera sus cupos. */
function ri_cancelar(PDO $pdo, int $reinscripcionId): void
{
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT estado FROM reinscripciones WHERE id = ? FOR UPDATE");
        $st->execute([$reinscripcionId]);
        $estado = $st->fetchColumn();
        if ($estado === false) throw new ReinscripcionError('La solicitud no existe.');
        if ($estado !== 'pendiente') {
            throw new ReinscripcionError('Solo se pueden cancelar solicitudes pendientes de pago.');
        }
        ri_liberar_cupos($pdo, $reinscripcionId);
        $pdo->prepare("UPDATE reinscripciones_detalle SET estado = 'cancelado' WHERE reinscripcion_id = ?")->execute([$reinscripcionId]);
        $pdo->prepare("UPDATE reinscripciones SET estado = 'cancelado' WHERE id = ?")->execute([$reinscripcionId]);
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }
}

/** Mensaje claro para errores de base de datos en operaciones de reinscripción. */
function ri_mensaje_error(Throwable $ex): string
{
    if ($ex instanceof ReinscripcionError) return $ex->getMessage();
    error_log('[reinscripciones] ' . $ex->getMessage());
    if ($ex instanceof PDOException && ($ex->getCode() === '23000' || (int)($ex->errorInfo[1] ?? 0) === 4025)) {
        return 'La operación viola una restricción de datos (registro duplicado, relacionado o cupo inválido).';
    }
    return 'Ocurrió un error inesperado. Inténtalo de nuevo.';
}
