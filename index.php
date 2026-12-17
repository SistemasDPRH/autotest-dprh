<?php
require __DIR__ . '/inc.php';

if ($u = current_user()) go($u['rol'] === 'admin' ? 'admin/index.php' : 'evaluado/index.php');

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $usuarioIn = trim((string)($_POST['usuario'] ?? ''));
    if (login_bloqueado()) {
        $err = 'Demasiados intentos fallidos. Espera 15 minutos e inténtalo de nuevo.';
    } else {
        $st = db()->prepare('SELECT * FROM usuarios WHERE usuario = ? AND activo = 1');
        $st->execute([$usuarioIn]);
        $r = $st->fetch();
        // Se verifica una clave aunque el usuario no exista, para que el tiempo de respuesta no delate si existe.
        $hash = $r['clave_hash'] ?? '$2y$10$92AN7zv6OEEJ6YB4iK6lw.Rd.78LM8e74O1X8n1A7BhpDaZKPPP7.';
        $claveOk = password_verify((string)($_POST['clave'] ?? ''), $hash);
        $vigente = $r && (!$r['expira_en'] || strtotime($r['expira_en']) > time());
        if ($r && $claveOk && $vigente) {
            session_regenerate_id(true);
            if (password_needs_rehash($r['clave_hash'], PASSWORD_DEFAULT)) {
                db()->prepare('UPDATE usuarios SET clave_hash = ? WHERE id = ?')->execute([password_hash((string)$_POST['clave'], PASSWORD_DEFAULT), $r['id']]);
            }
            $_SESSION['user'] = ['id' => (int)$r['id'], 'usuario' => $r['usuario'], 'nombre' => $r['nombre'], 'rol' => $r['rol']];
            $_SESSION['ultima'] = time();
            go($r['rol'] === 'admin' ? 'admin/index.php' : 'evaluado/index.php');
        }
        login_fallo($usuarioIn);
        $err = 'Usuario o clave incorrectos, o el acceso ya venció.';
    }
}
if (isset($_GET['expirado'])) $err = 'Tu acceso ya no está vigente. Solicita uno nuevo a DPRH.';
if (isset($_GET['inactivo'])) $err = 'Tu sesión se cerró por inactividad. Vuelve a entrar.';

page_head('Iniciar sesión');
?>
<div class="login">
  <div class="panel">
    <h1>Iniciar sesión</h1>
    <?php if ($err): ?><div class="msg error"><?= e($err) ?></div><?php endif; ?>
    <form method="post" autocomplete="off">
      <?= csrf_field() ?>
      <label for="u">Usuario</label>
      <input id="u" type="text" name="usuario" required autofocus autocapitalize="characters">
      <label for="c">Clave</label>
      <input id="c" type="password" name="clave" required>
      <p><button class="btn">Entrar</button></p>
    </form>
    <p>Si vas a presentar tus pruebas, usa el usuario y la clave que te entregó DPRH.</p>
  </div>
</div>
<?php page_foot();
