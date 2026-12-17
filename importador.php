<?php
// Lee archivos .sql de pruebas (formato de DPRH) y los carga al modelo universal.

// Devuelve las filas de todos los INSERT de $tabla como arreglos asociativos.
function sql_filas(string $sql, string $tabla): array {
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    $filas = []; $off = 0; $n = strlen($sql);
    while (preg_match('/INSERT\s+INTO\s+' . preg_quote($tabla, '/') . '\s*\(([^)]*)\)\s*VALUES/i', $sql, $m, PREG_OFFSET_CAPTURE, $off)) {
        $cols = array_map('trim', explode(',', $m[1][0]));
        $i = $m[0][1] + strlen($m[0][0]);
        while ($i < $n) {
            while ($i < $n && (ctype_space($sql[$i]) || $sql[$i] === ',')) $i++;
            if ($i >= $n || $sql[$i] !== '(') break;
            $i++; $vals = [];
            while ($i < $n) {
                while ($i < $n && ctype_space($sql[$i])) $i++;
                if ($sql[$i] === "'") {
                    $i++; $s = '';
                    while ($i < $n) {
                        if ($sql[$i] === "'") { if (($sql[$i + 1] ?? '') === "'") { $s .= "'"; $i += 2; continue; } $i++; break; }
                        $s .= $sql[$i++];
                    }
                    if (substr($sql, $i, 2) === '::') { while ($i < $n && !in_array($sql[$i], [',', ')'], true)) $i++; }
                    $vals[] = $s;
                } else {
                    $t = '';
                    while ($i < $n && $sql[$i] !== ',' && $sql[$i] !== ')') $t .= $sql[$i++];
                    $t = trim($t);
                    $vals[] = strcasecmp($t, 'NULL') === 0 ? null : (is_numeric($t) ? $t + 0 : $t);
                }
                while ($i < $n && ctype_space($sql[$i])) $i++;
                if ($sql[$i] === ',') { $i++; continue; }
                if ($sql[$i] === ')') { $i++; break; }
            }
            if (count($vals) === count($cols)) $filas[] = array_combine($cols, $vals);
        }
        $off = $i;
    }
    return $filas;
}

function tiene_tabla(string $sql, string $tabla): bool {
    return (bool)preg_match('/INSERT\s+INTO\s+' . preg_quote($tabla, '/') . '\s*\(/i', $sql);
}

