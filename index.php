<?php
require __DIR__ . '/inc.php';

if ($u = current_user()) go($u['rol'] === 'admin' ? 'admin/index.php' : 'evaluado/index.php');

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $_SESSION['intentos'] = ($_SESSION['intentos'] ?? 0) + 1;
    if ($_SESSION['intentos'] > 8) {
        $err = 'Demasiados intentos. Espera unos minutos e inténtalo de nuevo.';
    } else {
        $st = db()->prepare('SELECT * FROM usuarios WHERE usuario = ? AND activo = 1');
        $st->execute([trim($_POST['usuario'] ?? '')]);
        $r = $st->fetch();
        $vigente = $r && (!$r['expira_en'] || strtotime($r['expira_en']) > time());
        if ($r && $vigente && password_verify($_POST['clave'] ?? '', $r['clave_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user'] = ['id' => (int)$r['id'], 'usuario' => $r['usuario'], 'nombre' => $r['nombre'], 'rol' => $r['rol']];
            $_SESSION['intentos'] = 0;
            go($r['rol'] === 'admin' ? 'admin/index.php' : 'evaluado/index.php');
        }
        usleep(400000);
        $err = 'Usuario o clave incorrectos, o el acceso ya venció.';
    }
}
if (isset($_GET['expirado'])) $err = 'Tu acceso ya no está vigente. Solicita uno nuevo a DPRH.';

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
