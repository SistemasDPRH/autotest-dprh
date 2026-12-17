<?php
// Instalador: crea la base de datos, las tablas, el administrador DPRH y datos de ejemplo.
// BORRA ESTE ARCHIVO cuando termines.
declare(strict_types=1);
$cfgExterno = dirname(__DIR__) . '/autotest-config.php';   // misma regla que usa el sistema
$cfg = require (is_file($cfgExterno) ? $cfgExterno : __DIR__ . '/config.php');
require __DIR__ . '/seed.php';
function h($s){return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');}
header('X-Content-Type-Options: nosniff'); header('X-Frame-Options: DENY'); header('Cache-Control: no-store'); header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$msg = ''; $hecho = false;

// Si el sistema ya está instalado (existe un administrador), el instalador se niega a trabajar.
try {
    $c0 = $cfg['db'];
    $chk = new PDO("mysql:host={$c0['host']};dbname={$c0['name']};charset={$c0['charset']}", $c0['user'], $c0['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $yaInstalado = (bool)$chk->query("SELECT COUNT(*) FROM usuarios WHERE rol = 'admin'")->fetchColumn();
} catch (Throwable $e) { $yaInstalado = false; }
if ($yaInstalado) {
    http_response_code(403);
    exit('<!doctype html><meta charset="utf-8"><title>Instalado</title><p style="font-family:sans-serif;padding:2rem">El sistema ya está instalado. Borra install.php del servidor.</p>');
}

// Revisión de requisitos del equipo o servidor (lo que más falla al instalar)
function diag_mysql(array $c): array {
    try {
        new PDO("mysql:host={$c['host']};charset={$c['charset']}", $c['user'], $c['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        return [true, 'Conexión con MySQL correcta'];
    } catch (PDOException $e) {
        error_log('[AutoTest] instalación: ' . $e->getMessage());
        $n = (int)($e->errorInfo[1] ?? 0);
        return [false, $n === 2002 ? 'No se pudo conectar: MySQL no está encendido, o el host o puerto de config.php son incorrectos. En XAMPP, pulsa Start junto a MySQL.'
                     : ($n === 1045 ? 'MySQL rechazó el usuario o la contraseña que pusiste en config.php.'
                     : 'No se pudo conectar a MySQL. Revisa los datos de conexión en config.php.')];
    }
}
[$mysqlOk, $mysqlTxt] = diag_mysql($cfg['db']);
$req = [   // [texto, cumple, crítico]
    ['PHP 8.1 o superior (este equipo tiene ' . PHP_VERSION . ')', version_compare(PHP_VERSION, '8.1.0', '>='), true],
    ['Extensión pdo_mysql (conexión a MySQL)', extension_loaded('pdo_mysql'), true],
    ['Extensión ctype', extension_loaded('ctype'), true],
    ['Extensión iconv (acentos y eñes en el PDF)', extension_loaded('iconv'), false],
    ['Carpeta datos/sql con permiso de escritura (para subir los .sql de pruebas)', is_writable(__DIR__ . '/datos/sql'), false],
    [$mysqlTxt, $mysqlOk, true],
];
$bloquea = (bool)array_filter($req, fn($r) => $r[2] && !$r[1]);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $clave = $_POST['clave'] ?? '';
    if ($bloquea) {
        $msg = 'Corrige los puntos marcados con ✗ antes de instalar.';
    } elseif (strlen($clave) < 10) {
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
            error_log('[AutoTest] instalación: ' . $e->getMessage());
            $msg = 'No se pudo instalar. Revisa los datos de conexión en config.php y que el usuario de MySQL pueda crear la base de datos y las tablas.';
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
  <h2 style="margin-top:0">1. Requisitos</h2>
  <ul style="list-style:none;padding:0;margin:0 0 12px">
  <?php foreach ($req as [$txt, $ok, $crit]): ?>
    <li style="padding:3px 0;color:<?= $ok ? 'var(--ok)' : ($crit ? 'var(--error)' : 'var(--azul-prof)') ?>">
      <strong><?= $ok ? '✓' : ($crit ? '✗' : '⚠') ?></strong> <?= h($txt) ?><?= (!$ok && !$crit) ? ' — no es indispensable, pero conviene arreglarlo' : '' ?>
    </li>
  <?php endforeach; ?>
  </ul>
  <h2>2. Contraseña del administrador <?=h($cfg['admin_usuario'])?></h2>
  <form method="post">
    <label for="c1">Contraseña (mínimo 10 caracteres)</label><input id="c1" type="password" name="clave" required minlength="10" autocomplete="new-password">
    <label for="c2">Repite la contraseña</label><input id="c2" type="password" name="clave2" required minlength="10" autocomplete="new-password">
    <p><button class="btn"<?= $bloquea ? ' disabled' : '' ?>>Instalar</button></p>
  </form>
<?php endif; ?>
</div></div></main></body></html>
