<?php
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/_docente.php';
$user = require_role('docente');
$uid = $user['id'];

$st = $pdo->prepare("
    SELECT u.nombre, u.apellido, u.email, u.telefono, u.foto, u.estado, u.fecha_registro, m.especialidad
    FROM usuarios u LEFT JOIN maestros m ON m.id = u.id
    WHERE u.id = ?
");
$st->execute([$uid]);
$perfil = $st->fetch() ?: [];

$clases = docente_clases($pdo, $uid);

$st = $pdo->prepare("
    SELECT COUNT(DISTINCT am.alumno_id)
    FROM (SELECT DISTINCT materia_id, grupo_id FROM grupo_materias WHERE maestro_id = ?) c
    JOIN alumno_materias am ON am.materia_id = c.materia_id AND am.grupo_id = c.grupo_id
");
$st->execute([$uid]);
$totalAlumnos = (int)$st->fetchColumn();

$totalMaterias = count(array_unique(array_column($clases, 'materia_id')));
$totalGrupos   = count(array_unique(array_column($clases, 'grupo_id')));

// Próximas clases: las que faltan hoy; si ya no hay (o es fin de semana), las del siguiente día hábil.
$sesiones = $pdo->prepare("
    SELECT DISTINCT gm.dia, gm.hora_inicio, gm.hora_fin, gm.salon, gm.materia_id, gm.grupo_id,
           m.nombre AS materia, g.nombre AS grupo
    FROM grupo_materias gm
    JOIN materias m ON m.id = gm.materia_id
    JOIN grupos g   ON g.id = gm.grupo_id
    WHERE gm.maestro_id = ? AND gm.dia IS NOT NULL
    ORDER BY gm.hora_inicio
");
$sesiones->execute([$uid]);
$porDia = array_fill_keys(DIAS_SEMANA, []);
foreach ($sesiones->fetchAll() as $s) {
    $porDia[$s['dia']][] = $s;
}

$hoy = dia_hoy();
$ahora = date('H:i:s');
$proximas = [];
$etiquetaDia = '';
if ($hoy !== null) {
    $proximas = array_values(array_filter($porDia[$hoy], static fn($s) => ($s['hora_fin'] ?? '23:59:59') >= $ahora));
    $etiquetaDia = 'Hoy, ' . $hoy;
}
if (!$proximas) {
    $idx = $hoy !== null ? array_search($hoy, DIAS_SEMANA, true) : -1;
    for ($i = 1; $i <= 5; $i++) {
        $dia = DIAS_SEMANA[($idx + $i) % 5];
        if ($porDia[$dia]) {
            $proximas = $porDia[$dia];
            $etiquetaDia = $dia;
            break;
        }
    }
}

layout_start('Inicio', 'inicio', [
    'subtitle' => 'Bienvenido(a), ' . trim(($perfil['nombre'] ?? '') . ' ' . ($perfil['apellido'] ?? '')),
    'actions'  => '<a class="btn btn-primary" href="' . e(base_url('maestro/alumnos.php')) . '">' . icon('edit') . 'Capturar calificaciones</a>',
]);
?>
<div class="stats">
    <div class="stat"><div class="stat-icon"><?= icon('clipboard') ?></div><div><div class="stat-value"><?= count($clases) ?></div><div class="stat-label">Clases</div></div></div>
    <div class="stat"><div class="stat-icon info"><?= icon('book') ?></div><div><div class="stat-value"><?= $totalMaterias ?></div><div class="stat-label">Materias</div></div></div>
    <div class="stat"><div class="stat-icon"><?= icon('layers') ?></div><div><div class="stat-value"><?= $totalGrupos ?></div><div class="stat-label">Grupos</div></div></div>
    <div class="stat"><div class="stat-icon warning"><?= icon('student') ?></div><div><div class="stat-value"><?= $totalAlumnos ?></div><div class="stat-label">Alumnos</div></div></div>
</div>

<div class="grid grid-sidebar">
    <section class="card">
        <div class="card-header">
            <div><h2>Mis clases</h2><p>Materias que impartes por grupo</p></div>
            <a class="btn btn-secondary btn-sm" href="<?= e(base_url('maestro/horario.php')) ?>"><?= icon('calendar') ?>Ver horario</a>
        </div>
        <?php if (!$clases): ?>
            <div class="empty"><?= icon('book') ?><h3>Sin clases asignadas</h3><p>Pide al administrador que te asigne materias.</p></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Materia</th><th>Grupo</th><th class="text-center">Alumnos</th><th class="text-center">Sesiones/semana</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($clases as $c):
                        $q = http_build_query(['materia_id' => $c['materia_id'], 'grupo_id' => $c['grupo_id']]); ?>
                        <tr>
                            <td><strong><?= e($c['materia']) ?></strong><?php if ($c['clave']): ?> <span class="muted small"><?= e($c['clave']) ?></span><?php endif; ?></td>
                            <td class="nowrap"><?= e($c['grupo']) ?></td>
                            <td class="text-center"><?= (int)$c['alumnos'] ?></td>
                            <td class="text-center"><?= (int)$c['sesiones'] ?></td>
                            <td class="actions">
                                <a class="btn btn-secondary btn-sm" href="<?= e(base_url('maestro/alumnos.php?' . $q)) ?>"><?= icon('edit') ?>Calificar</a>
                                <a class="icon-btn" title="Reporte" aria-label="Reporte de <?= e(clase_label($c)) ?>" href="<?= e(base_url('maestro/reportes.php?' . $q)) ?>"><?= icon('chart') ?></a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <div>
        <section class="card">
            <div class="card-header"><div><h2>Próximas clases</h2><?php if ($etiquetaDia): ?><p><?= e($etiquetaDia) ?></p><?php endif; ?></div></div>
            <?php if (!$proximas): ?>
                <div class="empty"><?= icon('clock') ?><h3>Sin clases programadas</h3></div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <tbody>
                        <?php foreach ($proximas as $s): ?>
                            <tr>
                                <td class="nowrap"><strong><?= e(hora($s['hora_inicio'])) ?></strong><br><span class="muted small"><?= e(hora($s['hora_fin'])) ?></span></td>
                                <td><?= e($s['materia']) ?><br><span class="muted small"><?= e($s['grupo']) ?><?= $s['salon'] ? ' · Salón ' . e($s['salon']) : '' ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="card">
            <div class="card-header"><h2>Mi perfil</h2></div>
            <div class="card-body">
                <div class="profile-head mb">
                    <img class="avatar avatar-lg" src="<?= e(avatar_url($perfil['foto'] ?? null)) ?>" alt="">
                    <div>
                        <h2><?= e(trim(($perfil['nombre'] ?? '') . ' ' . ($perfil['apellido'] ?? ''))) ?></h2>
                        <p class="muted"><?= e($perfil['especialidad'] ?: 'Docente') ?></p>
                        <?= ($perfil['estado'] ?? '') === 'vigente' ? badge('Activo', 'success') : badge('Inactivo', 'neutral') ?>
                    </div>
                </div>
                <dl class="dl">
                    <div><dt>Correo</dt><dd><?= e($perfil['email'] ?? '') ?></dd></div>
                    <div><dt>Teléfono</dt><dd><?= e($perfil['telefono'] ?: 'No registrado') ?></dd></div>
                    <div><dt>Especialidad</dt><dd><?= e($perfil['especialidad'] ?: 'No asignada') ?></dd></div>
                    <div><dt>Registro</dt><dd><?= e(fecha($perfil['fecha_registro'] ?? null)) ?></dd></div>
                </dl>
            </div>
        </section>
    </div>
</div>
<?php layout_end(); ?>
