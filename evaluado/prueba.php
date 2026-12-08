<?php
require __DIR__ . '/../inc.php';
$u = require_role('evaluado');
$db = db();

$st = $db->prepare('SELECT id, bateria_id FROM asignaciones WHERE usuario_id = ?');
$st->execute([$u['id']]);
$a = $st->fetch();
if (!$a) go('evaluado/index.php');

$pid = (int)($_GET['p'] ?? $_POST['p'] ?? 0);
$st = $db->prepare('SELECT p.* FROM pruebas p JOIN bateria_pruebas bp ON bp.prueba_id = p.id WHERE p.id = ? AND bp.bateria_id = ?');
$st->execute([$pid, $a['bateria_id']]);
$prueba = $st->fetch();
if (!$prueba) go('evaluado/index.php');

$st = $db->prepare('SELECT 1 FROM pruebas_terminadas WHERE asignacion_id = ? AND prueba_id = ?');
$st->execute([$a['id'], $pid]);
if ($st->fetch()) go('evaluado/index.php');

$reactivos = $db->prepare('SELECT * FROM reactivos WHERE prueba_id = ? ORDER BY numero');
$reactivos->execute([$pid]);
$reactivos = $reactivos->fetchAll();

$opts = [];
$st = $db->prepare('SELECT o.* FROM opciones o JOIN reactivos r ON r.id = o.reactivo_id WHERE r.prueba_id = ? ORDER BY o.reactivo_id, o.orden');
$st->execute([$pid]);
foreach ($st->fetchAll() as $o) $opts[$o['reactivo_id']][] = $o;

function cargar_respuestas(PDO $db, int $asig, int $pid): array {
    $st = $db->prepare('SELECT x.reactivo_id, x.valor FROM respuestas x JOIN reactivos r ON r.id = x.reactivo_id WHERE x.asignacion_id = ? AND r.prueba_id = ?');
    $st->execute([$asig, $pid]);
    return array_column($st->fetchAll(), 'valor', 'reactivo_id');
}

// Devuelve [valor|null, error|null] a partir de lo enviado en el formulario
function normalizar(array $r, array $ops, $raw): array {
    $claves = array_column($ops, 'clave');
    $cfg = $r['config_json'] ? (json_decode($r['config_json'], true) ?: []) : [];
    switch ($r['tipo']) {
        case 'opcion_unica':
            return [is_string($raw) && in_array($raw, $claves, true) ? $raw : null, null];
        case 'texto':
            $t = is_string($raw) ? trim($raw) : '';
            return [$t === '' ? null : preg_replace('/^(.{0,5000}).*$/su', '$1', $t), null];
        case 'escala':
            $min = $cfg['min'] ?? 1; $max = $cfg['max'] ?? 5;
            return [is_string($raw) && ctype_digit($raw) && (int)$raw >= $min && (int)$raw <= $max ? $raw : null, null];
        case 'ordenamiento':
            if (!is_array($raw)) return [null, null];
            $d = []; $usados = [];
            foreach ($raw as $k => $v) {
                if (!in_array((string)$k, $claves, true) || $v === '' || !ctype_digit((string)$v)) continue;
                $n = (int)$v;
                if ($n < 1 || $n > count($claves)) continue;
                if (isset($usados[$n])) return [null, 'No repitas números en el reactivo ' . $r['numero'] . '.'];
                $usados[$n] = true; $d[(string)$k] = $n;
            }
            return [$d ? json_encode($d) : null, null];
        case 'mas_menos':
            if (!is_array($raw)) return [null, null];
            $mas = $raw['mas'] ?? ''; $menos = $raw['menos'] ?? '';
            $mas = in_array($mas, $claves, true) ? $mas : ''; $menos = in_array($menos, $claves, true) ? $menos : '';
            if ($mas !== '' && $mas === $menos) return [null, 'En el reactivo ' . $r['numero'] . ' elige opciones distintas para "Más" y "Menos".'];
            return [($mas !== '' || $menos !== '') ? json_encode(['mas' => $mas, 'menos' => $menos]) : null, null];
    }
    return [null, null];
}

