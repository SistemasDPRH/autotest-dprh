<?php
require __DIR__ . '/../inc.php';
require_role('admin');
$db = db();

function generar(int $n, string $alfabeto = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'): string {
    $s = '';
    for ($i = 0; $i < $n; $i++) $s .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
    return $s;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $accion = $_POST['accion'] ?? '';

    if ($accion === 'crear') {
        $bat = (int)($_POST['bateria'] ?? 0);
        $horas = max(1, min(720, (int)($_POST['horas'] ?? cfg()['horas_vigencia'])));
        $nombre = trim($_POST['nombre'] ?? '');
        $existe = $db->prepare('SELECT id FROM baterias WHERE id = ?');
        $existe->execute([$bat]);
        if (!$existe->fetch()) { flash('error', 'Elige una batería válida.'); go('admin/index.php'); }

        $clave = generar(8);
        for ($intento = 0; $intento < 5; $intento++) {
            $usuario = 'T-' . generar(5);
            try {
                $db->beginTransaction();
                $db->prepare("INSERT INTO usuarios (usuario,nombre,rol,clave_hash,expira_en) VALUES (?,?,'evaluado',?, DATE_ADD(NOW(), INTERVAL ? HOUR))")
                   ->execute([$usuario, $nombre, password_hash($clave, PASSWORD_DEFAULT), $horas]);
                $uid = (int)$db->lastInsertId();
                $db->prepare('INSERT INTO asignaciones (usuario_id,bateria_id) VALUES (?,?)')->execute([$uid, $bat]);
                $db->commit();
                flash('cred', ['usuario' => $usuario, 'clave' => $clave, 'nombre' => $nombre, 'horas' => $horas]);
                break;
            } catch (PDOException $ex) {
                $db->rollBack();
                if ($intento === 4) flash('error', 'No se pudo crear el usuario. Inténtalo de nuevo.');
            }
        }
    } elseif ($accion === 'eliminar') {
        // Borra al evaluado y, en cascada, su asignación y todas sus respuestas
        $db->prepare("DELETE FROM usuarios WHERE id = ? AND rol = 'evaluado'")->execute([(int)($_POST['uid'] ?? 0)]);
        flash('ok', 'Evaluado y sus respuestas eliminados.');
    } elseif ($accion === 'revocar') {
        $db->prepare("UPDATE usuarios SET activo = 0 WHERE id = ? AND rol = 'evaluado'")->execute([(int)($_POST['uid'] ?? 0)]);
        flash('ok', 'Acceso revocado.');
    }
    go('admin/index.php');
}

