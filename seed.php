<?php
// Datos iniciales: dos pruebas de ejemplo y una batería. Las demás se importan después.
function seed_pruebas(PDO $db): void {
    $addP = function (string $clave, string $nombre, string $cat, ?string $instr, int $pp) use ($db): int {
        $db->prepare('INSERT INTO pruebas (clave,nombre,categoria,instrucciones,por_pagina) VALUES (?,?,?,?,?)')
           ->execute([$clave, $nombre, $cat, $instr, $pp]);
        return (int)$db->lastInsertId();
    };
    $addR = function (int $pid, int $n, string $tipo, string $enun, array $opts = [], ?array $cfg = null) use ($db): void {
        $db->prepare('INSERT INTO reactivos (prueba_id,numero,tipo,enunciado,config_json) VALUES (?,?,?,?,?)')
           ->execute([$pid, $n, $tipo, $enun, $cfg ? json_encode($cfg) : null]);
        $rid = (int)$db->lastInsertId();
        $i = 1;
        foreach ($opts as $clave => $texto) {
            $db->prepare('INSERT INTO opciones (reactivo_id,clave,texto,orden) VALUES (?,?,?,?)')
               ->execute([$rid, (string)$clave, $texto, $i++]);
        }
    };

    // Cuestionario Final (20 preguntas)
    $cf = $addP('cuestionario_final', 'Cuestionario Final', 'cuestionario_final', null, 10);
    $qs = [
        '¿Qué hace en sus ratos libres?', 'Describa como es su vida familiar', '¿Cómo considera su estado de salud?',
        '¿Cuáles son sus motivaciones laborales y personales?', '¿Está empleado actualmente?', '¿Por qué quiere el puesto?',
        'Si está laborando actualmente ¿por qué solicita el puesto?',
        '¿En general, qué es lo que más le ha gustado de sus trabajos anteriores?', '¿Qué es lo que menos le ha agradado?',
        '¿Trabaja mejor solo o en quipo?, ¿por qué?', '¿Cuál ha sido su máximo logro laboral?',
        '¿Qué es lo primero que harías al ingresar a un trabajo?', '¿Qué es lo último o lo que NO harías al ingresar a un trabajo?',
        '¿Qué es lo que más admiras de una persona?, ¿por qué?', '¿Qué es lo que más rechazas de una persona?, ¿por qué?',
        '¿Cuáles son sus metas a corto plazo y largo plazo?', '¿Cómo te describes a ti mismo?',
        'Menciona tus cualidades laborales:', 'Menciona tus defectos laborales:', '¿Por qué te consideras apto para el puesto?',
    ];
    foreach ($qs as $i => $q) {
        $n = $i + 1;
        if ($n === 5) $addR($cf, $n, 'opcion_unica', $q, ['Si' => 'Sí', 'No' => 'No']);
        else $addR($cf, $n, 'texto', $q);
    }

    // Allport: 10 grupos, ordenar del 6 (mayor preferencia) al 1 (menor), sin empates
    $al = $addP('allport', 'Prueba de Allport', 'personalidad',
        'Ordene los calificativos de cada grupo del 6 (el que más prefiere) al 1 (el que menos prefiere). No puede repetir números.', 2);
    $g = [
        '1 - intereses personales' => ['autodeterminación','justicia','cultura','dinero','servicio','conocimientos'],
        '2 - motivadores personales' => ['ser lider','continuar estudiando','cristalizar sueños','ayudar a otros','incrementar riquezas','prosecucion de las artes'],
        '3 - pasatiempos favoritos' => ['caritativos','estudios','politica','inversiones','museos','contemplación'],
        '4 - metas profesionales' => ['artisticas','cientificas','negocio propio','politica','juez','sacerdote'],
        '5 - autodesarrollo' => ['crecimiento espiritual','actividades humanitarias','papeles de liderazgo','finanzas personales','terminación de estudios','desarrollo habilidades artísticas'],
        '6 - intereses educacionales' => ['ciencias fisicas','ciencias politicas','teologia','artes','finanzas','sociologia'],
        '7 - reputacion deseada' => ['centro de influencia','buen samaritano','capitalista','conciliador','esteta','intelectual'],
        '8 - papel en la sociedad' => ['filantropo','patron','lider politico','patrocinador de arte','lider intelectual','consejero espiritual'],
        '9 - metas personales' => ['humanitarias','economicas','cientificas','politicas','erudicion','reformador social'],
        '10 - entretenimiento y diversiones' => ['enseñanza','drama','comunitarias','negocios','deportes','religion'],
    ];
    $n = 1;
    foreach ($g as $enun => $cals) {
        $opts = [];
        foreach ($cals as $k => $c) $opts[(string)($k + 1)] = $c;
        $addR($al, $n++, 'ordenamiento', $enun, $opts, ['min' => 1, 'max' => 6]);
    }

    $db->prepare('INSERT INTO baterias (nombre) VALUES (?)')->execute(['Batería de demostración']);
    $bid = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO bateria_pruebas (bateria_id,prueba_id,orden) VALUES (?,?,1),(?,?,2)')->execute([$bid, $al, $bid, $cf]);
}