function completo(array $r, array $ops, ?string $valor): bool {
    if ($valor === null || $valor === '') return false;
    if ($r['tipo'] === 'ordenamiento') return count(json_decode($valor, true) ?: []) === count($ops);
    if ($r['tipo'] === 'mas_menos') { $d = json_decode($valor, true) ?: []; return ($d['mas'] ?? '') !== '' && ($d['menos'] ?? '') !== ''; }
    return true;
}

$pp = max(1, (int)$prueba['por_pagina']);
$paginas = max(1, (int)ceil(count($reactivos) / $pp));
$pg = max(1, min($paginas, (int)($_GET['pg'] ?? $_POST['pg'] ?? 1)));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $errores = [];
    foreach (array_slice($reactivos, ($pg - 1) * $pp, $pp) as $r) {
        [$valor, $err] = normalizar($r, $opts[$r['id']] ?? [], $_POST['r'][$r['id']] ?? null);
        if ($err) { $errores[] = $err; continue; }
        if ($valor === null) {
            $db->prepare('DELETE FROM respuestas WHERE asignacion_id = ? AND reactivo_id = ?')->execute([$a['id'], $r['id']]);
        } else {
            $db->prepare('INSERT INTO respuestas (asignacion_id, reactivo_id, valor) VALUES (?,?,?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)')
               ->execute([$a['id'], $r['id'], $valor]);
        }
    }
    $accion = $_POST['accion'] ?? 'guardar';
    $destino = $pg;

    if ($errores) {
        flash('error', implode(' ', $errores));
    } elseif ($accion === 'anterior') {
        $destino = max(1, $pg - 1);
    } elseif ($accion === 'siguiente') {
        $destino = min($paginas, $pg + 1);
    } elseif ($accion === 'finalizar') {
        $res = cargar_respuestas($db, (int)$a['id'], $pid);
        $faltan = [];
        foreach ($reactivos as $i => $r) {
            if (!completo($r, $opts[$r['id']] ?? [], $res[$r['id']] ?? null)) {
                $faltan[] = (int)$r['id'];
                if (count($faltan) === 1) $destino = intdiv($i, $pp) + 1;
            }
        }
        if ($faltan) {
            flash('faltan', $faltan);
            flash('error', 'Faltan ' . count($faltan) . ' reactivos por contestar. Están marcados en rojo.');
        } else {
            $db->prepare('INSERT IGNORE INTO pruebas_terminadas (asignacion_id, prueba_id) VALUES (?,?)')->execute([$a['id'], $pid]);
            go('evaluado/index.php');
        }
    }
    go('evaluado/prueba.php?p=' . $pid . '&pg=' . $destino);
}

$res = cargar_respuestas($db, (int)$a['id'], $pid);
$error = flash('error');
$faltan = flash('faltan') ?: [];
$pct = count($reactivos) ? round(100 * count($res) / count($reactivos)) : 0;

page_head($prueba['nombre'], ['index.php' => 'Mis pruebas']);
?>
<h1><?= e($prueba['nombre']) ?></h1>
<p>Página <?= $pg ?> de <?= $paginas ?> · <?= count($res) ?> de <?= count($reactivos) ?> reactivos contestados</p>
<div class="barra" aria-hidden="true"><i style="width:<?= $pct ?>%"></i></div>

<?php if ($error): ?><div class="msg error" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($pg === 1 && $prueba['instrucciones']): ?><div class="panel beige"><strong>Instrucciones.</strong> <?= nl2br(e($prueba['instrucciones'])) ?></div><?php endif; ?>

