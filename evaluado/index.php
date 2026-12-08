<?php
require __DIR__ . '/../inc.php';
$u = require_role('evaluado');
$db = db();

$st = $db->prepare('SELECT a.id, a.bateria_id FROM asignaciones a WHERE a.usuario_id = ?');
$st->execute([$u['id']]);
$a = $st->fetch();

$pruebas = [];
if ($a) {
    $q = $db->prepare('
      SELECT p.id, p.nombre, p.duracion_segundos,
        (SELECT COUNT(*) FROM reactivos r WHERE r.prueba_id = p.id) total,
        (SELECT COUNT(*) FROM respuestas x JOIN reactivos r ON r.id = x.reactivo_id WHERE r.prueba_id = p.id AND x.asignacion_id = :a) resp,
        (SELECT COUNT(*) FROM pruebas_terminadas t WHERE t.prueba_id = p.id AND t.asignacion_id = :a2) fin
      FROM bateria_pruebas bp JOIN pruebas p ON p.id = bp.prueba_id
      WHERE bp.bateria_id = :b ORDER BY bp.orden');
    $q->execute(['a' => $a['id'], 'a2' => $a['id'], 'b' => $a['bateria_id']]);
    $pruebas = $q->fetchAll();
}
$todas = $pruebas && !array_filter($pruebas, fn($p) => !$p['fin']);

$aviso = flash('aviso');
page_head('Mis pruebas');
?>
<?php if ($aviso): ?><div class="msg error" role="alert"><?= e($aviso) ?></div><?php endif; ?>
<h1>Hola<?= $u['nombre'] ? ', ' . e($u['nombre']) : '' ?></h1>
<?php if ($todas): ?>
  <div class="msg ok">Terminaste todas tus pruebas. Gracias por tu participación; DPRH se pondrá en contacto contigo.</div>
<?php else: ?>
  <p>Estas son tus pruebas. Puedes salir y continuar después, mientras tu acceso siga vigente. Tus respuestas se guardan cada vez que cambias de página.</p>
<?php endif; ?>

<?php foreach ($pruebas as $p): $pct = $p['total'] ? round(100 * $p['resp'] / $p['total']) : 0; ?>
  <div class="panel">
    <div class="fila" style="align-items:center">
      <div>
        <strong><?= e($p['nombre']) ?></strong><?= $p['duracion_segundos'] ? ' <small>(' . ($p['duracion_segundos'] >= 60 ? round($p['duracion_segundos'] / 60, 1) . ' min' : $p['duracion_segundos'] . ' s') . ')</small>' : '' ?>
        <?php if ($p['fin']): ?><span class="etq ok">Terminada</span>
        <?php elseif ($p['resp'] > 0): ?><span class="etq">En curso</span>
        <?php else: ?><span class="etq">Pendiente</span><?php endif; ?>
        <div class="barra" aria-hidden="true"><i style="width:<?= $p['fin'] ? 100 : $pct ?>%"></i></div>
      </div>
      <?php if (!$p['fin']): ?>
      <div style="flex:0 0 auto"><a class="btn" href="prueba.php?p=<?= (int)$p['id'] ?>"><?= $p['resp'] > 0 ? 'Continuar' : 'Comenzar' ?></a></div>
      <?php endif; ?>
    </div>
  </div>
<?php endforeach; ?>
<?php if (!$pruebas): ?><div class="msg error">No tienes pruebas asignadas. Avisa a DPRH.</div><?php endif; ?>
<?php page_foot();
