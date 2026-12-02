<?php
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../models/materia.php';
require_role('admin');

$modelo = new Materia($pdo);

// ---------- Acciones (POST + CSRF, patrón PRG) ----------
if (is_post()) {
    csrf_verify();
    $accion = input_str('accion');
    $id     = input_int('id');

    try {
        switch ($accion) {
            case 'crear':
                $modelo->crear($_POST);
                flash('success', 'Materia creada correctamente.');
                break;

            case 'editar':
                if (!$id || !$modelo->obtenerPorId($id)) {
                    flash('error', 'La materia no existe.');
                    break;
                }
                $modelo->actualizar($id, $_POST);
                flash('success', 'Materia actualizada.');
                break;

            case 'estado':
                $activa = input_int('estado') === 1;
                if (!$id || !$modelo->cambiarEstado($id, $activa)) {
                    flash('error', 'La materia no existe.');
                    break;
                }
                flash('success', $activa ? 'Materia activada.' : 'Materia desactivada: ya no se podrá asignar a grupos ni inscribir.');
                break;

            case 'eliminar':
                $usos = $id ? $modelo->usos($id) : [];
                $res  = $id ? $modelo->eliminar($id) : 'no_existe';
                if ($res === 'eliminada') {
                    flash('success', 'Materia eliminada.');
                } elseif ($res === 'en_uso') {
                    flash('warning', 'No se puede eliminar: la materia tiene ' . Materia::describirUsos($usos)
                        . '. Para conservar el historial, desactívala en lugar de eliminarla.');
                } else {
                    flash('error', 'La materia no existe.');
                }
                break;

            default:
                flash('error', 'Acción no válida.');
        }
    } catch (InvalidArgumentException|DomainException $e) {
        flash('error', $e->getMessage());
    } catch (PDOException $e) {
        error_log('admin/materias: ' . $e->getMessage());
        flash('error', $e->getCode() === '23000'
            ? 'No se pudo guardar: la clave ya existe o la materia tiene registros relacionados.'
            : 'No se pudo completar la operación. Inténtalo de nuevo.');
    }
    redirect('admin/materias.php');
}