<form method="post">
  <?= csrf_field() ?>
  <input type="hidden" name="p" value="<?= $pid ?>"><input type="hidden" name="pg" value="<?= $pg ?>">

  <?php foreach (array_slice($reactivos, ($pg - 1) * $pp, $pp) as $r):
      $id = (int)$r['id']; $ops = $opts[$id] ?? []; $val = $res[$id] ?? null;
      $cfg = $r['config_json'] ? (json_decode($r['config_json'], true) ?: []) : [];
      $dec = ($r['tipo'] === 'ordenamiento' || $r['tipo'] === 'mas_menos') && $val ? (json_decode($val, true) ?: []) : [];
  ?>
  <fieldset class="reactivo <?= in_array($id, $faltan, true) ? 'falta' : '' ?>" style="border-width:1px">
    <legend class="enun"><?= (int)$r['numero'] ?>. <?= e($r['enunciado']) ?></legend>

    <?php if ($r['tipo'] === 'opcion_unica'): foreach ($ops as $o): ?>
      <label class="opt"><input type="radio" name="r[<?= $id ?>]" value="<?= e($o['clave']) ?>" <?= $val === $o['clave'] ? 'checked' : '' ?>>
        <span><?= e($o['texto']) ?></span></label>
    <?php endforeach; elseif ($r['tipo'] === 'texto'): ?>
      <textarea name="r[<?= $id ?>]" maxlength="5000" aria-label="Tu respuesta"><?= e($val) ?></textarea>

    <?php elseif ($r['tipo'] === 'escala'): ?>
      <div class="escala">
      <?php for ($n = ($cfg['min'] ?? 1); $n <= ($cfg['max'] ?? 5); $n++): ?>
        <label><input type="radio" name="r[<?= $id ?>]" value="<?= $n ?>" <?= $val === (string)$n ? 'checked' : '' ?>> <?= $n ?></label>
      <?php endfor; ?></div>

    <?php elseif ($r['tipo'] === 'ordenamiento'): ?>
      <div class="ord">
      <?php foreach ($ops as $o): ?>
        <label for="o<?= $id . '_' . e($o['clave']) ?>"><?= e($o['texto']) ?></label>
        <select id="o<?= $id . '_' . e($o['clave']) ?>" name="r[<?= $id ?>][<?= e($o['clave']) ?>]">
          <option value="">—</option>
          <?php for ($n = 1; $n <= count($ops); $n++): ?>
            <option value="<?= $n ?>" <?= ($dec[$o['clave']] ?? null) === $n ? 'selected' : '' ?>><?= $n ?></option>
          <?php endfor; ?>
        </select>
      <?php endforeach; ?></div>

    <?php elseif ($r['tipo'] === 'mas_menos'): ?>
      <div class="mm"><span></span><span class="h">Más</span><span class="h">Menos</span>
      <?php foreach ($ops as $o): ?>
        <span><?= e($o['texto']) ?></span>
        <input type="radio" name="r[<?= $id ?>][mas]" value="<?= e($o['clave']) ?>" aria-label="Más: <?= e($o['texto']) ?>" <?= ($dec['mas'] ?? '') === $o['clave'] ? 'checked' : '' ?>>
        <input type="radio" name="r[<?= $id ?>][menos]" value="<?= e($o['clave']) ?>" aria-label="Menos: <?= e($o['texto']) ?>" <?= ($dec['menos'] ?? '') === $o['clave'] ? 'checked' : '' ?>>
      <?php endforeach; ?></div>
    <?php endif; ?>
  </fieldset>
  <?php endforeach; ?>

  <div class="nav-prueba">
    <div><?php if ($pg > 1): ?><button class="btn sec" name="accion" value="anterior">Página anterior</button><?php endif; ?></div>
    <div>
      <?php if ($pg < $paginas): ?><button class="btn" name="accion" value="siguiente">Guardar y continuar</button>
      <?php else: ?><button class="btn" name="accion" value="finalizar" onclick="return confirm('Al terminar ya no podrás cambiar tus respuestas. ¿Terminar la prueba?')">Terminar prueba</button><?php endif; ?>
    </div>
  </div>
  <p><button class="btn sec" name="accion" value="guardar">Guardar y seguir en esta página</button></p>
</form>
<?php page_foot();