// Mapeos por prueba: cada uno devuelve la lista de reactivos en formato universal.
function mapa_reactivos(string $clave, string $sql, string $tabla): array {
    $filas = sql_filas($sql, $tabla);

    // Proceso Pensante: cada línea de palabras es un reactivo con escala 1-5 por palabra
    if ($clave === 'proceso_pensante') {
        usort($filas, fn($a, $b) => $a['numero_reactivo'] <=> $b['numero_reactivo']);
        $grupos = [];
        foreach ($filas as $f) $grupos[$f['seccion'] . '|' . $f['fila']][] = $f;
        $rs = []; $n = 0;
        foreach ($grupos as $g) {
            usort($g, fn($a, $b) => $a['columna'] <=> $b['columna']);
            $regla = (string)($g[0]['regla_seccion'] ?? '');
            $tipoRegla = preg_match('/un 1 y un 5/i', $regla) ? 'uno_y_cinco' : (preg_match('/solo 5 o solo 1/i', $regla) ? 'no_uniforme' : null);
            $rs[] = ['numero' => ++$n, 'tipo' => 'escala_grupo',
                     'enunciado' => $g[0]['subseccion'] ?: $g[0]['seccion'],
                     'config' => ['min' => 1, 'max' => 5, 'regla' => $tipoRegla, 'regla_texto' => $regla,
                                  'seccion' => $g[0]['seccion'], 'seccion_titulo' => $g[0]['seccion']],
                     'opciones' => array_map(fn($f) => [(string)$f['columna'], $f['enunciado'], null], $g)];
        }
        return $rs;
    }

    // Pruebas donde cada fila de $tabla es una opción y se agrupan por reactivo
    if ($clave === 'cleaver' || $clave === 'gordon') {
        $col = $clave === 'cleaver' ? 'numero_serie' : 'numero_tetrada';
        $grupos = [];
        foreach ($filas as $f) $grupos[(int)$f[$col]][] = $f;
        ksort($grupos);
        $rs = [];
        foreach ($grupos as $num => $g) {
            usort($g, fn($a, $b) => $a['orden'] <=> $b['orden']);
            $ops = [];
            foreach ($g as $f) {
                $ops[] = $clave === 'cleaver'
                    ? [(string)$f['orden'], $f['palabra'], $f['clave_m'] ?? null]
                    : [(string)$f['orden'], $f['descripcion'], $f['clave_mas'] ?? null];
            }
            $rs[] = ['numero' => $num, 'tipo' => 'mas_menos',
                     'enunciado' => $clave === 'cleaver' ? 'Elija la palabra que más lo describe y la que menos lo describe.'
                                                          : 'Elija la frase que más lo describe y la que menos lo describe.',
                     'opciones' => $ops];
        }
        return $rs;
    }

    // Pruebas con una fila por reactivo
    usort($filas, fn($a, $b) => $a['numero_reactivo'] <=> $b['numero_reactivo']);
    $rs = [];
    foreach ($filas as $f) {
        switch ($clave) {
            case 'killman':
                $enun = 'Elija A o B.';
                $ops = [['A', $f['opcion_a'], null], ['B', $f['opcion_b'], null]]; break;
            case 'kostick':
                $enun = 'Elija una opción.';
                $ops = [['A', $f['opcion_a_texto'], $f['opcion_a_factor']], ['B', $f['opcion_b_texto'], $f['opcion_b_factor']]]; break;
            case 'moss':
                $enun = $f['planteamiento'];
                $ops = [['A', $f['opcion_a'], null], ['B', $f['opcion_b'], null], ['C', $f['opcion_c'], null], ['D', $f['opcion_d'], null]]; break;
            case 'ipv':
                $enun = $f['planteamiento'];
                $ops = [['A', $f['opcion_a'], null], ['B', $f['opcion_b'], null], ['C', $f['opcion_c'] ?? null, null]]; break;
            default: continue 2;
        }
        $ops = array_values(array_filter($ops, fn($o) => $o[1] !== null && $o[1] !== ''));
        $rs[] = ['numero' => (int)$f['numero_reactivo'], 'tipo' => 'opcion_unica', 'enunciado' => $enun, 'opciones' => $ops];
    }
    return $rs;
}

// Avisos de calidad de datos antes de importar
function avisos_datos(string $clave, array $reactivos): array {
    $av = [];
    if ($clave === 'cleaver') {
        foreach ($reactivos as $r) {
            $f = array_unique(array_column($r['opciones'], 2));
            if (count($f) < 4) $av[] = "Cleaver, serie {$r['numero']}: los factores no son D, I, S y C una sola vez cada uno. Revisa la transcripción.";
        }
    }
    return $av;
}

const TABLAS_IMPORTABLES = ['killman' => 'killman_reactivos', 'kostick' => 'kostick_reactivos', 'moss' => 'moss_reactivos', 'ipv' => 'ipv_reactivos',
                           'cleaver' => 'cleaver_palabras', 'gordon' => 'gordon_descripciones',
                           'proceso_pensante' => 'proceso_pensante_reactivos'];

