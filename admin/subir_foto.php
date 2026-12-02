<?php
/**
 * Cambia la foto de perfil de un usuario (solo administrador, POST + CSRF).
 * Lo usan los formularios de gestion_usuarios.php, editar_alumno.php y editar_maestro.php.
 */
require_once __DIR__ . '/_personas.php';
$admin = require_role('admin');

const FOTO_MAX_BYTES = 2 * 1024 * 1024;
const FOTO_TIPOS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

$id = input_int('id', 0) ?? 0;
$volver = match (input_str('volver')) {
    'alumno'  => 'admin/editar_alumno.php?id=' . $id,
    'maestro' => 'admin/editar_maestro.php?id=' . $id,
    default   => 'admin/gestion_usuarios.php',
};

if (!is_post()) {
    redirect('admin/gestion_usuarios.php');
}
csrf_verify();

$u = $id > 0 ? personas_buscar($pdo, $id) : null;
if (!$u) {
    flash('error', 'El usuario no existe.');
    redirect('admin/gestion_usuarios.php');
}

$archivo = $_FILES['foto'] ?? null;
$codigo = is_array($archivo) && is_int($archivo['error'] ?? null) ? $archivo['error'] : UPLOAD_ERR_NO_FILE;
$error = match ($codigo) {
    UPLOAD_ERR_OK                           => null,
    UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'La foto pesa más de lo permitido (máximo 2 MB).',
    UPLOAD_ERR_NO_FILE                      => 'Selecciona una imagen.',
    UPLOAD_ERR_PARTIAL                      => 'La imagen no se subió completa. Inténtalo de nuevo.',
    default                                 => 'No se pudo recibir la imagen (código ' . $codigo . ').',
};

$ext = null;
if ($error === null) {
    if (!is_uploaded_file($archivo['tmp_name'])) {
        $error = 'Archivo no válido.';
    } elseif ($archivo['size'] > FOTO_MAX_BYTES || $archivo['size'] <= 0) {
        $error = 'La foto debe pesar como máximo 2 MB.';
    } else {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($archivo['tmp_name']);
        $ext = FOTO_TIPOS[$mime] ?? null;
        if ($ext === null || @getimagesize($archivo['tmp_name']) === false) {
            $error = 'Formato no permitido. Usa una imagen JPG, PNG o WebP.';
        }
    }
}

if ($error !== null) {
    flash('error', $error);
    redirect($volver);
}

$dir = APP_ROOT . '/assets/uploads';
if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
    flash('error', 'No existe la carpeta de fotos y no se pudo crear.');
    redirect($volver);
}

$nombre = bin2hex(random_bytes(16)) . '.' . $ext;
if (!move_uploaded_file($archivo['tmp_name'], $dir . '/' . $nombre)) {
    flash('error', 'No se pudo guardar la foto en el servidor.');
    redirect($volver);
}

try {
    $pdo->prepare('UPDATE usuarios SET foto = ? WHERE id = ?')->execute([$nombre, $id]);
} catch (PDOException $ex) {
    @unlink($dir . '/' . $nombre);
    throw $ex;
}
personas_borrar_foto($pdo, $u['foto'], $id);

if ($id === $admin['id']) {
    $_SESSION['foto'] = $nombre;
}
flash('success', 'Se actualizó la foto de ' . $u['nombre'] . ' ' . $u['apellido'] . '.');
redirect($volver);
