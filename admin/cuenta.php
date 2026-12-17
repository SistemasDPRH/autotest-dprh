<?php
require __DIR__ . '/../inc.php';
$u = require_role('admin');
$db = db();
$err = ''; $ok = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $st = $db->prepare('SELECT clave_hash FROM usuarios WHERE id = ?');
    $st->execute([$u['id']]);
    $hash = (string)$st->fetchColumn();
    $actual = (string)($_POST['actual'] ?? ''); $nueva = (string)($_POST['nueva'] ?? ''); $nueva2 = (string)($_POST['nueva2'] ?? '');
    if (!password_verify($actual, $hash)) $err = 'La contraseña actual no es correcta.';
    elseif (strlen($nueva) < 10) $err = 'La nueva contraseña debe tener al menos 10 caracteres.';
    elseif ($nueva !== $nueva2) $err = 'La confirmación no coincide con la nueva contraseña.';
    elseif ($nueva === $actual) $err = 'La nueva contraseña debe ser distinta de la actual.';
    else {
        $db->prepare('UPDATE usuarios SET clave_hash = ? WHERE id = ?')->execute([password_hash($nueva, PASSWORD_DEFAULT), $u['id']]);
        session_regenerate_id(true);
        $ok = 'Contraseña actualizada.';
    }
}

page_head('Mi cuenta', nav_admin());
?>
<h1>Mi cuenta</h1>
<div class="panel" style="max-width:520px">
  <h2 style="margin-top:0">Cambiar contraseña de <?= e($u['usuario']) ?></h2>
  <?php if ($err): ?><div class="msg error" role="alert"><?= e($err) ?></div><?php endif; ?>
  <?php if ($ok): ?><div class="msg ok"><?= e($ok) ?></div><?php endif; ?>
  <form method="post" autocomplete="off">
    <?= csrf_field() ?>
    <label for="a">Contraseña actual</label><input id="a" type="password" name="actual" required autocomplete="current-password">
    <label for="n">Nueva contraseña (mínimo 10 caracteres)</label><input id="n" type="password" name="nueva" required minlength="10" autocomplete="new-password">
    <label for="n2">Repite la nueva contraseña</label><input id="n2" type="password" name="nueva2" required minlength="10" autocomplete="new-password">
    <p><button class="btn">Cambiar contraseña</button></p>
  </form>
  <p><small>Usa una frase larga que no uses en otros sitios. Si sospechas que alguien la conoce, cámbiala de inmediato.</small></p>
</div>
<?php page_foot();
