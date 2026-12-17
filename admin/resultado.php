<?php
require __DIR__ . '/../inc.php';
require_role('admin');
$db = db();

$st = $db->prepare('SELECT a.id, a.bateria_id, u.usuario, u.nombre, b.nombre bateria
                    FROM asignaciones a JOIN usuarios u ON u.id=a.usuario_id JOIN baterias b ON b.id=a.bateria_id WHERE a.id=?');
$st->execute([(int)($_GET['a'] ?? 0)]);
$a = $st->fetch();
if (!$a) { http_response_code(404); page_head('No encontrado'); echo '<h1>Evaluado no encontrado</h1><a class="btn" href="index.php">Volver</a>'; page_foot(); exit; }

$pruebas = $db->prepare('SELECT p.*, (SELECT finalizada_en FROM pruebas_terminadas t WHERE t.asignacion_id=? AND t.prueba_id=p.id) fin
                         FROM bateria_pruebas bp JOIN pruebas p ON p.id=bp.prueba_id WHERE bp.bateria_id=? ORDER BY bp.orden');
$pruebas->execute([$a['id'], $a['bateria_id']]);

page_head('Respuestas de ' . $a['usuario'], nav_admin());
?>
<p><a href="index.php">← Volver a evaluados</a></p>
<h1>Respuestas de <?= e($a['nombre'] ?: $a['usuario']) ?></h1>
<p><a class="btn" href="reporte.php?a=<?= (int)$a['id'] ?>">Descargar reporte en PDF</a></p>
<p>Usuario <strong><?= e($a['usuario']) ?></strong> · <?= e($a['bateria']) ?>. La calificación la realiza el psicólogo responsable.</p>

<?php foreach ($pruebas->fetchAll() as $p):
    $rs = $db->prepare('SELECT r.*, x.valor FROM reactivos r LEFT JOIN respuestas x ON x.reactivo_id=r.id AND x.asignacion_id=? WHERE r.prueba_id=? ORDER BY r.numero');
    $rs->execute([$a['id'], $p['id']]);
?>
  <h2><?= e($p['nombre']) ?>
    <span class="etq <?= $p['fin'] ? 'ok' : '' ?>"><?= $p['fin'] ? 'Terminada ' . e(date('d/m/Y H:i', strtotime($p['fin']))) : 'Sin terminar' ?></span></h2>
  <div class="tabla"><table class="apilar">
    <thead><tr><th style="width:60px">No.</th><th>Reactivo</th><th>Respuesta</th></tr></thead><tbody>
    <?php foreach ($rs->fetchAll() as $r):
        $o = $db->prepare('SELECT clave, texto, factor FROM opciones WHERE reactivo_id=? ORDER BY orden'); $o->execute([$r['id']]); ?>
      <tr><td data-label="No."><?= (int)$r['numero'] ?></td><td data-label="Reactivo"><?= e($r['enunciado']) ?></td><td data-label="Respuesta"><?= e(respuesta_texto($r, $r['valor'], $o->fetchAll())) ?></td></tr>
    <?php endforeach; ?>
  </tbody></table></div>
<?php endforeach; ?>
<?php page_foot();
