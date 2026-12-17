<?php
declare(strict_types=1);

// La configuración puede vivir FUERA de la carpeta web: ../autotest-config.php tiene prioridad.
$cfgExterno = dirname(__DIR__) . '/autotest-config.php';
$CFG = require (is_file($cfgExterno) ? $cfgExterno : __DIR__ . '/config.php');
$CFG += ['forzar_https' => false, 'confiar_proxy' => false, 'inactividad_admin' => 3600, 'inactividad_evaluado' => 7200];
date_default_timezone_set($CFG['timezone']);

// Nunca mostrar errores técnicos al público (pueden revelar rutas o datos de conexión); se registran en el log.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
set_exception_handler(function (Throwable $e): void {
    error_log('[AutoTest] ' . get_class($e) . ': ' . $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) { http_response_code(500); header('Content-Type: text/html; charset=utf-8'); }
    echo '<!doctype html><meta charset="utf-8"><title>Error</title><p style="font-family:sans-serif;padding:2rem">Ocurrió un error. Inténtalo de nuevo y, si continúa, avisa a DPRH.</p>';
    exit;
});

$ES_HTTPS = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
         || ($CFG['confiar_proxy'] && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
if ($CFG['forzar_https'] && !$ES_HTTPS && PHP_SAPI !== 'cli') {
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if (!preg_match('/^[A-Za-z0-9.-]+(:\d+)?$/', $host)) { http_response_code(400); exit('Solicitud no válida.'); }
    header('Location: https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
    exit;
}

// Cabeceras de seguridad. Los scripts propios llevan un nonce; no se permite ningún recurso externo.
$NONCE = base64_encode(random_bytes(16));
function nonce(): string { global $NONCE; return $NONCE; }
header_remove('X-Powered-By');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'none'; script-src 'self' 'nonce-$NONCE'; style-src 'self' 'unsafe-inline'; "
     . "img-src 'self' data:; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if ($ES_HTTPS) header('Strict-Transport-Security: max-age=31536000');

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('AUTOTEST_DPRH');
session_set_cookie_params(['lifetime' => 0, 'path' => (base() ?: '/'), 'secure' => $ES_HTTPS, 'httponly' => true, 'samesite' => 'Lax']);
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
    $limite = $rol === 'admin' ? cfg()['inactividad_admin'] : cfg()['inactividad_evaluado'];
    if (time() - ($_SESSION['ultima'] ?? time()) > $limite) { $_SESSION = []; go('index.php?inactivo=1'); }
    $_SESSION['ultima'] = time();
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

function ip_cliente(): string {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    // Solo se confía en X-Forwarded-For si el administrador lo activó (confiar_proxy) y el valor es una IP válida
    if (cfg()['confiar_proxy'] && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $p = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
        if (filter_var($p, FILTER_VALIDATE_IP)) $ip = $p;
    }
    return substr($ip, 0, 45);
}

// Límite de intentos de login por dirección IP (10 fallos en 15 minutos). Si la tabla no existe, no bloquea.
function login_bloqueado(): bool {
    try {
        $s = db()->prepare('SELECT COUNT(*) FROM intentos_login WHERE ip = ? AND ts > ?');
        $s->execute([ip_cliente(), time() - 900]);
        return (int)$s->fetchColumn() >= 10;
    } catch (Throwable $e) { error_log('[AutoTest] limitador: ' . $e->getMessage()); return false; }
}
function login_fallo(string $usuario): void {
    try {
        db()->prepare('INSERT INTO intentos_login (ip, usuario, ts) VALUES (?,?,?)')->execute([ip_cliente(), substr($usuario, 0, 40), time()]);
        if (random_int(1, 20) === 1) db()->prepare('DELETE FROM intentos_login WHERE ts < ?')->execute([time() - 86400]);
    } catch (Throwable $e) { error_log('[AutoTest] limitador: ' . $e->getMessage()); }
}

function nav_admin(): array {
    return ['index.php' => 'Evaluados', 'pruebas.php' => 'Pruebas y baterías', 'cuenta.php' => 'Mi cuenta'];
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
       . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="theme-color" content="#2F78C4">'
       . '<title>' . e($titulo) . ' · AutoTest DPRH</title>'
       . '<link rel="stylesheet" href="' . base() . '/assets/style.css"></head><body>';
    echo '<header class="top"><div class="top-in"><a class="marca" href="' . base() . '/index.php">DPRH<small>AutoTest</small></a><nav>';
    foreach ($nav as $href => $txt) echo '<a href="' . e($href) . '">' . e($txt) . '</a>';
    if ($u) echo '<a href="' . base() . '/logout.php">Cerrar sesión</a>';
    echo '</nav></div></header><main class="wrap">';
}
function page_foot(): void {
    echo '</main><footer class="pie">Dirección de Personal y Recursos Humanos, S.C.P.</footer>';
    echo '<script nonce="' . nonce() . '">document.addEventListener("click",function(e){var b=e.target.closest("button[data-confirm]");if(b&&!confirm(b.dataset.confirm))e.preventDefault();});'
       . 'document.addEventListener("submit",function(e){var f=e.target;if(f.dataset&&f.dataset.confirm&&!confirm(f.dataset.confirm))e.preventDefault();});</script>';
    echo '</body></html>';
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
