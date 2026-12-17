<?php
require __DIR__ . '/../inc.php';
$esAuto = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'autoguardar';
if ($esAuto && (!current_user() || current_user()['rol'] !== 'evaluado')) {
    http_response_code(401); header('Content-Type: application/json'); echo '{"ok":false,"sesion":true}'; exit;
}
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

$cerrar = function () use ($db, $a, $pid): void {
    $db->prepare('INSERT IGNORE INTO pruebas_terminadas (asignacion_id, prueba_id) VALUES (?,?)')->execute([$a['id'], $pid]);
};
$dur = (int)($prueba['duracion_segundos'] ?? 0);
$ini = null;
if ($dur > 0) {
    $q = $db->prepare('SELECT iniciada_ts FROM pruebas_iniciadas WHERE asignacion_id = ? AND prueba_id = ?');
    $q->execute([$a['id'], $pid]);
    $ini = $q->fetchColumn() ?: null;
    if (!$ini) {
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'iniciar') {
            csrf_check();
            $db->prepare('INSERT IGNORE INTO pruebas_iniciadas (asignacion_id, prueba_id, iniciada_ts) VALUES (?,?,?)')->execute([$a['id'], $pid, time()]);
            go('evaluado/prueba.php?p=' . $pid);
        }
        page_head($prueba['nombre'], ['index.php' => 'Mis pruebas']);
        echo '<h1>' . e($prueba['nombre']) . '</h1>';
        echo '<div class="panel beige"><strong>Instrucciones</strong><p>' . nl2br(e((string)$prueba['instrucciones'])) . '</p></div>';
        echo '<div class="panel"><p>Tiempo disponible: <strong>' . e(tiempo_texto($dur)) . '</strong>. El tiempo empieza a correr cuando pulses «Iniciar» y no se detiene aunque salgas de la página.</p>';
        echo '<form method="post">' . csrf_field() . '<input type="hidden" name="p" value="' . $pid . '"><button class="btn" name="accion" value="iniciar">Iniciar</button></form></div>';
        page_foot();
        exit;
    }
}

$reactivos = $db->prepare('SELECT * FROM reactivos WHERE prueba_id = ? ORDER BY numero');
$reactivos->execute([$pid]);
$reactivos = $reactivos->fetchAll();

$opts = [];
$st = $db->prepare('SELECT o.* FROM opciones o JOIN reactivos r ON r.id = o.reactivo_id WHERE r.prueba_id = ? ORDER BY o.reactivo_id, o.orden');
$st->execute([$pid]);
foreach ($st->fetchAll() as $o) $opts[$o['reactivo_id']][] = $o;

function tiempo_texto(int $s): string {
    return $s % 60 === 0 ? ($s / 60) . ' minutos' : floor($s / 60) . ' min ' . ($s % 60) . ' s';
}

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
        case 'campos':
            if (!is_array($raw)) return [null, null];
            $out = []; $alguno = false;
            for ($k = 0; $k < (int)($cfg['n'] ?? 1); $k++) {
                $t = preg_replace('/^(.{0,40}).*$/su', '$1', trim((string)($raw[$k] ?? '')));
                if ($t !== '') $alguno = true;
                $out[] = $t;
            }
            return [$alguno ? json_encode($out, JSON_UNESCAPED_UNICODE) : null, null];
        case 'seleccion_multiple':
            if (!is_array($raw)) return [null, null];
            $sel = array_values(array_unique(array_filter($raw, fn($v) => is_string($v) && in_array($v, $claves, true))));
            $n = (int)($cfg['n'] ?? 2);
            if (count($sel) > $n) return [null, "En el reactivo {$r['numero']} elige solo $n respuestas."];
            return [$sel ? json_encode($sel) : null, null];
        case 'escala_grupo':
            if (!is_array($raw)) return [null, null];
            $min = $cfg['min'] ?? 1; $max = $cfg['max'] ?? 5; $d = [];
            foreach ($raw as $k => $v) {
                if (in_array((string)$k, $claves, true) && is_string($v) && ctype_digit($v) && (int)$v >= $min && (int)$v <= $max) $d[(string)$k] = (int)$v;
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
    $cfg = $r['config_json'] ? (json_decode($r['config_json'], true) ?: []) : [];
    if ($r['tipo'] === 'ordenamiento' || $r['tipo'] === 'escala_grupo') return count(json_decode($valor, true) ?: []) === count($ops);
    if ($r['tipo'] === 'seleccion_multiple') return count(json_decode($valor, true) ?: []) === (int)($cfg['n'] ?? 2);
    if ($r['tipo'] === 'campos') { $d = json_decode($valor, true) ?: []; return count($d) === (int)($cfg['n'] ?? 1) && !in_array('', $d, true); }
    if ($r['tipo'] === 'mas_menos') { $d = json_decode($valor, true) ?: []; return ($d['mas'] ?? '') !== '' && ($d['menos'] ?? '') !== ''; }
    return true;
}

