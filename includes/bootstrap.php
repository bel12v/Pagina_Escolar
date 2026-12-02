<?php
/**
 * Arranque común de todas las páginas: sesión segura, conexión PDO y utilidades.
 * Uso:  require_once __DIR__ . '/../includes/bootstrap.php';
 */

declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('APP_NAME', 'COBACH BC');

// ---------- Sesión ----------
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

date_default_timezone_set('America/Tijuana');

require_once APP_ROOT . '/config/db.php';   // define $pdo y $conn

// ---------- URLs ----------
/** URL base de la app (p. ej. "/Pagina_Escolar/"), funciona con Apache, symlinks y php -S. */
function base_url(string $path = ''): string
{
    static $base = null;
    if ($base === null) {
        $script = realpath($_SERVER['SCRIPT_FILENAME'] ?? '') ?: '';
        $root   = realpath(APP_ROOT) ?: APP_ROOT;
        $rel    = ltrim(str_replace('\\', '/', substr($script, strlen($root))), '/');
        $name   = $_SERVER['SCRIPT_NAME'] ?? '/';
        $base   = ($rel !== '' && str_ends_with($name, $rel)) ? substr($name, 0, -strlen($rel)) : '/';
        $base   = rtrim($base, '/') . '/';
    }
    return $base . ltrim($path, '/');
}

function asset(string $path): string
{
    $file = APP_ROOT . '/assets/' . ltrim($path, '/');
    $v = is_file($file) ? '?v=' . filemtime($file) : '';
    return base_url('assets/' . ltrim($path, '/')) . $v;
}

function redirect(string $path): never
{
    $url = preg_match('#^(https?:)?/#', $path) ? $path : base_url($path);
    header('Location: ' . $url);
    exit;
}

// ---------- Salida segura ----------
/** Escapa texto para HTML. Úsalo en TODO dato que venga de la BD o del usuario. */
function e(mixed $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------- Autenticación y roles ----------
const ROLES = ['admin' => 'Administrador', 'docente' => 'Docente', 'alumno' => 'Alumno'];

function current_user(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    return [
        'id'       => (int)$_SESSION['user_id'],
        'nombre'   => $_SESSION['nombre'] ?? '',
        'apellido' => $_SESSION['apellido'] ?? '',
        'email'    => $_SESSION['email'] ?? '',
        'rol'      => $_SESSION['rol'] ?? '',
        'foto'     => $_SESSION['foto'] ?? null,
    ];
}

/** Exige sesión con uno de los roles indicados. En páginas redirige al login; en APIs responde 401/403 JSON. */
function require_role(string|array $roles, bool $api = false): array
{
    $roles = (array)$roles;
    $user = current_user();
    if (!$user) {
        if ($api) json_response(['status' => 'error', 'message' => 'No autenticado'], 401);
        redirect('index.php');
    }
    if (!in_array($user['rol'], $roles, true)) {
        if ($api) json_response(['status' => 'error', 'message' => 'No autorizado'], 403);
        redirect(home_for_role($user['rol']));
    }
    return $user;
}

function home_for_role(string $rol): string
{
    return match ($rol) {
        'admin'   => 'admin/index.php',
        'docente' => 'maestro/index.php',
        'alumno'  => 'alumno/index.php',
        default   => 'index.php',
    };
}

/** Guarda en sesión los datos del usuario tras un login correcto. */
function login_user(array $u): void
{
    session_regenerate_id(true);
    $_SESSION['user_id']  = (int)$u['id'];
    $_SESSION['nombre']   = $u['nombre'];
    $_SESSION['apellido'] = $u['apellido'];
    $_SESSION['email']    = $u['email'];
    $_SESSION['rol']      = $u['rol'];
    $_SESSION['foto']     = $u['foto'];
}

// ---------- Contraseñas ----------
function hash_password(string $plain): string
{
    return password_hash($plain, PASSWORD_DEFAULT);
}

/** Verifica contra password_hash y, por compatibilidad, contra los MD5 antiguos. */
function verify_password(string $plain, string $hash): bool
{
    if (preg_match('/^[a-f0-9]{32}$/i', $hash)) {
        return hash_equals(strtolower($hash), md5($plain));
    }
    return password_verify($plain, $hash);
}

function password_needs_upgrade(string $hash): bool
{
    return preg_match('/^[a-f0-9]{32}$/i', $hash) === 1 || password_needs_rehash($hash, PASSWORD_DEFAULT);
}

// ---------- CSRF ----------
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

/** Valida el token en POST (campo "csrf" o cabecera X-CSRF-Token). Corta la petición si no coincide. */
function csrf_verify(bool $api = false): void
{
    $sent = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        if ($api) json_response(['status' => 'error', 'message' => 'Token de seguridad inválido. Recarga la página.'], 403);
        flash('error', 'La sesión del formulario expiró. Inténtalo de nuevo.');
        redirect($_SERVER['HTTP_REFERER'] ?? 'index.php');
    }
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

// ---------- Mensajes flash ----------
/** flash('success'|'error'|'warning'|'info', 'texto') para guardar; flash() para leer y vaciar. */
function flash(?string $type = null, ?string $message = null): array
{
    if ($type !== null) {
        $_SESSION['flash'][] = ['type' => $type, 'message' => (string)$message];
        return [];
    }
    $msgs = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $msgs;
}

// ---------- Entrada ----------
function input_str(string $key, string $default = '', ?array $src = null): string
{
    $src ??= $_POST;
    $v = $src[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

function input_int(string $key, ?int $default = null, ?array $src = null): ?int
{
    $src ??= $_POST;
    $v = $src[$key] ?? null;
    if ($v === null || $v === '' || !is_scalar($v) || filter_var($v, FILTER_VALIDATE_INT) === false) {
        return $default;
    }
    return (int)$v;
}

// ---------- Presentación ----------
/** Icono SVG del sprite assets/img/icons.svg. */
function icon(string $name, string $class = ''): string
{
    $cls = trim('icon ' . $class);
    return '<svg class="' . e($cls) . '" aria-hidden="true" focusable="false"><use href="' . e(asset('img/icons.svg')) . '#' . e($name) . '"></use></svg>';
}

/** URL de la foto de perfil; si no existe el archivo usa el avatar genérico (evita el bucle de onerror). */
function avatar_url(?string $foto): string
{
    $foto = basename((string)$foto);
    if ($foto !== '' && $foto !== 'default.jpg' && is_file(APP_ROOT . '/assets/uploads/' . $foto)) {
        return base_url('assets/uploads/' . rawurlencode($foto));
    }
    return asset('img/avatar.svg');
}

/** Promedio de las unidades capturadas (ignora las vacías). Devuelve null si no hay ninguna. */
function promedio(array $notas): ?float
{
    $vals = array_values(array_filter($notas, static fn($n) => $n !== null && $n !== '' && is_numeric($n)));
    return $vals ? round(array_sum($vals) / count($vals), 2) : null;
}

const CALIFICACION_APROBATORIA = 6.0;

function fecha(?string $valor, string $formato = 'd/m/Y'): string
{
    if (!$valor) return '—';
    $ts = strtotime($valor);
    return $ts ? date($formato, $ts) : '—';
}

function dinero(float|string|null $monto): string
{
    return '$' . number_format((float)$monto, 2);
}

/** Etiqueta de estado con color. */
function badge(string $texto, string $tipo = 'neutral'): string
{
    return '<span class="badge badge-' . e($tipo) . '">' . e($texto) . '</span>';
}
