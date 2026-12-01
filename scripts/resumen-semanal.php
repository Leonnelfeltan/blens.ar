<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Solo CLI.'); }
date_default_timezone_set('America/Argentina/Buenos_Aires');
require dirname(__DIR__) . '/public/admin/lib.php';

$dry = in_array('--dry-run', $argv, true);

try {
    $pdo = blens_db();
    $hoy = new DateTimeImmutable('today');
    $desde = $hoy->modify('-6 days')->format('Y-m-d');
    $hasta = $hoy->format('Y-m-d');
    $finCobrado = $hoy->modify('+1 day')->format('Y-m-d');

    $s = $pdo->prepare("SELECT COALESCE(SUM(cantidad*monto_unit),0) FROM trabajos WHERE estado='cobrado' AND prueba=? AND fecha_pago >= ? AND fecha_pago < ?");
    $s->execute([modo_prueba($pdo), $desde, $finCobrado]);
    $cobrado = round((float)$s->fetchColumn(), 2);
    $pendiente = 0.0; foreach (fin_pendientes($pdo) as $r) $pendiente += fin_saldo($r);

    $consultas = consultas_pendientes($pdo);

    $cuerpo = 'Cobrado (últimos 7 días): ' . peso($cobrado) . "\n"
        . 'Pendiente por cobrar: ' . peso($pendiente) . "\n"
        . 'Consultas sin responder: ' . $consultas;

    $titulo = 'Resumen semanal · blens.ar';
    if ($dry) { echo $titulo, "\n\n", $cuerpo, "\n"; exit(0); }

    blens_ntfy($titulo, $cuerpo, 'default', 'calendar,chart_with_upwards_trend', [
        ['view', 'Ver panel', 'https://blens.ar/admin/'],
        ['view', 'Ver cobros', 'https://blens.ar/admin/cobros.php'],
    ]);
    echo "Resumen semanal enviado.\n";
} catch (Throwable $x) {
    fwrite(STDERR, 'Error: ' . $x->getMessage() . "\n");
    exit(1);
}