// ---------- Datos ----------
$materias = $pdo->query("
    SELECT m.id, m.nombre, m.clave, m.creditos, m.estado,
           (SELECT COUNT(DISTINCT gm.grupo_id) FROM grupo_materias gm WHERE gm.materia_id = m.id) AS grupos,
           (SELECT COUNT(*) FROM alumno_materias am WHERE am.materia_id = m.id) AS alumnos,
           (SELECT COUNT(*) FROM calificaciones c WHERE c.materia_id = m.id)
         + (SELECT COUNT(*) FROM materias_disponibles md WHERE md.materia_id = m.id)
         + (SELECT COUNT(*) FROM horarios h WHERE h.materia_id = m.id)
         + (SELECT COUNT(*) FROM docente_materias dm WHERE dm.materia_id = m.id) AS otros_usos
    FROM materias m
    ORDER BY m.estado DESC, m.nombre
")->fetchAll();

$activas = count(array_filter($materias, fn($m) => (int)$m['estado'] === 1));
$jsonFlags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;

layout_start('Materias', 'materias', [
    'subtitle' => 'Catálogo de materias del plantel',
    'actions'  => '<button type="button" class="btn btn-primary" data-open="dlgNueva">' . icon('plus') . 'Nueva materia</button>',
]);
?>
<div class="stats">
    <div class="stat"><div class="stat-icon"><?= icon('book') ?></div><div><div class="stat-value"><?= count($materias) ?></div><div class="stat-label">Materias registradas</div></div></div>
    <div class="stat"><div class="stat-icon info"><?= icon('check-circle') ?></div><div><div class="stat-value"><?= $activas ?></div><div class="stat-label">Activas</div></div></div>
    <div class="stat"><div class="stat-icon warning"><?= icon('power') ?></div><div><div class="stat-value"><?= count($materias) - $activas ?></div><div class="stat-label">Inactivas</div></div></div>
</div>

<section class="card">
    <div class="card-header">
        <div><h2>Lista de materias</h2><p>Las materias con historial (calificaciones, inscripciones u horarios) no se eliminan: se desactivan.</p></div>
        <div class="toolbar">
            <label class="input-icon"><?= icon('search') ?><input type="search" class="input" placeholder="Buscar materia o clave" data-filter="#tablaMaterias" aria-label="Buscar materia"></label>
        </div>
    </div>
    <?php if (!$materias): ?>
        <div class="empty"><?= icon('book') ?><h3>Sin materias</h3><p>Registra la primera materia con el botón "Nueva materia".</p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table" id="tablaMaterias">
                <thead><tr><th>Clave</th><th>Nombre</th><th class="text-center">Créditos</th><th class="text-center">Grupos</th><th class="text-center">Alumnos</th><th>Estado</th><th class="text-right">Acciones</th></tr></thead>
                <tbody>
                <?php foreach ($materias as $m):
                    $enUso = ($m['grupos'] + $m['alumnos'] + $m['otros_usos']) > 0;
                    $activa = (int)$m['estado'] === 1;
                    $datos = ['id' => (int)$m['id'], 'nombre' => $m['nombre'], 'clave' => $m['clave'], 'creditos' => (int)$m['creditos']];
                ?>
                    <tr>
                        <td class="nowrap"><strong><?= e($m['clave']) ?></strong></td>
                        <td><?= e($m['nombre']) ?></td>
                        <td class="text-center"><?= (int)$m['creditos'] ?></td>
                        <td class="text-center"><?= (int)$m['grupos'] ?></td>
                        <td class="text-center"><?= (int)$m['alumnos'] ?></td>
                        <td><?= $activa ? badge('Activa', 'success') : badge('Inactiva', 'neutral') ?></td>
                        <td>
                            <div class="actions">
                                <button type="button" class="icon-btn" title="Editar" aria-label="Editar <?= e($m['nombre']) ?>"
                                        data-editar="<?= e(json_encode($datos, $jsonFlags)) ?>"><?= icon('edit') ?></button>
                                <form method="post" class="inline-form"
                                      data-confirm="<?= $activa ? '¿Desactivar esta materia? Ya no podrá asignarse a grupos ni inscribirse.' : '¿Activar esta materia?' ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="accion" value="estado">
                                    <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                    <input type="hidden" name="estado" value="<?= $activa ? 0 : 1 ?>">
                                    <button type="submit" class="btn btn-sm <?= $activa ? 'btn-secondary' : 'btn-primary' ?>"><?= icon('power') ?><?= $activa ? 'Desactivar' : 'Activar' ?></button>
                                </form>
                                <?php if ($enUso): ?>
                                    <button type="button" class="icon-btn" disabled title="Tiene historial: desactívala en lugar de eliminarla" aria-label="No se puede eliminar"><?= icon('lock') ?></button>
                                <?php else: ?>
                                    <form method="post" class="inline-form" data-confirm="¿Eliminar definitivamente la materia <?= e($m['clave']) ?>?">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="accion" value="eliminar">
                                        <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                        <button type="submit" class="icon-btn danger" title="Eliminar" aria-label="Eliminar <?= e($m['nombre']) ?>"><?= icon('trash') ?></button>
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

<?php foreach (['dlgNueva' => ['crear', 'Nueva materia', 'Guardar'], 'dlgEditar' => ['editar', 'Editar materia', 'Guardar cambios']] as $dlgId => [$acc, $titulo, $boton]): ?>
<dialog class="modal" id="<?= $dlgId ?>">
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="accion" value="<?= $acc ?>">
        <?php if ($acc === 'editar'): ?><input type="hidden" name="id" id="edit_id"><?php endif; ?>
        <div class="modal-header"><h3><?= e($titulo) ?></h3><button type="button" class="icon-btn" data-close aria-label="Cerrar"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <div class="form-grid">
                <div class="field full">
                    <label for="<?= $acc ?>_nombre">Nombre</label>
                    <input class="input" id="<?= $acc ?>_nombre" name="nombre" maxlength="100" required>
                </div>
                <div class="field">
                    <label for="<?= $acc ?>_clave">Clave</label>
                    <input class="input" id="<?= $acc ?>_clave" name="clave" maxlength="20" pattern="[A-Za-z0-9_\-]+" required>
                    <span class="hint">Única. Letras, números o guiones (p. ej. MAT601).</span>
                </div>
                <div class="field">
                    <label for="<?= $acc ?>_creditos">Créditos</label>
                    <input class="input" type="number" id="<?= $acc ?>_creditos" name="creditos" min="1" max="20" value="5" required>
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
    var m = JSON.parse(btn.getAttribute('data-editar'));
    document.getElementById('edit_id').value = m.id;
    document.getElementById('editar_nombre').value = m.nombre;
    document.getElementById('editar_clave').value = m.clave || '';
    document.getElementById('editar_creditos').value = m.creditos;
    document.getElementById('dlgEditar').showModal();
});
</script>
<?php layout_end(); ?>
