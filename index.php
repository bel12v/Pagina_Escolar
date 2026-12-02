<?php
require_once __DIR__ . '/includes/layout.php';

const MAX_INTENTOS = 5;
const MINUTOS_BLOQUEO = 15;

if ($u = current_user()) {
    redirect(home_for_role($u['rol']));
}

$error = '';
$email = '';

if (is_post()) {
    csrf_verify();
    $email = input_str('email');
    $password = (string)($_POST['password'] ?? '');

    $stmt = $pdo->prepare('SELECT * FROM usuarios WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if ($user && !empty($user['bloqueado_hasta']) && strtotime($user['bloqueado_hasta']) > time()) {
        $error = 'Demasiados intentos fallidos. Intenta de nuevo después de las ' . date('H:i', strtotime($user['bloqueado_hasta'])) . '.';
    } elseif (!$user || !verify_password($password, $user['password'])) {
        if ($user) {
            $intentos = (int)$user['intentos_fallidos'] + 1;
            if ($intentos >= MAX_INTENTOS) {
                $pdo->prepare('UPDATE usuarios SET intentos_fallidos = 0, bloqueado_hasta = DATE_ADD(NOW(), INTERVAL ' . MINUTOS_BLOQUEO . ' MINUTE) WHERE id = ?')
                    ->execute([$user['id']]);
                $error = 'Demasiados intentos fallidos. Tu cuenta quedó bloqueada ' . MINUTOS_BLOQUEO . ' minutos.';
            } else {
                $pdo->prepare('UPDATE usuarios SET intentos_fallidos = ? WHERE id = ?')->execute([$intentos, $user['id']]);
            }
        }
        $error = $error ?: 'Correo o contraseña incorrectos.';
    } elseif ($user['estado'] !== 'vigente') {
        $error = 'Tu cuenta está inactiva. Acude a control escolar.';
    } else {
        $nuevoHash = password_needs_upgrade($user['password']) ? hash_password($password) : $user['password'];
        $pdo->prepare('UPDATE usuarios SET intentos_fallidos = 0, bloqueado_hasta = NULL, password = ? WHERE id = ?')
            ->execute([$nuevoHash, $user['id']]);
        login_user($user);
        redirect(home_for_role($user['rol']));
    }
}

html_head('Acceso');
?>
<div class="auth">
    <section class="auth-hero">
        <div>
            <img src="<?= e(base_url('Logo-OF-Cobach.jpeg')) ?>" alt="<?= e(APP_NAME) ?>">
        </div>
        <div>
            <h1>Educación que <span>conecta</span>. Conocimiento que <span>transforma</span>.</h1>
            <p>Plataforma de administración escolar para alumnos, docentes y control escolar.</p>
            <div class="auth-features">
                <div class="auth-feature"><?= icon('chart') ?><div><strong>Calificaciones al día</strong>Consulta tus unidades y promedio en cualquier momento.</div></div>
                <div class="auth-feature"><?= icon('calendar') ?><div><strong>Horario de clases</strong>Materias, salones y docentes de tu grupo.</div></div>
                <div class="auth-feature"><?= icon('receipt') ?><div><strong>Reinscripción en línea</strong>Elige tus materias y descarga tu recibo de pago.</div></div>
            </div>
            <div class="auth-links">
                <a href="https://l23212445.wixsite.com/conocenos" target="_blank" rel="noopener">Conoce tu escuela</a>
                <a href="https://sites.google.com/tectijuana.edu.mx/contacto/inicio" target="_blank" rel="noopener">Contacto</a>
            </div>
        </div>
    </section>

    <section class="auth-panel">
        <div class="auth-card">
            <h2>Iniciar sesión</h2>
            <p>Ingresa con tus credenciales institucionales.</p>

            <?php if ($error): ?>
                <div class="alert alert-error" role="alert"><?= icon('alert-circle') ?><div><?= e($error) ?></div></div>
            <?php endif; ?>

            <form method="post" novalidate>
                <?= csrf_field() ?>
                <div class="field">
                    <label for="email">Correo electrónico</label>
                    <div class="input-icon"><?= icon('mail') ?><input class="input" type="email" id="email" name="email" value="<?= e($email) ?>" placeholder="nombre@cobach.edu" autocomplete="username" required autofocus></div>
                </div>
                <div class="field">
                    <label for="password">Contraseña</label>
                    <div class="input-icon"><?= icon('lock') ?><input class="input" type="password" id="password" name="password" placeholder="Tu contraseña" autocomplete="current-password" required></div>
                </div>
                <button type="submit" name="login" value="1" class="btn btn-primary btn-block">Entrar <?= icon('arrow-right') ?></button>
            </form>

            <div class="auth-foot">
                Las cuentas las crea control escolar. Si olvidaste tu contraseña o no tienes cuenta, acude a la oficina de control escolar de tu plantel.
            </div>
        </div>
    </section>
</div>
</body>
</html>
