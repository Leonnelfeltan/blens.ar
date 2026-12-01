<?php
declare(strict_types=1);
require __DIR__ . '/../../blens-config/bootstrap.php';
require __DIR__ . '/lib.php';
session_start();
header('X-Robots-Tag: noindex'); header('Cache-Control: no-store'); header('X-Frame-Options: DENY');

$cfg = blens_cfg(); $pdo = blens_db(); $mp = modo_prueba($pdo);
blens_migrar();
if (!empty($_SESSION['ok'])) blens_acreditar_tna($pdo);
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$_SESSION['t'] ??= bin2hex(random_bytes(16));
$msg = '';
if (($_POST['a'] ?? '') === 'login') {
    if ($w = blens_bloqueado('admin')) { $msg = 'Demasiados intentos. Probá de nuevo en ' . (int)ceil($w / 60) . ' min.'; }
    else {
        $okU = hash_equals($cfg['admin_user'], (string)($_POST['u'] ?? ''));
        if ($okU && password_verify((string)($_POST['p'] ?? ''), $cfg['admin_hash'])) {
            blens_ok('admin'); session_regenerate_id(true); $_SESSION['ok'] = 1; $_SESSION['t'] = bin2hex(random_bytes(16));
            header('Location: ./'); exit;
        }
        blens_fallo('admin'); usleep(900000); $msg = 'Usuario o clave incorrectos.';
    }
}
if (($_POST['a'] ?? '') === 'logout' && !empty($_SESSION['ok'])) { blens_session_expire(); header('Location: ./'); exit; }
$auth = !empty($_SESSION['ok']);
$MESES = [1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
$ym = date('Y-m');
$mesTxt = ($MESES[(int)substr($ym, 5, 2)] ?? '') . ' ' . substr($ym, 0, 4);
$consN = 0; $cuotas = [];
if ($auth) {
    $consN = consultas_pendientes($pdo);
    blens_sincronizar_abonos_mes($pdo, $ym);
    $ini = $ym . '-01'; $fin = date('Y-m-t', strtotime($ini));
    $s = $pdo->prepare("SELECT c.id,c.empresa,c.nombre,c.abono_mensual,t.id AS abono_id,t.monto_unit FROM clientes c JOIN (SELECT cliente_id,MAX(id) AS id FROM trabajos WHERE tipo='abono' AND prueba=? AND fecha BETWEEN ? AND ? GROUP BY cliente_id) x ON x.cliente_id=c.id JOIN trabajos t ON t.id=x.id WHERE c.abono_mensual>0 AND t.estado<>'cobrado' ORDER BY c.empresa,c.nombre");
    $s->execute([$mp, $ini, $fin]); $cuotas = $s->fetchAll();
}
?><!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="robots" content="noindex">
<title>Inicio | blens.ar</title><link rel="icon" href="../assets/favicon.svg" type="image/svg+xml"><link rel="manifest" href="manifest.webmanifest"><link rel="apple-touch-icon" href="icons/apple-touch-icon.png"><meta name="theme-color" content="#0b0b0b"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-status-bar-style" content="black-translucent"><link rel="stylesheet" href="admin.css?v=38"></head><body>
<svg class="sprite" aria-hidden="true"><symbol id="mark" viewBox="0 0 130 130"><polygon points="0,0 70,0 100,30 100,100 0,100" fill="#F5F1EA"/><polygon points="60,45 125,45 125,125 45,125 45,60" fill="#F5F1EA"/><polygon points="60,45 100,45 100,64 86,72 100,80 100,100 45,100 45,60" fill="#FF5A1F"/></symbol></svg>
<?php if (!$auth): ?>
<form class="login" method="post"><h1 class="lh"><svg class="mark"><use href="#mark"/></svg><span class="wm">blens<i></i><b>ar</b></span> · panel</h1>
<?php if ($msg) echo '<p class="err">' . $e($msg) . '</p>'; ?>
<input type="hidden" name="a" value="login"><input type="hidden" name="t" value="<?= $e($_SESSION['t']) ?>">
<input name="u" placeholder="Usuario * obligatorio" autocomplete="username" required><input name="p" type="password" placeholder="Clave * obligatorio" autocomplete="current-password" required><button>Entrar</button></form>
<?php else: require __DIR__ . '/nav.php'; ?>
<section class="fin-panel dash">
  <div class="dash-head"><div><h1>Hola</h1><span class="mut">Resumen rápido de <?= $e($mesTxt) ?></span></div></div>
  <div class="kpis fin">
    <a class="kpi fin link" href="cobros.php" title="Ver cuotas del mes"><span class="k">Cuotas por cobrar</span><b class="<?= $cuotas ? 'warn' : '' ?>"><?= count($cuotas) ?></b><span class="mut">abono mensual pendiente de <?= $e($mesTxt) ?></span></a>
    <a class="kpi fin link" href="consultas.php" title="Ver consultas"><span class="k">Consultas sin responder</span><b class="<?= $consN > 0 ? 'warn' : '' ?>"><?= $consN ?></b><span class="mut">mensajes de la web</span></a>
  </div>
  <div class="fin-grid">
    <div class="fin-box">
      <h2>Cuotas pendientes de <?= $e($mesTxt) ?></h2>
      <div class="c360-list">
        <?php foreach ($cuotas as $c): ?><div class="c360-item"><span><a href="cobros.php?mes=<?= $e($ym) ?>&amp;c=<?= (int)$c['id'] ?>#abonos"><b><?= $e($c['empresa'] ?: $c['nombre']) ?></b></a><br><span class="mut">Abono mensual <?= $e(peso((float)$c['abono_mensual'])) ?></span></span><a class="btn g" href="cobros.php?mes=<?= $e($ym) ?>#abonos">Cobrar</a></div><?php endforeach; if (!$cuotas) echo '<p class="mut">Todas las cuotas del mes están cobradas.</p>'; ?>
      </div>
    </div>
    <div class="fin-box">
      <h2>Accesos</h2>
      <div class="quick-actions">
        <a class="btn" href="clientes.php">Clientes</a>
        <a class="btn g" href="cobros.php">Cobros</a>
        <a class="btn g" href="proyectos.php">Proyectos</a>
        <a class="btn g" href="presupuestos.php">Presupuestos</a>
        <a class="btn g" href="consultas.php">Consultas</a>
      </div>
    </div>
  </div>
</section>
<?php endif; ?><script src="admin.js?v=37"></script></body></html>