function asegurar_esquema(PDO $db): void {
    $q = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'opciones' AND COLUMN_NAME = 'factor'");
    if (!(int)$q->fetchColumn()) $db->exec('ALTER TABLE opciones ADD COLUMN factor VARCHAR(10) NULL');
    foreach (['duracion_segundos INT NULL', 'permite_incompleto TINYINT(1) NOT NULL DEFAULT 0'] as $def) {
        $col = strtok($def, ' ');
        $q = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pruebas' AND COLUMN_NAME = '$col'");
        if (!(int)$q->fetchColumn()) $db->exec("ALTER TABLE pruebas ADD COLUMN $def");
    }
    $hay = $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pruebas_iniciadas'")->fetchColumn();
    if (!(int)$hay) $db->exec('CREATE TABLE pruebas_iniciadas (
        asignacion_id INT NOT NULL, prueba_id INT NOT NULL, iniciada_ts INT NOT NULL,
        PRIMARY KEY (asignacion_id, prueba_id),
        FOREIGN KEY (asignacion_id) REFERENCES asignaciones(id) ON DELETE CASCADE,
        FOREIGN KEY (prueba_id) REFERENCES pruebas(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $t = $db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reactivos' AND COLUMN_NAME = 'tipo'")->fetchColumn();
    if ($t && strpos($t, 'seleccion_multiple') === false) $db->exec("ALTER TABLE reactivos MODIFY tipo ENUM('opcion_unica','texto','escala','ordenamiento','mas_menos','escala_grupo','campos','seleccion_multiple') NOT NULL");
}

function slug_texto(string $t): string {
    $t = strtr(strtolower($t), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', 'ü' => 'u']);
    return trim(preg_replace('/[^a-z0-9]+/', '_', $t), '_');
}

function opciones_de(array $ops): array {
    $ord = fn($o) => $o['orden'] ?? $o['posicion_inicial'] ?? 0;
    usort($ops, fn($a, $b) => $ord($a) <=> $ord($b));
    return array_map(fn($o) => [(string)($o['clave'] ?? $ord($o)), (string)($o['texto'] ?? $o['nombre_color'] ?? ''), $o['codigo_hex'] ?? null], $ops);
}

// Pruebas con esquema genérico: pruebas / secciones / reactivos / opciones_reactivo, o con series (Terman).
function candidatos_genericos(string $sql, string $archivo): array {
    $pr = sql_filas($sql, 'pruebas')[0] ?? null;
    if (!$pr || !tiene_tabla($sql, 'reactivos')) return [];
    $base = trim(preg_replace('/^prueba de /', '', (string)$pr['nombre']));
    $slug = slug_texto($base);
    $nombre = 'Prueba de ' . (preg_match('/^\d+ [a-z]{1,3}$/', $base) ? strtoupper(str_replace(' ', '', $base)) : ucwords($base));
    $categoria = (string)($pr['etiqueta'] ?? '');
    $opsPor = [];
    foreach (sql_filas($sql, 'opciones_reactivo') as $o) $opsPor[$o['reactivo_id']][] = $o;
    $reac = sql_filas($sql, 'reactivos');
    $secPor = array_column(sql_filas($sql, 'secciones'), null, 'id');
    $out = [];

    // --- Terman: cada serie se aplica como una prueba con su propio tiempo ---
    if (tiene_tabla($sql, 'series')) {
        $series = sql_filas($sql, 'series');
        usort($series, fn($a, $b) => $a['orden'] <=> $b['orden']);
        foreach ($series as $i => $se) {
            $rs = []; $avisos = []; $nosop = [];
            $mias = array_filter($reac, fn($r) => $r['serie_id'] == $se['id']);
            usort($mias, fn($a, $b) => $a['numero_reactivo'] <=> $b['numero_reactivo']);
            foreach ($mias as $r) {
                $ops = opciones_de($opsPor[$r['id']] ?? []);
                $cfg = null;
                if ($se['tipo_reactivo'] === 'seleccion_multiple_2') { $tipo = 'seleccion_multiple'; $cfg = ['n' => 2]; }
                elseif ($ops) $tipo = 'opcion_unica';
                elseif ($se['tipo_reactivo'] === 'serie_numerica') { $tipo = 'campos'; $cfg = ['n' => 2, 'unidad' => $r['unidad_respuesta']]; }
                elseif ($se['tipo_reactivo'] === 'texto_corto') { $tipo = 'campos'; $cfg = ['n' => 1, 'unidad' => $r['unidad_respuesta']]; }
                else { $nosop[$se['tipo_reactivo']] = true; continue; }
                $rs[] = ['numero' => (int)$r['numero_reactivo'], 'tipo' => $tipo, 'enunciado' => (string)$r['enunciado'], 'config' => $cfg, 'opciones' => $ops];
            }
            if ($nosop) $avisos[] = "Serie {$se['numero_romano']}: tipo no soportado (" . implode(', ', array_keys($nosop)) . ').';
            $instr = ($i === 0 && !empty($pr['instrucciones_generales']) ? $pr['instrucciones_generales'] . "\n\n" : '')
                   . $se['instrucciones'] . (!empty($se['ejemplos']) ? "\n\nEjemplo: " . $se['ejemplos'] : '');
            $out[$slug . '_serie_' . strtolower($se['numero_romano'])] = [
                'archivo' => $archivo, 'reactivos' => $rs, 'nombre' => "$nombre · Serie {$se['numero_romano']}",
                'categoria' => $categoria, 'instrucciones' => $instr, 'avisos' => $avisos,
                'duracion' => $se['tiempo_limite_segundos'] ? (int)$se['tiempo_limite_segundos'] : null,
            ];
        }
        return $out;
    }

    // --- Esquema con secciones (Wonderlic, Razonamiento, 16FP, Edwards...) ---
    if ($reac && !array_key_exists('enunciado', $reac[0])) {
        return [$slug => ['archivo' => $archivo, 'reactivos' => [], 'nombre' => $nombre, 'categoria' => $categoria, 'instrucciones' => null,
            'avisos' => ["$nombre: el SQL solo trae descripciones de los reactivos (por ejemplo «reactivo de antónimos, 5 opciones»), no su texto ni sus opciones. Hace falta el contenido real para poder importarla."]]];
    }
    usort($reac, fn($a, $b) => [$a['seccion_id'], $a['numero_reactivo'] ?? 0] <=> [$b['seccion_id'], $b['numero_reactivo'] ?? 0]);
    $ejemplos = []; $rs = []; $practica = 0; $visuales = []; $nosop = []; $secPractica = [];
    foreach ($reac as $r) {
        $tipoO = (string)$r['tipo_reactivo'];
        $ops = opciones_de($opsPor[$r['id']] ?? []);
        $enun = trim((string)($r['enunciado'] ?? ''));
        if (!empty($r['contenido_adicional']) && strpos($tipoO, 'visual_') !== 0) $enun .= "\n" . $r['contenido_adicional'];
        if ($r['numero_reactivo'] === null) {              // muestra o práctica
            if (!empty($r['respuesta_muestra'])) {
                $t = 'Ejemplo: ' . preg_replace('/^\d+\.\s*/', '', $enun);
                if ($ops) $t .= ' (' . implode(' | ', array_column($ops, 1)) . ')';
                $t .= ' → Respuesta: ' . $r['respuesta_muestra'];
                if (!empty($r['explicacion'])) $t .= '. ' . $r['explicacion'];
                $ejemplos[] = $t;
            } else { $practica++; $secPractica[$r['seccion_id']] = true; }
            continue;
        }
        $n = (int)$r['numero_reactivo']; $cfg = null;
        if (strpos($tipoO, 'visual_') === 0) { $visuales[] = $n; continue; }
        if (preg_match('/^ordenamiento_colores_1_(\d+)$/', $tipoO, $m) && $ops) {
            $tipo = 'ordenamiento';
            $cfg = ['min' => 1, 'max' => (int)$m[1], 'colores' => true, 'ayuda' => $secPor[$r['seccion_id']]['instruccion'] ?? null];
        }
        elseif (preg_match('/^ordenamiento_1_(\d+)$/', $tipoO, $m) && $ops) { $tipo = 'ordenamiento'; $cfg = ['min' => 1, 'max' => (int)$m[1]]; }
        elseif ($ops && preg_match('/^(opcion_multiple_\d+|serie_numerica|serie_letras|grupo_no_viene_bien|eleccion_forzada_ab)$/', $tipoO)) $tipo = 'opcion_unica';
        elseif (preg_match('/^respuesta_abierta_(\d+)$/', $tipoO, $m)) { $tipo = 'campos'; $cfg = ['n' => (int)$m[1]]; }
        elseif ($tipoO === 'fraccion_1' || ($tipoO === 'serie_numerica' && !$ops)) { $tipo = 'campos'; $cfg = ['n' => 1]; }
        else { $nosop[$tipoO] = ($nosop[$tipoO] ?? 0) + 1; continue; }
        $rs[] = ['numero' => $n, 'tipo' => $tipo, 'enunciado' => preg_replace('/^\d+\.\s*/', '', $enun), 'config' => $cfg, 'opciones' => $ops];
    }
    // Si la numeración no es única, se renumera en orden
    if (count(array_unique(array_column($rs, 'numero'))) !== count($rs)) foreach ($rs as $i => $_) $rs[$i]['numero'] = $i + 1;

    $dur = (int)($pr['duracion_segundos'] ?? 0);
    $secTextos = [];
    foreach (sql_filas($sql, 'secciones') as $se) {
        $t = $se['instrucciones'] ?? null;
        if ($t && !isset($secPractica[$se['id']])) $secTextos[] = $t;
    }
    $instr = [];
    if ($dur > 0 || $secTextos) foreach (['descripcion', 'descripcion_general'] as $k) if (!empty($pr[$k])) $instr[] = $pr[$k];
    $instr = array_merge($instr, $secTextos);
    $avisos = [];
    if ($visuales) $avisos[] = "$nombre: se omitieron " . count($visuales) . ' reactivos con figura (números ' . implode(', ', $visuales) . '): el SQL solo trae su descripción, no la imagen.';
    if ($practica) $avisos[] = "$nombre: se omitieron $practica reactivos de práctica sin calificación.";
    foreach ($nosop as $t => $c) $avisos[] = "$nombre: $c reactivos de tipo «{$t}» todavía no se pueden importar.";
    $out[$slug] = [
        'archivo' => $archivo, 'reactivos' => $rs, 'nombre' => $nombre, 'categoria' => $categoria,
        'instrucciones' => trim(implode("\n\n", $instr) . ($ejemplos ? "\n\n" . implode("\n", $ejemplos) : '')) ?: null,
        'avisos' => $avisos, 'duracion' => $dur ?: null,
    ];
    return $out;
}

// Importa todos los .sql de $dir. Devuelve líneas de resultado: [tipo, texto].
function importar_directorio(PDO $db, string $dir): array {
    asegurar_esquema($db);
    $log = []; $cand = [];
    $archivos = glob(rtrim($dir, '/') . '/*.sql') ?: [];
    if (!$archivos) return [['aviso', 'No hay archivos .sql en la carpeta de importación.']];

    foreach ($archivos as $ruta) {
        $sql = file_get_contents($ruta);
        $nombre = basename($ruta);
        $reconocido = false;
        foreach (TABLAS_IMPORTABLES as $clave => $tabla) {
            if (!tiene_tabla($sql, $tabla)) continue;
            $reconocido = true;
            $rs = mapa_reactivos($clave, $sql, $tabla);
            $meta = [];
            foreach (sql_filas($sql, 'pruebas_psicometricas') as $m) if (($m['clave'] ?? '') === $clave) $meta = $m;
            if (!isset($cand[$clave]) || count($rs) > count($cand[$clave]['reactivos'])) {
                $cand[$clave] = [
                    'archivo' => $nombre, 'reactivos' => $rs,
                    'nombre' => $meta['nombre'] ?? ucfirst($clave),
                    'categoria' => $meta['etiqueta'] ?? '',
                    'instrucciones' => $meta['instrucciones'] ?? null,
                    'avisos' => avisos_datos($clave, $rs),
                ];
            }
        }
        if (!$reconocido) {
            $gen = candidatos_genericos($sql, $nombre);
            foreach ($gen as $clave => $c) {
                $reconocido = true;
                if (!isset($cand[$clave]) || count($c['reactivos']) > count($cand[$clave]['reactivos'])) $cand[$clave] = $c;
            }
        }
        if (!$reconocido) $log[] = ['aviso', "$nombre: todavía no hay importador para este formato."];
    }

    foreach ($cand as $clave => $c) {
        $ya = $db->prepare('SELECT id FROM pruebas WHERE clave = ?'); $ya->execute([$clave]);
        if ($ya->fetch()) { $log[] = ['aviso', "{$c['nombre']}: ya estaba importada, se omitió."]; continue; }
        foreach ($c['avisos'] as $av) $log[] = ['aviso', $av];
        if (!$c['reactivos']) { if (!$c['avisos']) $log[] = ['error', "{$c['nombre']}: no se encontraron reactivos en {$c['archivo']}."]; continue; }
        try {
            $db->beginTransaction();
            $db->prepare('INSERT INTO pruebas (clave,nombre,categoria,instrucciones,por_pagina,duracion_segundos,permite_incompleto) VALUES (?,?,?,?,10,?,?)')
               ->execute([$clave, $c['nombre'], $c['categoria'], $c['instrucciones'], $c['duracion'] ?? null, empty($c['duracion']) ? 0 : 1]);
            $pid = (int)$db->lastInsertId();
            $insR = $db->prepare('INSERT INTO reactivos (prueba_id,numero,tipo,enunciado,config_json) VALUES (?,?,?,?,?)');
            $insO = $db->prepare('INSERT INTO opciones (reactivo_id,clave,texto,orden,factor) VALUES (?,?,?,?,?)');
            foreach ($c['reactivos'] as $r) {
                $insR->execute([$pid, $r['numero'], $r['tipo'], $r['enunciado'], isset($r['config']) ? json_encode($r['config'], JSON_UNESCAPED_UNICODE) : null]);
                $rid = (int)$db->lastInsertId();
                foreach ($r['opciones'] as $i => $o) $insO->execute([$rid, $o[0], $o[1], $i + 1, $o[2]]);
            }
            $db->commit();
            $log[] = ['ok', "{$c['nombre']}: " . count($c['reactivos']) . " reactivos importados desde {$c['archivo']}."];
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $log[] = ['error', "{$c['nombre']}: no se pudo importar (" . $e->getMessage() . ')'];
        }
    }
    return $log;
}
