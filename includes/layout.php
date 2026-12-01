<?php
/**
 * Plantilla del panel (admin, docente y alumno).
 *
 *   layout_start('Título de la página', 'clave_menu', [
 *       'subtitle' => '...',                       // opcional
 *       'actions'  => '<a class="btn ...">..</a>', // opcional, HTML ya escapado
 *       'styles'   => ['css/modulo-x.css'],        // opcional, rutas dentro de assets/
 *   ]);
 *   ... contenido ...
 *   layout_end();
 *
 * 'clave_menu' marca el elemento activo del menú (ver nav_items()).
 */

require_once __DIR__ . '/bootstrap.php';

/** Menú lateral por rol: [clave, texto, ruta, icono]. */
function nav_items(string $rol): array
{
    return match ($rol) {
        'admin' => [
            'Principal' => [
                ['inicio', 'Inicio', 'admin/index.php', 'home'],
            ],
            'Personas' => [
                ['usuarios', 'Usuarios', 'admin/gestion_usuarios.php', 'users'],
                ['alumnos', 'Alumnos', 'admin/gestion_alumnos.php', 'student'],
                ['maestros', 'Maestros', 'admin/gestion_maestros.php', 'teacher'],
            ],
            'Académico' => [
                ['materias', 'Materias', 'admin/materias.php', 'book'],
                ['grupos', 'Grupos', 'admin/grupos.php', 'layers'],
                ['asignar', 'Asignar materias', 'admin/asignar_materias.php', 'clipboard'],
                ['inscribir', 'Inscripciones', 'admin/inscribir_alumnos.php', 'user-check'],
                ['horarios', 'Horarios', 'admin/horario_alumno.php', 'calendar'],
            ],
            'Administración' => [
                ['reinscripciones', 'Reinscripciones', 'admin/reinscripciones.php', 'wallet'],
                ['reportes', 'Reportes', 'admin/reportes.php', 'chart'],
            ],
        ],
        'docente' => [
            'Principal' => [
                ['inicio', 'Inicio', 'maestro/index.php', 'home'],
                ['horario', 'Horario y materias', 'maestro/horario.php', 'calendar'],
                ['alumnos', 'Calificaciones', 'maestro/alumnos.php', 'edit'],
                ['reportes', 'Reportes', 'maestro/reportes.php', 'chart'],
            ],
        ],
        'alumno' => [
            'Principal' => [
                ['inicio', 'Inicio', 'alumno/index.php', 'home'],
                ['horario', 'Horario', 'alumno/index.php?pagina=horario', 'calendar'],
                ['calificaciones', 'Calificaciones', 'alumno/index.php?pagina=calificaciones', 'chart'],
                ['reinscripcion', 'Reinscripción', 'alumno/index.php?pagina=reinscripcion', 'user-check'],
                ['recibos', 'Recibos', 'alumno/index.php?pagina=recibos', 'receipt'],
            ],
        ],
        default => [],
    };
}

function render_flash(): string
{
    $out = '';
    $iconos = ['success' => 'check-circle', 'error' => 'alert-circle', 'warning' => 'alert-triangle', 'info' => 'info'];
    foreach (flash() as $f) {
        $t = in_array($f['type'], ['success', 'error', 'warning', 'info'], true) ? $f['type'] : 'info';
        $out .= '<div class="alert alert-' . $t . '" role="' . ($t === 'error' ? 'alert' : 'status') . '">'
              . icon($iconos[$t]) . '<div>' . e($f['message']) . '</div>'
              . '<button type="button" class="alert-close" aria-label="Cerrar" data-dismiss>' . icon('x') . '</button></div>';
    }
    return $out;
}

/** Cabecera HTML común (también la usa la página de login). */
function html_head(string $title, string $bodyClass = '', array $styles = []): void
{
    ?><!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <title><?= e($title) ?> | <?= e(APP_NAME) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
    <?php foreach ($styles as $css): ?><link rel="stylesheet" href="<?= e(asset($css)) ?>"><?php endforeach; ?>
    <script src="<?= e(asset('js/app.js')) ?>" defer></script>
</head>
<body class="<?= e($bodyClass) ?>">
<?php
}

function layout_start(string $title, string $active = '', array $opts = []): void
{
    $user = current_user() ?? ['nombre' => '', 'apellido' => '', 'email' => '', 'rol' => '', 'foto' => null];
    $rolTexto = ROLES[$user['rol']] ?? '';
    html_head($title, 'app', $opts['styles'] ?? []);
    ?>
<div class="app-shell">
    <aside class="sidebar" id="sidebar" aria-label="Menú principal">
        <div class="sidebar-brand">
            <img src="<?= e(asset('images/logo.jpeg')) ?>" alt="<?= e(APP_NAME) ?>" class="brand-logo">
            <span class="brand-role"><?= e($rolTexto) ?></span>
        </div>
        <nav class="sidebar-nav">
            <?php foreach (nav_items($user['rol']) as $seccion => $items): ?>
                <div class="nav-section"><?= e($seccion) ?></div>
                <?php foreach ($items as [$key, $label, $href, $ico]): ?>
                    <a href="<?= e(base_url($href)) ?>" class="nav-link<?= $key === $active ? ' active' : '' ?>"<?= $key === $active ? ' aria-current="page"' : '' ?>>
                        <?= icon($ico) ?><span><?= e($label) ?></span>
                    </a>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </nav>
        <div class="sidebar-user">
            <img src="<?= e(avatar_url($user['foto'])) ?>" alt="" class="avatar avatar-sm">
            <div class="sidebar-user-info">
                <strong><?= e(trim($user['nombre'] . ' ' . $user['apellido'])) ?></strong>
                <span><?= e($user['email']) ?></span>
            </div>
            <a href="<?= e(base_url('logout.php')) ?>" class="icon-btn" title="Cerrar sesión" aria-label="Cerrar sesión"><?= icon('logout') ?></a>
        </div>
    </aside>
    <div class="sidebar-backdrop" data-sidebar-close></div>

    <div class="app-main">
        <header class="topbar">
            <button type="button" class="icon-btn menu-toggle" aria-label="Abrir menú" aria-controls="sidebar" aria-expanded="false" data-sidebar-toggle><?= icon('menu') ?></button>
            <div class="topbar-title">
                <h1><?= e($title) ?></h1>
                <?php if (!empty($opts['subtitle'])): ?><p><?= e($opts['subtitle']) ?></p><?php endif; ?>
            </div>
            <?php if (!empty($opts['actions'])): ?><div class="topbar-actions"><?= $opts['actions'] ?></div><?php endif; ?>
        </header>
        <main class="content" id="contenido">
            <?= render_flash() ?>
<?php
}

function layout_end(): void
{
    ?>
        </main>
    </div>
</div>
</body>
</html>
<?php
}
