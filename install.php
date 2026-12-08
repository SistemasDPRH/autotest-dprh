<?php
// Instalador: crea la base de datos, las tablas, el administrador DPRH y datos de ejemplo.
// BORRA ESTE ARCHIVO cuando termines.
declare(strict_types=1);
$cfg = require __DIR__ . '/config.php';
require __DIR__ . '/seed.php';
function h($s){return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');}
$msg = ''; $hecho = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $clave = $_POST['clave'] ?? '';
    if (strlen($clave) < 10) {
        $msg = 'La contraseña debe tener al menos 10 caracteres.';
    } elseif ($clave !== ($_POST['clave2'] ?? '')) {
        $msg = 'Las contraseñas no coinciden.';
    } else {
        try {
            $c = $cfg['db'];
            $pdo = new PDO("mysql:host={$c['host']};charset={$c['charset']}", $c['user'], $c['pass'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
            $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$c['name']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo->exec("USE `{$c['name']}`");
            foreach (array_filter(array_map('trim', explode(';', file_get_contents(__DIR__ . '/sql/schema.sql')))) as $sql) $pdo->exec($sql);
            $ya = $pdo->query("SELECT COUNT(*) FROM usuarios WHERE rol='admin'")->fetchColumn();
            if ($ya) { $msg = 'Ya existe un administrador. Borra install.php.'; }
            else {
                $pdo->prepare("INSERT INTO usuarios (usuario,nombre,rol,clave_hash) VALUES (?,?,'admin',?)")
                    ->execute([$cfg['admin_usuario'], 'Administrador DPRH', password_hash($clave, PASSWORD_DEFAULT)]);
                if (!$pdo->query('SELECT COUNT(*) FROM pruebas')->fetchColumn()) seed_pruebas($pdo);
                $hecho = true;
            }
        } catch (Throwable $e) {
            $msg = 'No se pudo instalar: ' . $e->getMessage();
        }
    }
}
?><!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Instalar · AutoTest DPRH</title><link rel="stylesheet" href="assets/style.css"></head><body>
<header class="top"><div class="top-in"><span class="marca">DPRH<small>AutoTest · instalación</small></span></div></header>
<main class="wrap"><div class="login"><div class="panel">
<?php if ($hecho): ?>
  <h1>Instalación lista</h1>
  <div class="msg ok">Se creó el administrador <strong><?=h($cfg['admin_usuario'])?></strong> y las pruebas de ejemplo.</div>
  <p><strong>Borra <code>install.php</code> del servidor</strong> y entra al sistema.</p>
  <a class="btn" href="index.php">Ir al inicio de sesión</a>
<?php else: ?>
  <h1>Instalar AutoTest DPRH</h1>
  <?php if ($msg): ?><div class="msg error"><?=h($msg)?></div><?php endif; ?>
  <p>Define la contraseña del administrador <strong><?=h($cfg['admin_usuario'])?></strong>. Revisa antes los datos de conexión en <code>config.php</code>.</p>
  <form method="post">
    <label for="c1">Contraseña (mínimo 10 caracteres)</label><input id="c1" type="password" name="clave" required minlength="10" autocomplete="new-password">
    <label for="c2">Repite la contraseña</label><input id="c2" type="password" name="clave2" required minlength="10" autocomplete="new-password">
    <p><button class="btn">Instalar</button></p>
  </form>
<?php endif; ?>
</div></div></main></body></html>
