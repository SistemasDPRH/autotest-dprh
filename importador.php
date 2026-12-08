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
                           'cleaver' => 'cleaver_palabras', 'gordon' => 'gordon_descripciones'];

function asegurar_esquema(PDO $db): void {
    $q = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'opciones' AND COLUMN_NAME = 'factor'");
    if (!(int)$q->fetchColumn()) $db->exec('ALTER TABLE opciones ADD COLUMN factor VARCHAR(10) NULL');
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
        if (!$reconocido) $log[] = ['aviso', "$nombre: todavía no hay importador para este formato."];
    }

    foreach ($cand as $clave => $c) {
        $ya = $db->prepare('SELECT id FROM pruebas WHERE clave = ?'); $ya->execute([$clave]);
        if ($ya->fetch()) { $log[] = ['aviso', "{$c['nombre']}: ya estaba importada, se omitió."]; continue; }
        foreach ($c['avisos'] as $av) $log[] = ['aviso', $av];
        if (!$c['reactivos']) { $log[] = ['error', "{$c['nombre']}: no se encontraron reactivos en {$c['archivo']}."]; continue; }
        try {
            $db->beginTransaction();
            $db->prepare('INSERT INTO pruebas (clave,nombre,categoria,instrucciones,por_pagina) VALUES (?,?,?,?,10)')
               ->execute([$clave, $c['nombre'], $c['categoria'], $c['instrucciones']]);
            $pid = (int)$db->lastInsertId();
            $insR = $db->prepare('INSERT INTO reactivos (prueba_id,numero,tipo,enunciado) VALUES (?,?,?,?)');
            $insO = $db->prepare('INSERT INTO opciones (reactivo_id,clave,texto,orden,factor) VALUES (?,?,?,?,?)');
            foreach ($c['reactivos'] as $r) {
                $insR->execute([$pid, $r['numero'], $r['tipo'], $r['enunciado']]);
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