$cred = flash('cred'); $ok = flash('ok'); $error = flash('error');
$baterias = $db->query('SELECT id, nombre FROM baterias ORDER BY nombre')->fetchAll();
$filas = $db->query("
  SELECT a.id, u.id uid, u.usuario, u.nombre, u.activo, u.expira_en, b.nombre bateria,
    (SELECT COUNT(*) FROM bateria_pruebas bp WHERE bp.bateria_id = a.bateria_id) total,
    (SELECT COUNT(*) FROM pruebas_terminadas pt WHERE pt.asignacion_id = a.id) hechas,
    (SELECT COUNT(*) FROM respuestas r WHERE r.asignacion_id = a.id) resp
  FROM asignaciones a
  JOIN usuarios u ON u.id = a.usuario_id
  JOIN baterias b ON b.id = a.bateria_id
  ORDER BY a.id DESC")->fetchAll();

page_head('Panel de DPRH', nav_admin());
?>
<h1>Evaluados</h1>
<?php if (is_file(__DIR__ . '/../install.php')): ?><div class="msg error" role="alert"><strong>Seguridad:</strong> borra <code>install.php</code> del servidor. Ya no se necesita y no debe quedar publicado.</div><?php endif; ?>

<?php if ($error): ?><div class="msg error"><?= e($error) ?></div><?php endif; ?>
<?php if ($ok): ?><div class="msg ok"><?= e($ok) ?></div><?php endif; ?>
<?php if ($cred): ?>
  <div class="panel beige">
    <strong>Acceso creado<?= $cred['nombre'] ? ' para ' . e($cred['nombre']) : '' ?>.</strong>
    Copia estos datos ahora: la clave no se vuelve a mostrar.
    <p><span class="cred">Usuario: <?= e($cred['usuario']) ?><br>Clave: <?= e($cred['clave']) ?></span></p>
    <small>Vigente durante <?= (int)$cred['horas'] ?> horas desde este momento.</small>
  </div>
<?php endif; ?>

<form method="post" class="panel">
  <?= csrf_field() ?><input type="hidden" name="accion" value="crear">
  <h2 style="margin-top:0">Crear usuario temporal</h2>
  <div class="fila">
    <div><label for="n">Nombre del candidato (opcional)</label><input id="n" type="text" name="nombre" maxlength="120"></div>
    <div><label for="b">Batería de pruebas</label>
      <select id="b" name="bateria" required>
        <?php foreach ($baterias as $b): ?><option value="<?= (int)$b['id'] ?>"><?= e($b['nombre']) ?></option><?php endforeach; ?>
      </select></div>
    <div style="flex:0 1 140px"><label for="h">Vigencia (horas)</label><input id="h" type="number" name="horas" min="1" max="720" value="<?= (int)cfg()['horas_vigencia'] ?>"></div>
    <div style="flex:0 0 auto"><button class="btn">Crear acceso</button></div>
  </div>
</form>

<div class="tabla">
<table class="apilar">
  <thead><tr><th>Usuario</th><th>Candidato</th><th>Batería</th><th>Estado</th><th>Vence</th><th></th></tr></thead>
  <tbody>
  <?php if (!$filas): ?><tr><td colspan="6" style="display:block">Aún no hay evaluados. Crea el primer acceso con el formulario de arriba.</td></tr><?php endif; ?>
  <?php foreach ($filas as $f):
      $venc = $f['expira_en'] && strtotime($f['expira_en']) < time();
      $completa = $f['total'] > 0 && $f['hechas'] >= $f['total'];
      if (!$f['activo']) { $est = 'Revocado'; $cl = 'mal'; }
      elseif ($completa) { $est = 'Completada'; $cl = 'ok'; }
      elseif ($venc) { $est = 'Vencida'; $cl = 'mal'; }
      elseif ($f['resp'] > 0) { $est = 'En curso (' . $f['hechas'] . '/' . $f['total'] . ')'; $cl = ''; }
      else { $est = 'Pendiente'; $cl = ''; }
  ?>
    <tr>
      <td data-label="Usuario"><strong><?= e($f['usuario']) ?></strong></td>
      <td data-label="Candidato"><?= e($f['nombre'] ?: '—') ?></td>
      <td data-label="Batería"><?= e($f['bateria']) ?></td>
      <td data-label="Estado"><span class="etq <?= $cl ?>"><?= e($est) ?></span></td>
      <td data-label="Vence"><?= e(date('d/m/Y H:i', strtotime($f['expira_en']))) ?></td>
      <td class="acciones">
        <a class="btn sec" href="resultado.php?a=<?= (int)$f['id'] ?>">Ver respuestas</a>
        <a class="btn sec" href="reporte.php?a=<?= (int)$f['id'] ?>">PDF</a>
        <?php if ($f['activo'] && !$completa): ?>
        <form method="post" style="display:inline" data-confirm="¿Revocar este acceso?">
          <?= csrf_field() ?><input type="hidden" name="accion" value="revocar"><input type="hidden" name="uid" value="<?= (int)$f['uid'] ?>">
          <button class="btn peligro">Revocar</button>
        </form>
        <?php endif; ?>
        <form method="post" style="display:inline" data-confirm="¿Eliminar a este evaluado y TODAS sus respuestas? No se puede deshacer.">
          <?= csrf_field() ?><input type="hidden" name="accion" value="eliminar"><input type="hidden" name="uid" value="<?= (int)$f['uid'] ?>">
          <button class="btn sec">Eliminar</button>
        </form>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php page_foot();