$pp = max(1, (int)$prueba['por_pagina']);
$paginas = max(1, (int)ceil(count($reactivos) / $pp));
$pg = max(1, min($paginas, (int)($_GET['pg'] ?? $_POST['pg'] ?? 1)));

// Guarda las respuestas de la página $pg. Devuelve los errores de validación (esos reactivos no se guardan).
function guardar_pagina(PDO $db, int $asig, array $reactivos, array $opts, int $pg, int $pp): array {
    $errores = [];
    foreach (array_slice($reactivos, ($pg - 1) * $pp, $pp) as $r) {
        [$valor, $err] = normalizar($r, $opts[$r['id']] ?? [], $_POST['r'][$r['id']] ?? null);
        if ($err) { $errores[] = $err; continue; }
        if ($valor === null) {
            $db->prepare('DELETE FROM respuestas WHERE asignacion_id = ? AND reactivo_id = ?')->execute([$asig, $r['id']]);
        } else {
            $db->prepare('INSERT INTO respuestas (asignacion_id, reactivo_id, valor) VALUES (?,?,?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)')
               ->execute([$asig, $r['id'], $valor]);
        }
    }
    return $errores;
}

// Autoguardado silencioso (lo llama el navegador mientras el evaluado contesta)
if ($esAuto) {
    header('Content-Type: application/json; charset=utf-8');
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) { http_response_code(400); echo '{"ok":false,"csrf":true}'; exit; }
    if ($ini && $ini + $dur - time() < -5) { echo '{"ok":false,"vencido":true}'; exit; }
    $errores = guardar_pagina($db, (int)$a['id'], $reactivos, $opts, $pg, $pp);
    echo json_encode(['ok' => !$errores, 'errores' => $errores, 'hora' => date('H:i:s'),
                      'contestados' => count(cargar_respuestas($db, (int)$a['id'], $pid)), 'total' => count($reactivos)], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $resta = $ini ? $ini + $dur - time() : null;
    if ($ini && $resta < -5) { $cerrar(); flash('aviso', 'Se agotó el tiempo de «' . $prueba['nombre'] . '». Lo que alcanzaste a guardar quedó registrado.'); go('evaluado/index.php'); }
    $errores = guardar_pagina($db, (int)$a['id'], $reactivos, $opts, $pg, $pp);
    $accion = $_POST['accion'] ?? 'guardar';
    if ($ini && ($accion === 'tiempo' || $resta <= 0)) { $cerrar(); flash('aviso', 'Se agotó el tiempo de «' . $prueba['nombre'] . '». Tus respuestas quedaron guardadas.'); go('evaluado/index.php'); }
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
        if ($prueba['permite_incompleto']) $faltan = [];
        if (!$faltan) {
            // Reglas de la prueba (Proceso Pensante): un 1 y un 5 por línea; no todo 5 ni todo 1 en la sección
            $malas = []; $textos = []; $porSeccion = [];
            foreach ($reactivos as $i => $r) {
                if ($r['tipo'] !== 'escala_grupo') continue;
                $cfg = json_decode($r['config_json'] ?: '[]', true) ?: [];
                $vals = array_values(json_decode($res[$r['id']], true) ?: []);
                $regla = $cfg['regla'] ?? null;
                if ($regla === 'uno_y_cinco' && !(in_array($cfg['min'] ?? 1, $vals, true) && in_array($cfg['max'] ?? 5, $vals, true))) {
                    $malas[$r['id']] = $i; $textos[$cfg['regla_texto'] ?? ''] = true;
                }
                if ($regla === 'no_uniforme') $porSeccion[$cfg['seccion'] ?? ''][] = [$r, $vals, $i, $cfg];
            }
            foreach ($porSeccion as $g) {
                if (count(array_unique(array_merge(...array_column($g, 1)))) === 1) {
                    foreach ($g as [$r, , $i, $cfg]) { $malas[$r['id']] = $i; $textos[$cfg['regla_texto'] ?? ''] = true; }
                }
            }
            if ($malas) {
                $destino = intdiv(min($malas), $pp) + 1;
                flash('faltan', array_keys($malas));
                flash('error', 'Revisa los reactivos marcados en rojo. ' . implode(' ', array_keys($textos)));
                go('evaluado/prueba.php?p=' . $pid . '&pg=' . $destino);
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

if ($ini) {
    $resta = $ini + $dur - time();
    if ($resta <= 0) { $cerrar(); flash('aviso', 'Se agotó el tiempo de «' . $prueba['nombre'] . '». Tus respuestas quedaron guardadas.'); go('evaluado/index.php'); }
}
$res = cargar_respuestas($db, (int)$a['id'], $pid);
$error = flash('error');
$faltan = flash('faltan') ?: [];
$pct = count($reactivos) ? round(100 * count($res) / count($reactivos)) : 0;

page_head($prueba['nombre'], ['index.php' => 'Mis pruebas']);
?>
<?php if ($ini): ?><div class="reloj" id="reloj" role="timer">Tiempo restante</div><?php endif; ?>
<h1><?= e($prueba['nombre']) ?></h1>
<p>Página <?= $pg ?> de <?= $paginas ?> · <span id="cont"><?= count($res) ?></span> de <?= count($reactivos) ?> reactivos contestados</p>
<div class="barra" aria-hidden="true"><i id="prog" style="width:<?= $pct ?>%"></i></div>

<?php if ($error): ?><div class="msg error" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($pg === 1 && $prueba['instrucciones']): ?><div class="panel beige"><strong>Instrucciones.</strong> <?= nl2br(e($prueba['instrucciones'])) ?></div><?php endif; ?>

<form method="post" data-auto>
  <?= csrf_field() ?>
  <input type="hidden" name="p" value="<?= $pid ?>"><input type="hidden" name="pg" value="<?= $pg ?>">

  <?php foreach (array_slice($reactivos, ($pg - 1) * $pp, $pp) as $r):
      $id = (int)$r['id']; $ops = $opts[$id] ?? []; $val = $res[$id] ?? null;
      $cfg = $r['config_json'] ? (json_decode($r['config_json'], true) ?: []) : [];
      $dec = in_array($r['tipo'], ['ordenamiento', 'mas_menos', 'escala_grupo', 'campos', 'seleccion_multiple'], true) && $val ? (json_decode($val, true) ?: []) : [];
  ?>
  <?php if (!empty($cfg['seccion_titulo']) && $cfg['seccion_titulo'] !== ($ultSec ?? null)): $ultSec = $cfg['seccion_titulo']; ?>
    <h2><?= e($cfg['seccion_titulo']) ?></h2>
    <?php if (!empty($cfg['regla_texto'])): ?><p><strong><?= e($cfg['regla_texto']) ?></strong></p><?php endif; ?>
  <?php endif; ?>
  <fieldset class="reactivo <?= in_array($id, $faltan, true) ? 'falta' : '' ?>" style="border-width:1px">
    <legend class="enun"><?= (int)$r['numero'] ?>. <?= e($r['enunciado']) ?></legend>
    <?php if (!empty($cfg['ayuda'])): ?><p class="ayuda-larga"><?= nl2br(e($cfg['ayuda'])) ?></p><?php endif; ?>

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
        <?php if (!empty($cfg['colores']) && preg_match('/^#[0-9A-Fa-f]{6}$/', (string)$o['factor'])): ?>
          <label for="o<?= $id . '_' . e($o['clave']) ?>"><span class="muestra" style="background:<?= e($o['factor']) ?>"></span><span class="solo-lector"><?= e($o['texto']) ?></span></label>
        <?php else: ?>
          <label for="o<?= $id . '_' . e($o['clave']) ?>"><?= e($o['texto']) ?></label>
        <?php endif; ?>
        <select id="o<?= $id . '_' . e($o['clave']) ?>" name="r[<?= $id ?>][<?= e($o['clave']) ?>]">
          <option value="">—</option>
          <?php for ($n = 1; $n <= count($ops); $n++): ?>
            <option value="<?= $n ?>" <?= ($dec[$o['clave']] ?? null) === $n ? 'selected' : '' ?>><?= $n ?></option>
          <?php endfor; ?>
        </select>
      <?php endforeach; ?></div>

    <?php elseif ($r['tipo'] === 'campos'): ?>
      <div class="campos">
      <?php for ($k = 0; $k < (int)($cfg['n'] ?? 1); $k++): ?>
        <input type="text" name="r[<?= $id ?>][<?= $k ?>]" value="<?= e($dec[$k] ?? '') ?>" maxlength="40" autocomplete="off" aria-label="Respuesta <?= $k + 1 ?>">
      <?php endfor; ?>
      <?php if (!empty($cfg['unidad']) && $cfg['unidad'] !== 'NULL'): ?><span class="unidad"><?= e($cfg['unidad']) ?></span><?php endif; ?></div>

    <?php elseif ($r['tipo'] === 'seleccion_multiple'): ?>
      <p class="ayuda">Marca <?= (int)($cfg['n'] ?? 2) ?> respuestas.</p>
      <?php foreach ($ops as $o): ?>
        <label class="opt"><input type="checkbox" name="r[<?= $id ?>][]" value="<?= e($o['clave']) ?>" <?= in_array($o['clave'], $dec, true) ? 'checked' : '' ?>><span><?= e($o['texto']) ?></span></label>
      <?php endforeach; ?>

    <?php elseif ($r['tipo'] === 'escala_grupo'): ?>
      <div class="eg">
      <?php foreach ($ops as $o): ?>
        <span class="eg-t"><?= e($o['texto']) ?></span>
        <span class="escala">
        <?php for ($n = ($cfg['min'] ?? 1); $n <= ($cfg['max'] ?? 5); $n++): ?>
          <label><input type="radio" name="r[<?= $id ?>][<?= e($o['clave']) ?>]" value="<?= $n ?>" aria-label="<?= e($o['texto']) ?>: <?= $n ?>" <?= ($dec[$o['clave']] ?? null) === $n ? 'checked' : '' ?>> <?= $n ?></label>
        <?php endfor; ?></span>
      <?php endforeach; ?></div>

    <?php elseif ($r['tipo'] === 'mas_menos'): ?>
      <div class="mm"><span></span><span class="h">Más</span><span class="h">Menos</span>
      <?php foreach ($ops as $o): ?>
        <span class="t"><?= e($o['texto']) ?></span>
        <label class="mm-c"><input type="radio" name="r[<?= $id ?>][mas]" value="<?= e($o['clave']) ?>" aria-label="Más: <?= e($o['texto']) ?>" <?= ($dec['mas'] ?? '') === $o['clave'] ? 'checked' : '' ?>></label>
        <label class="mm-c"><input type="radio" name="r[<?= $id ?>][menos]" value="<?= e($o['clave']) ?>" aria-label="Menos: <?= e($o['texto']) ?>" <?= ($dec['menos'] ?? '') === $o['clave'] ? 'checked' : '' ?>></label>
      <?php endforeach; ?></div>
    <?php endif; ?>
  </fieldset>
  <?php endforeach; ?>

  <div class="nav-prueba">
    <div><?php if ($pg > 1): ?><button class="btn sec" name="accion" value="anterior">Página anterior</button><?php endif; ?></div>
    <div>
      <?php if ($pg < $paginas): ?><button class="btn" name="accion" value="siguiente">Guardar y continuar</button>
      <?php else: ?><button class="btn" name="accion" value="finalizar" data-confirm="Al terminar ya no podrás cambiar tus respuestas<?= $prueba['permite_incompleto'] ? ', aunque te queden reactivos sin contestar' : '' ?>. ¿Terminar la prueba?">Terminar prueba</button><?php endif; ?>
    </div>
  </div>
  <p><button class="btn sec" name="accion" value="guardar">Guardar y seguir en esta página</button></p>
</form>
<?php if ($ini): ?>
<script nonce="<?= nonce() ?>">
(function () {
  var s = <?= max(0, (int)$resta) ?>, el = document.getElementById('reloj'), f = document.querySelector('form');
  function pinta() { var m = Math.floor(s / 60), x = s % 60; el.textContent = 'Tiempo restante: ' + m + ':' + (x < 10 ? '0' : '') + x; el.className = 'reloj' + (s <= 60 ? ' urge' : ''); }
  pinta();
  var t = setInterval(function () {
    s--;
    if (s <= 0) {
      clearInterval(t); el.textContent = 'Tiempo agotado';
      var i = document.createElement('input'); i.type = 'hidden'; i.name = 'accion'; i.value = 'tiempo'; f.appendChild(i); f.submit(); return;
    }
    pinta();
  }, 1000);
})();
</script>
<?php endif; ?>
<div class="autoguardado" id="estado" role="status" aria-live="polite">Tus respuestas se guardan solas.</div>
<script nonce="<?= nonce() ?>">
(function () {
  var f = document.querySelector('form[data-auto]'), est = document.getElementById('estado'),
      cont = document.getElementById('cont'), bar = document.getElementById('prog'),
      url = location.pathname + '?p=<?= $pid ?>', timer = null, enVuelo = false, sucio = false;
  function msg(t, c) { est.textContent = t; est.className = 'autoguardado' + (c ? ' ' + c : ''); }
  function datos() { var d = new FormData(f); d.set('accion', 'autoguardar'); return d; }
  function guardar() {
    if (enVuelo) { sucio = true; return; }
    enVuelo = true; sucio = false; msg('Guardando…');
    fetch(url, { method: 'POST', body: datos(), credentials: 'same-origin', headers: { 'X-Requested-With': 'autoguardado' } })
      .then(function (r) { if (r.redirected || r.status === 401) throw { sesion: true }; return r.json(); })
      .then(function (j) {
        enVuelo = false;
        if (j.vencido) { msg('Se agotó el tiempo. Recarga la página.', 'mal'); return; }
        if (j.errores && j.errores.length) msg('Sin guardar: ' + j.errores.join(' '), 'mal');
        else msg('Guardado a las ' + j.hora, 'ok');
        if (cont && j.total) { cont.textContent = j.contestados; if (bar) bar.style.width = Math.round(100 * j.contestados / j.total) + '%'; }
        if (sucio) guardar();
      })
      .catch(function (e) {
        enVuelo = false; sucio = true;
        if (e && e.sesion) { msg('Tu sesión terminó. Recarga la página para volver a entrar.', 'mal'); return; }
        msg('Sin conexión: se guardará en cuanto vuelva.', 'mal');
        clearTimeout(timer); timer = setTimeout(guardar, 5000);
      });
  }
  function programa(ms) { clearTimeout(timer); msg('Cambios sin guardar…'); timer = setTimeout(guardar, ms); }
  function escribiendo(e) { var t = e.target; return t.tagName === 'TEXTAREA' || t.type === 'text'; }
  f.addEventListener('input', function (e) { programa(escribiendo(e) ? 1200 : 300); });
  f.addEventListener('change', function (e) { programa(300); });
  f.addEventListener('submit', function () { clearTimeout(timer); });
  window.addEventListener('pagehide', function () {
    if ((timer || sucio) && navigator.sendBeacon) navigator.sendBeacon(url, datos());
  });
})();
</script>
<?php page_foot();
