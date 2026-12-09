<?php
declare(strict_types=1);

$CFG = require __DIR__ . '/config.php';
date_default_timezone_set($CFG['timezone']);

session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
session_start();

function cfg(): array { global $CFG; return $CFG; }

function db(): PDO {
    static $pdo = null;
    if (!$pdo) {
        $c = cfg()['db'];
        $pdo = new PDO(
            "mysql:host={$c['host']};dbname={$c['name']};charset={$c['charset']}",
            $c['user'], $c['pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
        $pdo->exec("SET time_zone = '" . date('P') . "'");
    }
    return $pdo;
}

function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// Ruta URL de la carpeta raíz de la aplicación (funciona en subcarpetas)
function base(): string {
    $doc = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '';
    $dir = str_replace('\\', '/', substr(__DIR__, strlen($doc)));
    return rtrim($dir, '/');
}
function go(string $path): never { header('Location: ' . base() . '/' . ltrim($path, '/')); exit; }

function csrf_field(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return '<input type="hidden" name="csrf" value="' . $_SESSION['csrf'] . '">';
}
function csrf_check(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(400);
        exit('La sesión caducó. Regresa e inténtalo de nuevo.');
    }
}

function current_user(): ?array { return $_SESSION['user'] ?? null; }

// Exige un rol. Para evaluados revalida en base de datos que el acceso siga vigente.
function require_role(string $rol): array {
    $u = current_user();
    if (!$u || $u['rol'] !== $rol) go('index.php');
    if ($rol === 'evaluado') {
        $st = db()->prepare('SELECT activo, expira_en FROM usuarios WHERE id = ?');
        $st->execute([$u['id']]);
        $r = $st->fetch();
        if (!$r || !$r['activo'] || ($r['expira_en'] && strtotime($r['expira_en']) < time())) {
            $_SESSION = [];
            go('index.php?expirado=1');
        }
    }
    return $u;
}

function flash(string $k, $v = null) {
    if ($v !== null) { $_SESSION['flash'][$k] = $v; return null; }
    $x = $_SESSION['flash'][$k] ?? null;
    unset($_SESSION['flash'][$k]);
    return $x;
}

function page_head(string $titulo, array $nav = []): void {
    $u = current_user();
    echo '<!doctype html><html lang="es"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<title>' . e($titulo) . ' · AutoTest DPRH</title>'
       . '<link rel="stylesheet" href="' . base() . '/assets/style.css"></head><body>';
    echo '<header class="top"><div class="top-in"><a class="marca" href="' . base() . '/index.php">DPRH<small>AutoTest</small></a><nav>';
    foreach ($nav as $href => $txt) echo '<a href="' . e($href) . '">' . e($txt) . '</a>';
    if ($u) echo '<a href="' . base() . '/logout.php">Cerrar sesión</a>';
    echo '</nav></div></header><main class="wrap">';
}
function page_foot(): void {
    echo '</main><footer class="pie">Dirección de Personal y Recursos Humanos, S.C.P.</footer></body></html>';
}

// Formato legible de una respuesta guardada
function respuesta_texto(array $r, ?string $valor, array $opts): string {
    if ($valor === null || $valor === '') return '—';
    $mapa = [];
    $fac = [];
    foreach ($opts as $o) { $mapa[$o['clave']] = $o['texto']; if (!empty($o['factor'])) $fac[$o['clave']] = $o['factor']; }
    $f = fn($k) => isset($fac[$k]) ? ' [' . $fac[$k] . ']' : '';
    switch ($r['tipo']) {
        case 'opcion_unica': return ($valor . ') ') . ($mapa[$valor] ?? '') . $f($valor);
        case 'ordenamiento':
            $d = json_decode($valor, true) ?: [];
            asort($d);
            $out = [];
            foreach ($d as $k => $pos) $out[] = $pos . '. ' . ($mapa[$k] ?? $k);
            return implode(' | ', $out);
        case 'campos':
            return implode(' | ', array_map(fn($x) => $x === '' ? '—' : $x, json_decode($valor, true) ?: []));
        case 'seleccion_multiple':
            return implode(' | ', array_map(fn($k) => $mapa[$k] ?? $k, json_decode($valor, true) ?: []));
        case 'escala_grupo':
            $d = json_decode($valor, true) ?: [];
            $out = [];
            foreach ($opts as $o) $out[] = $o['texto'] . ': ' . ($d[$o['clave']] ?? '—');
            return implode(' | ', $out);
        case 'mas_menos':
            $d = json_decode($valor, true) ?: [];
            return 'Más: ' . ($mapa[$d['mas'] ?? ''] ?? '—') . $f($d['mas'] ?? '') . ' | Menos: ' . ($mapa[$d['menos'] ?? ''] ?? '—') . $f($d['menos'] ?? '');
        default: return $valor;
    }
}
