<?php
require __DIR__ . '/../inc.php';
require __DIR__ . '/../importador.php';
require_role('admin');
$db = db();
$dirSql = __DIR__ . '/../datos/sql';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $accion = $_POST['accion'] ?? '';

    if ($accion === 'subir' && !empty($_FILES['sql']['name'][0])) {
        $n = 0;
        foreach ($_FILES['sql']['name'] as $i => $nombre) {
            $nombre = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($nombre));
            if (strtolower(pathinfo($nombre, PATHINFO_EXTENSION)) !== 'sql') continue;
            if ($_FILES['sql']['error'][$i] !== UPLOAD_ERR_OK || $_FILES['sql']['size'][$i] > 5 * 1024 * 1024) continue;
            if (move_uploaded_file($_FILES['sql']['tmp_name'][$i], "$dirSql/$nombre")) $n++;
        }
        flash('ok', $n ? "$n archivo(s) subido(s). Pulsa Importar pruebas." : 'No se subió ningún archivo .sql válido (máximo 5 MB cada uno).');
    } elseif ($accion === 'importar') {
        $log = importar_directorio($db, $dirSql);
        // Los .sql contienen reactivos de las pruebas: se borran del servidor una vez importados (si no hubo errores)
        if (!array_filter($log, fn($l) => $l[0] === 'error')) {
            foreach (glob($dirSql . '/*.sql') ?: [] as $f) @unlink($f);
            $log[] = ['aviso', 'Los archivos .sql se borraron del servidor después de importarlos.'];
        }
        flash('log', $log);
    } elseif ($accion === 'bateria') {
        $nombre = trim($_POST['nombre'] ?? '');
        $ids = array_values(array_unique(array_map('intval', $_POST['pruebas'] ?? [])));
        if ($nombre === '' || !$ids) {
            flash('error', 'Escribe un nombre y elige al menos una prueba.');
        } else {
            $db->beginTransaction();
            $db->prepare('INSERT INTO baterias (nombre) VALUES (?)')->execute([$nombre]);
            $bid = (int)$db->lastInsertId();
            $ins = $db->prepare('INSERT INTO bateria_pruebas (bateria_id,prueba_id,orden) SELECT ?, id, ? FROM pruebas WHERE id = ?');
            foreach ($ids as $o => $pid) $ins->execute([$bid, $o + 1, $pid]);
            $db->commit();
            flash('ok', 'Batería creada.');
        }
    }
    go('admin/pruebas.php');
}

$ok = flash('ok'); $error = flash('error'); $log = flash('log') ?: [];
$pruebas = $db->query('SELECT p.id, p.nombre, p.categoria, (SELECT COUNT(*) FROM reactivos r WHERE r.prueba_id = p.id) n FROM pruebas p ORDER BY p.id')->fetchAll();
$baterias = $db->query('SELECT b.id, b.nombre, GROUP_CONCAT(p.nombre ORDER BY bp.orden SEPARATOR ", ") pruebas
                        FROM baterias b LEFT JOIN bateria_pruebas bp ON bp.bateria_id = b.id LEFT JOIN pruebas p ON p.id = bp.prueba_id
                        GROUP BY b.id ORDER BY b.nombre')->fetchAll();
$pendientes = array_map('basename', glob($dirSql . '/*.sql') ?: []);

page_head('Pruebas y baterías', nav_admin());
?>
<h1>Pruebas y baterías</h1>
<?php if ($error): ?><div class="msg error"><?= e($error) ?></div><?php endif; ?>
<?php if ($ok): ?><div class="msg ok"><?= e($ok) ?></div><?php endif; ?>
<?php foreach ($log as [$tipo, $txt]): ?><div class="msg <?= $tipo === 'ok' ? 'ok' : ($tipo === 'error' ? 'error' : '') ?>" style="<?= $tipo === 'aviso' ? 'background:var(--beige)' : '' ?>"><?= e($txt) ?></div><?php endforeach; ?>

<div class="panel">
  <h2 style="margin-top:0">Importar pruebas desde SQL</h2>
  <p>Archivos en espera: <?= $pendientes ? e(implode(', ', $pendientes)) : 'ninguno' ?>.
     Por ahora se importan Killman, Kostick, Moss, IPV, Cleaver, Gordon, Proceso Pensante, Wonderlic, Razonamiento, Terman Merrill, 16FP, Ajustes, Edwards y Luscher; las pruebas que ya existen se omiten.</p>
  <form method="post" enctype="multipart/form-data" class="fila">
    <?= csrf_field() ?><input type="hidden" name="accion" value="subir">
    <div><label for="f">Subir archivos .sql</label><input id="f" type="file" name="sql[]" accept=".sql" multiple></div>
    <div style="flex:0 0 auto"><button class="btn sec">Subir</button></div>
  </form>
  <form method="post" style="margin-top:12px"><?= csrf_field() ?><input type="hidden" name="accion" value="importar"><button class="btn">Importar pruebas</button></form>
</div>

<h2>Pruebas disponibles</h2>
<div class="tabla"><table class="apilar">
  <thead><tr><th>Prueba</th><th>Categoría</th><th>Reactivos</th></tr></thead>
  <tbody><?php foreach ($pruebas as $p): ?><tr><td data-label="Prueba"><?= e($p['nombre']) ?></td><td data-label="Categoría"><?= e($p['categoria'] ?: '—') ?></td><td data-label="Reactivos"><?= (int)$p['n'] ?></td></tr><?php endforeach; ?></tbody>
</table></div>

<h2>Baterías</h2>
<div class="tabla"><table class="apilar">
  <thead><tr><th>Batería</th><th>Pruebas (en orden de aplicación)</th></tr></thead>
  <tbody><?php foreach ($baterias as $b): ?><tr><td data-label="Batería"><?= e($b['nombre']) ?></td><td data-label="Pruebas"><?= e($b['pruebas'] ?: '—') ?></td></tr><?php endforeach; ?></tbody>
</table></div>

<form method="post" class="panel" style="margin-top:20px">
  <?= csrf_field() ?><input type="hidden" name="accion" value="bateria">
  <h2 style="margin-top:0">Crear batería</h2>
  <label for="bn">Nombre</label><input id="bn" type="text" name="nombre" maxlength="150" required>
  <fieldset style="border:0;padding:0;margin:12px 0 0"><legend style="font-weight:600">Pruebas (se aplican en el orden en que aparecen)</legend>
    <?php foreach ($pruebas as $p): ?>
      <label class="opt"><input type="checkbox" name="pruebas[]" value="<?= (int)$p['id'] ?>"><span><?= e($p['nombre']) ?> (<?= (int)$p['n'] ?> reactivos)</span></label>
    <?php endforeach; ?>
  </fieldset>
  <p><button class="btn">Crear batería</button></p>
</form>
<?php page_foot();
