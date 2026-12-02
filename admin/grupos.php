<?php
require_once __DIR__ . '/../includes/layout.php';
require_role('admin');

const GRADOS = ['1er Semestre', '2do Semestre', '3er Semestre', '4to Semestre', '5to Semestre', '6to Semestre'];

/** Valida el formulario de grupo. Devuelve [datos, error]. */
function validar_grupo(): array
{
    $d = [
        'nombre' => input_str('nombre'),
        'grado'  => input_str('grado'),
        'salon'  => input_str('salon'),
    ];
    if ($d['nombre'] === '' || mb_strlen($d['nombre']) > 20) {
        return [$d, 'El nombre del grupo es obligatorio (máximo 20 caracteres).'];
    }
    if (!in_array($d['grado'], GRADOS, true)) {
        return [$d, 'Selecciona un grado válido.'];
    }
    if (mb_strlen($d['salon']) > 20) {
        return [$d, 'El salón admite hasta 20 caracteres.'];
    }
    return [$d, null];
}

function nombre_grupo_repetido(PDO $pdo, string $nombre, int $excluir = 0): bool
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM grupos WHERE nombre = ? AND id <> ?');
    $st->execute([$nombre, $excluir]);
    return (int)$st->fetchColumn() > 0;
}

// ---------- Acciones (POST + CSRF, PRG) ----------
if (is_post()) {
    csrf_verify();
    $accion = input_str('accion');
    $id = input_int('id') ?? 0;

    try {
        if ($accion === 'crear' || $accion === 'editar') {
            [$d, $error] = validar_grupo();
            if ($accion === 'editar') {
                $st = $pdo->prepare('SELECT COUNT(*) FROM grupos WHERE id = ?');
                $st->execute([$id]);
                if (!$st->fetchColumn()) $error = 'El grupo no existe.';
            }
            if (!$error && nombre_grupo_repetido($pdo, $d['nombre'], $id)) {
                $error = 'Ya existe un grupo llamado "' . $d['nombre'] . '".';
            }
            if ($error) {
                flash('error', $error);
            } elseif ($accion === 'crear') {
                $pdo->prepare('INSERT INTO grupos (nombre, grado, salon) VALUES (?, ?, ?)')
                    ->execute([$d['nombre'], $d['grado'], $d['salon'] !== '' ? $d['salon'] : null]);
                flash('success', 'Grupo ' . $d['nombre'] . ' creado.');
            } else {
                $pdo->prepare('UPDATE grupos SET nombre = ?, grado = ?, salon = ? WHERE id = ?')
                    ->execute([$d['nombre'], $d['grado'], $d['salon'] !== '' ? $d['salon'] : null, $id]);
                flash('success', 'Grupo actualizado.');
            }
        } elseif ($accion === 'eliminar') {
            $st = $pdo->prepare('
                SELECT g.nombre,
                       (SELECT COUNT(*) FROM alumnos a WHERE a.grupo_id = g.id) AS alumnos,
                       (SELECT COUNT(*) FROM grupo_materias gm WHERE gm.grupo_id = g.id) AS sesiones,
                       (SELECT COUNT(*) FROM alumno_materias am WHERE am.grupo_id = g.id) AS inscripciones,
                       (SELECT COUNT(*) FROM horarios h WHERE h.grupo_id = g.id) AS horarios
                FROM grupos g WHERE g.id = ?');
            $st->execute([$id]);
            $g = $st->fetch();
            if (!$g) {
                flash('error', 'El grupo no existe.');
            } elseif ($g['alumnos'] || $g['sesiones'] || $g['inscripciones'] || $g['horarios']) {
                flash('warning', 'No se puede eliminar el grupo ' . $g['nombre'] . ': tiene ' . (int)$g['alumnos'] . ' alumno(s), '
                    . (int)$g['sesiones'] . ' sesión(es) de materias asignadas y ' . (int)$g['inscripciones']
                    . ' inscripción(es). Primero reasigna a los alumnos y quita sus materias.');
            } else {
                $pdo->prepare('DELETE FROM grupos WHERE id = ?')->execute([$id]);
                flash('success', 'Grupo ' . $g['nombre'] . ' eliminado.');
            }
        } else {
            flash('error', 'Acción no válida.');
        }
    } catch (PDOException $e) {
        error_log('admin/grupos: ' . $e->getMessage());
        flash('error', $e->getCode() === '23000'
            ? 'No se pudo completar: el grupo tiene registros relacionados.'
            : 'No se pudo completar la operación. Inténtalo de nuevo.');
    }
    redirect('admin/grupos.php');
}

// ---------- Datos ----------
$grupos = $pdo->query("
    SELECT g.id, g.nombre, g.grado, g.salon,
           (SELECT COUNT(*) FROM alumnos a JOIN usuarios u ON u.id = a.id WHERE a.grupo_id = g.id AND u.estado = 'vigente') AS alumnos,
           (SELECT COUNT(*) FROM alumnos a WHERE a.grupo_id = g.id) AS alumnos_total,
           (SELECT COUNT(DISTINCT gm.materia_id) FROM grupo_materias gm WHERE gm.grupo_id = g.id) AS materias,
           (SELECT COUNT(*) FROM grupo_materias gm WHERE gm.grupo_id = g.id) AS sesiones,
           (SELECT COUNT(*) FROM alumno_materias am WHERE am.grupo_id = g.id) AS inscripciones,
           (SELECT COUNT(*) FROM horarios h WHERE h.grupo_id = g.id) AS horarios
    FROM grupos g
    ORDER BY g.grado, g.nombre
")->fetchAll();

$jsonFlags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;

layout_start('Grupos', 'grupos', [
    'subtitle' => 'Grupos, grado y salón base',
    'actions'  => '<button type="button" class="btn btn-primary" data-open="dlgNuevo">' . icon('plus') . 'Nuevo grupo</button>',
]);
?>
<section class="card">
    <div class="card-header">
        <div><h2>Grupos registrados</h2><p>Un grupo solo se puede eliminar si no tiene alumnos ni materias asignadas.</p></div>
        <label class="input-icon"><?= icon('search') ?><input type="search" class="input" placeholder="Buscar grupo" data-filter="#tablaGrupos" aria-label="Buscar grupo"></label>
    </div>
    <?php if (!$grupos): ?>
        <div class="empty"><?= icon('layers') ?><h3>Sin grupos</h3><p>Crea el primer grupo con el botón "Nuevo grupo".</p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table" id="tablaGrupos">
                <thead><tr><th>Grupo</th><th>Grado</th><th>Salón</th><th class="text-center">Alumnos</th><th class="text-center">Materias</th><th class="text-right">Acciones</th></tr></thead>
                <tbody>
                <?php foreach ($grupos as $g):
                    $bloqueado = $g['alumnos_total'] || $g['sesiones'] || $g['inscripciones'] || $g['horarios'];
                    $datos = ['id' => (int)$g['id'], 'nombre' => $g['nombre'], 'grado' => $g['grado'], 'salon' => $g['salon']];
                ?>
                    <tr>
                        <td><strong><?= e($g['nombre']) ?></strong></td>
                        <td><?= e($g['grado'] ?: '—') ?></td>
                        <td><?= e($g['salon'] ?: '—') ?></td>
                        <td class="text-center"><?= (int)$g['alumnos'] ?></td>
                        <td class="text-center"><?= (int)$g['materias'] ?></td>
                        <td>
                            <div class="actions">
                                <a class="icon-btn" href="<?= e(base_url('admin/horario_alumno.php?grupo=' . (int)$g['id'])) ?>" title="Ver horario del grupo" aria-label="Ver horario del grupo <?= e($g['nombre']) ?>"><?= icon('calendar') ?></a>
                                <a class="icon-btn" href="<?= e(base_url('admin/inscribir_alumnos.php?grupo_id=' . (int)$g['id'])) ?>" title="Inscripciones del grupo" aria-label="Inscripciones del grupo <?= e($g['nombre']) ?>"><?= icon('user-check') ?></a>
                                <button type="button" class="icon-btn" title="Editar" aria-label="Editar grupo <?= e($g['nombre']) ?>" data-editar="<?= e(json_encode($datos, $jsonFlags)) ?>"><?= icon('edit') ?></button>
                                <?php if ($bloqueado): ?>
                                    <button type="button" class="icon-btn" disabled title="Tiene alumnos o materias asignadas" aria-label="No se puede eliminar"><?= icon('lock') ?></button>
                                <?php else: ?>
                                    <form method="post" class="inline-form" data-confirm="¿Eliminar el grupo <?= e($g['nombre']) ?>?">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="accion" value="eliminar">
                                        <input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
                                        <button type="submit" class="icon-btn danger" title="Eliminar" aria-label="Eliminar grupo <?= e($g['nombre']) ?>"><?= icon('trash') ?></button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php foreach (['dlgNuevo' => ['crear', 'Nuevo grupo', 'Crear grupo'], 'dlgEditar' => ['editar', 'Editar grupo', 'Guardar cambios']] as $dlgId => [$acc, $titulo, $boton]): ?>
<dialog class="modal" id="<?= $dlgId ?>">
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="accion" value="<?= $acc ?>">
        <?php if ($acc === 'editar'): ?><input type="hidden" name="id" id="edit_id"><?php endif; ?>
        <div class="modal-header"><h3><?= e($titulo) ?></h3><button type="button" class="icon-btn" data-close aria-label="Cerrar"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <div class="form-grid">
                <div class="field">
                    <label for="<?= $acc ?>_nombre">Nombre del grupo</label>
                    <input class="input" id="<?= $acc ?>_nombre" name="nombre" maxlength="20" placeholder="Ej. 6to A" required>
                </div>
                <div class="field">
                    <label for="<?= $acc ?>_grado">Grado</label>
                    <select class="select" id="<?= $acc ?>_grado" name="grado" required>
                        <?php foreach (GRADOS as $gr): ?><option value="<?= e($gr) ?>"><?= e($gr) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="field full">
                    <label for="<?= $acc ?>_salon">Salón base</label>
                    <input class="input" id="<?= $acc ?>_salon" name="salon" maxlength="20" placeholder="Ej. A-101">
                </div>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close>Cancelar</button>
            <button type="submit" class="btn btn-primary"><?= icon('check') ?><?= e($boton) ?></button>
        </div>
    </form>
</dialog>
<?php endforeach; ?>

<script>
document.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-editar]');
    if (!btn) return;
    var g = JSON.parse(btn.getAttribute('data-editar'));
    document.getElementById('edit_id').value = g.id;
    document.getElementById('editar_nombre').value = g.nombre;
    document.getElementById('editar_grado').value = g.grado || '1er Semestre';
    document.getElementById('editar_salon').value = g.salon || '';
    document.getElementById('dlgEditar').showModal();
});
</script>
<?php layout_end(); ?>
