<?php
declare(strict_types=1);
require __DIR__ . '/../../blens-config/bootstrap.php';
require __DIR__ . '/lib.php';
require __DIR__ . '/drive.php';
session_start();
header('X-Robots-Tag: noindex'); header('Cache-Control: no-store'); header('X-Frame-Options: DENY');
if (empty($_SESSION['ok'])) { header('Location: ./'); exit; }
$pdo = blens_db(); blens_migrar($pdo);
$consN = consultas_pendientes($pdo);
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$tipoDe = fn(array $r): string => ((string)($r['tipo'] ?? 'video') === 'fotos') ? 'fotos' : 'video';
$msg = $_SESSION['flash'] ?? ''; unset($_SESSION['flash']);
$acc = $_SESSION['acceso'] ?? null; unset($_SESSION['acceso']);
const PRIV = '/var/www/blens-private/entregas';
const COLA = '/var/www/blens-private/cola';
const VIDEOS = ['video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/x-matroska' => 'mkv', 'video/webm' => 'webm'];
function privado(?string $rel): ?string {
    if (!$rel) return null;
    if (!is_dir(PRIV)) @mkdir(PRIV, 0750, true);
    return @rename(__DIR__ . '/../' . $rel, PRIV . '/' . basename($rel)) ? basename($rel) : throw new RuntimeException('No se pudo guardar en la carpeta privada (permisos de /var/www/blens-private).');
}
function txt_subir(): ?string {
    if (empty($_FILES['archivo_txt']['name'])) return null;
    $u = $_FILES['archivo_txt'];
    if ($u['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('No se pudo subir el archivo .txt (código ' . $u['error'] . ').');
    if ($u['size'] > 1048576) throw new RuntimeException('El archivo .txt no puede superar 1 MB.');
    $ext = strtolower(pathinfo((string)$u['name'], PATHINFO_EXTENSION));
    if ($ext !== 'txt') throw new RuntimeException('El archivo tiene que ser .txt.');
    if (!is_dir(PRIV)) @mkdir(PRIV, 0750, true);
    $dest = 'txt_' . bin2hex(random_bytes(12)) . '.txt';
    if (!move_uploaded_file($u['tmp_name'], PRIV . '/' . $dest)) throw new RuntimeException('No se pudo guardar el archivo .txt en la carpeta privada.');
    @file_put_contents(PRIV . '/' . $dest . '.name', mb_substr(trim((string)$u['name']), 0, 200));
    return $dest;
}
function txt_borrar(?string $nombre): void {
    $nombre = basename((string)$nombre);
    if ($nombre === '' || !str_starts_with($nombre, 'txt_')) return;
    @unlink(PRIV . '/' . $nombre);
    @unlink(PRIV . '/' . $nombre . '.name');
}
function registrar_trabajo_entrega(PDO $pdo, int $clienteId, int $entregaId, string $titulo, string $tipo, ?float $monto = null, array $post = []): void {
    $tipoTrabajo = $tipo === 'fotos' ? 'foto' : 'video';
    $q = $pdo->prepare('SELECT * FROM trabajos WHERE entrega_id=? ORDER BY id DESC LIMIT 1'); $q->execute([$entregaId]); $tr = $q->fetch() ?: null;
    if ($monto === null) {
        if ($tr) $monto = fin_total($tr);
        else {
            $q = $pdo->prepare('SELECT tarifa_video,tarifa_foto FROM clientes WHERE id=?'); $q->execute([$clienteId]); $cl = $q->fetch();
            if (!$cl) return;
            $tarifa = $tipo === 'fotos' ? ($cl['tarifa_foto'] ?? 0) : ($cl['tarifa_video'] ?? 0);
            $monto = round(max(0, (float)$tarifa), 2);
        }
    }
    $monto = round(max(0, $monto), 2);
    $detalle = mb_substr(trim($titulo), 0, 200);
    if ($detalle === '') $detalle = mb_substr(trim((string)($post['descripcion'] ?? '')), 0, 200);
    if ($detalle === '') $detalle = $tipo === 'fotos' ? 'Pack de fotos' : 'Video';
    $unidad = fin_unidad((string)($post['unidad_negocio'] ?? ($tr['unidad_negocio'] ?? 'audiovisual')));
    if (!$tr) {
        $pago = fin_datos_pago_post($post, $monto);
        $pdo->prepare('INSERT INTO trabajos (cliente_id,fecha,tipo,detalle,cantidad,monto_unit,prueba,estado,medio,fecha_pago,unidad_negocio,medio_pago,monto_senia,entrega_id) VALUES (?,?,?,?,1,?,?,?,?,?,?,?,?,?)')->execute([
            $clienteId, date('Y-m-d'), $tipoTrabajo, $detalle, $monto, modo_prueba($pdo) ? 1 : 0, $pago['estado'], $pago['medio'], $pago['fecha_pago'],
            $unidad, $pago['medio_pago'], $pago['abonado'], $entregaId,
        ]);
        return;
    }
    $estado = (string)$tr['estado'];
    $senia = fin_num((float)($tr['monto_senia'] ?? 0));
    $seniaPost = trim((string)($post['monto_senia'] ?? ''));
    if ($seniaPost !== '') $senia = fin_num((float)str_replace(',', '.', $seniaPost));
    if ($monto <= 0) { $estado = 'pendiente'; $senia = 0; }
    elseif ($estado === 'cobrado' || $senia >= $monto) { $estado = 'cobrado'; $senia = $monto; }
    elseif ($senia > 0) $estado = 'pendiente';
    $fechaPago = $estado === 'cobrado' ? (string)(($tr['fecha_pago'] ?? '') ?: date('Y-m-d')) : null;
    $pdo->prepare('UPDATE trabajos SET tipo=?,detalle=?,cantidad=1,monto_unit=?,estado=?,medio=?,medio_pago=?,fecha_pago=?,unidad_negocio=?,monto_senia=? WHERE id=?')->execute([
        $tipoTrabajo, $detalle, $monto, $estado, $tr['medio'], $tr['medio_pago'], $fechaPago, $unidad, $senia, (int)$tr['id'],
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['t'], (string)($_POST['t'] ?? ''))) { http_response_code(400); exit('Sesión vencida. Recargá la página.'); }
    $a = $_POST['a'] ?? ''; $c = (int)($_POST['cid'] ?? 0);
    try {
        if ($a === 'cliente') {
            $n = mb_substr(trim((string)($_POST['nombre'] ?? '')), 0, 80); $u = strtolower(trim((string)($_POST['usuario'] ?? '')));
            $tel = mb_substr(trim((string)($_POST['telefono'] ?? '')), 0, 30); $emp = mb_substr(trim((string)($_POST['empresa'] ?? '')), 0, 100);
            $tar = fn($k) => ($_POST[$k] ?? '') === '' ? null : (int)preg_replace('/\D/', '', (string)$_POST[$k]); $tv = $tar('tarifa_video'); $tf = $tar('tarifa_foto'); $abono = $tar('abono_mensual'); $act = isset($_POST['activo']) ? 1 : 0; $k = (string)($_POST['clave'] ?? ''); $gen = '';
            if ($n === '' || !preg_match('/^[a-z0-9._@-]{3,60}$/', $u)) throw new RuntimeException('Completá el nombre y un usuario de 3 a 60 caracteres (letras, números, punto, guion o @).');
            if ($k !== '' && mb_strlen($k) < 6) throw new RuntimeException('La clave tiene que tener al menos 6 caracteres.');
            $lg = up('logo', ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'], 5 * 1048576); $lg = $lg ? logo_proc($lg) : null;
            $lw = isset($_POST['logo_web']) ? 1 : 0; $quitar = isset($_POST['quitar_logo']); $oldLogo = null;
            if ($c) { $q0 = $pdo->prepare('SELECT logo FROM clientes WHERE id=?'); $q0->execute([$c]); $oldLogo = $q0->fetchColumn() ?: null; }
            if (!$c) {
                if ($k === '') { $k = blens_clave_nueva(); $gen = $k; }
                $pdo->prepare('INSERT INTO clientes (nombre,empresa,usuario,clave_hash,telefono,activo,tarifa_video,tarifa_foto,abono_mensual,cambiar_clave,clave_inicial_hasta,logo,logo_web) VALUES (?,?,?,?,?,?,?,?,?,1,DATE_ADD(NOW(), INTERVAL 7 DAY),?,?)')->execute([$n, $emp, $u, password_hash($k, PASSWORD_DEFAULT), $tel, $act, $tv, $tf, $abono, $lg, $lw]);
                $c = (int)$pdo->lastInsertId();
            } else {
                $pdo->prepare('UPDATE clientes SET nombre=?,empresa=?,usuario=?,telefono=?,activo=?,tarifa_video=?,tarifa_foto=?,abono_mensual=?,logo=COALESCE(?,logo),logo_web=? WHERE id=?')->execute([$n, $emp, $u, $tel, $act, $tv, $tf, $abono, $lg, $lw, $c]);
                if ($quitar && !$lg) $pdo->prepare('UPDATE clientes SET logo=NULL WHERE id=?')->execute([$c]);
                if ($oldLogo && ($lg || $quitar)) rmlogo($oldLogo);
                if ($k !== '') $pdo->prepare('UPDATE clientes SET clave_hash=?,cambiar_clave=1,clave_inicial_hasta=DATE_ADD(NOW(), INTERVAL 7 DAY) WHERE id=?')->execute([password_hash($k, PASSWORD_DEFAULT), $c]);
            }
            $_SESSION['flash'] = 'Cliente guardado.';
            if ($k !== '') $_SESSION['acceso'] = ['n' => $n, 'u' => $u, 'k' => $k, 'tel' => $tel];
            header("Location: clientes.php?c=$c"); exit;
        }
        if ($a === 'nueva_clave') {
            $nk = blens_clave_nueva();
            $pdo->prepare('UPDATE clientes SET clave_hash=?,cambiar_clave=1,clave_inicial_hasta=DATE_ADD(NOW(), INTERVAL 7 DAY) WHERE id=?')->execute([password_hash($nk, PASSWORD_DEFAULT), $c]);
            $q = $pdo->prepare('SELECT nombre,usuario,telefono FROM clientes WHERE id=?'); $q->execute([$c]); $r = $q->fetch();
            if ($r) $_SESSION['acceso'] = ['n' => $r['nombre'], 'u' => $r['usuario'], 'k' => $nk, 'tel' => $r['telefono']];
            $_SESSION['flash'] = 'Clave nueva guardada.'; header("Location: clientes.php?c=$c"); exit;
        }
        if ($a === 'ver_como') {
            $q = $pdo->prepare('SELECT id FROM clientes WHERE id=?'); $q->execute([$c]);
            if ($q->fetch()) {
                session_write_close(); session_name('blens_cliente');
                                session_start(); session_regenerate_id(true); $_SESSION['cid'] = $c; $_SESSION['vista'] = 1; $_SESSION['t'] = bin2hex(random_bytes(16)); session_write_close();
                header('Location: ../portal/'); exit;
            }
        }
        if ($a === 'del_cliente') {
            $q = $pdo->prepare('SELECT preview,poster FROM entregas WHERE cliente_id=?'); $q->execute([$c]);
            foreach ($q as $r) { blens_borrar_media_archivo($pdo, $r['preview']); blens_borrar_media_archivo($pdo, $r['poster']); }
            $q2 = $pdo->prepare('SELECT logo FROM clientes WHERE id=?'); $q2->execute([$c]); blens_borrar_media_archivo($pdo, (string)$q2->fetchColumn());
            $pdo->prepare('DELETE FROM clientes WHERE id=?')->execute([$c]);
            $_SESSION['flash'] = 'Cliente eliminado.'; header('Location: clientes.php'); exit;
        }
        if ($a === 'entrega') {
            $n0 = (string)($_POST['nonce'] ?? '');
            if ($n0 !== '' && isset($_SESSION['nonces'][$n0])) { $_SESSION['flash'] = 'Esa entrega ya estaba guardada.'; header("Location: clientes.php?c=$c"); exit; }
            if ($n0 !== '') $_SESSION['nonces'][$n0] = 1;
            $id = (int)($_POST['id'] ?? 0); $t = mb_substr(trim((string)($_POST['titulo'] ?? '')), 0, 120); $d = mb_substr(str_replace("\r\n", "\n", trim((string)($_POST['descripcion'] ?? ''))), 0, 4000); $tituloAuto = false;
            $tipoEn = (string)($_POST['tipo_entrega'] ?? 'video');
            if (!in_array($tipoEn, ['video', 'fotos'], true)) $tipoEn = 'video';
            $precioRaw = trim((string)($_POST['precio'] ?? ''));
            $precio = $precioRaw === '' ? null : round(max(0, (float)str_replace(',', '.', $precioRaw)), 2);
            $hd = trim((string)($_POST['link_hd'] ?? '')); $k4 = ''; $pj = (int)($_POST['proyecto_id'] ?? 0) ?: null;
            $portadaUrl = trim((string)($_POST['portada_url'] ?? '')); $portadaDriveId = '';
            $publicar = isset($_POST['publicar_web']); $webPj = (int)($_POST['web_proyecto_id'] ?? 0);
            $webCat = (string)($_POST['web_categoria'] ?? 'reels'); if (!in_array($webCat, ['reels', 'cobertura', 'estrategia'], true)) $webCat = 'reels';
            $webVisible = isset($_POST['web_visible']); $webCli = isset($_POST['mostrar_cliente']);
            $webFormato = blens_formato((string)($_POST['formato'] ?? '9:16'));
            if ($tipoEn === 'fotos') {
                $pj = null;
                if ($hd === '') throw new RuntimeException('Pegá el link de la carpeta o archivo de Google Drive del pack de fotos.');
            } else {
                if ($pj) { $q0 = $pdo->prepare('SELECT id FROM proyectos WHERE id=? AND (cliente_id=? OR cliente_id IS NULL)'); $q0->execute([$pj, $c]); if (!$q0->fetchColumn()) throw new RuntimeException('Ese proyecto no pertenece a este cliente.'); }
                if ($hd === '' && !$pj) throw new RuntimeException('Pegá el link de Google Drive o vinculá un proyecto de la web.');
            }
            if (($hd !== '' && !blens_drive_url_valida($hd)) || ($k4 !== '' && !blens_drive_url_valida($k4))) throw new RuntimeException('Los links tienen que ser de Google Drive y empezar con https://');
            if ($portadaUrl !== '' && !blens_drive_url_valida($portadaUrl)) throw new RuntimeException('La portada tiene que ser un link de Google Drive y empezar con https://');
            if ($portadaUrl !== '') {
                $portadaDriveId = blens_drive_id($portadaUrl);
                if ($portadaDriveId === '') throw new RuntimeException('No pude leer el ID de la portada de Drive.');
            }
            $old = null;
            if ($id) { $s = $pdo->prepare('SELECT * FROM entregas WHERE id=? AND cliente_id=?'); $s->execute([$id, $c]); $old = $s->fetch(); if (!$old) throw new RuntimeException('Entrega inexistente.'); }
            if ($precio === null) {
                if ($old && $old['precio'] !== null) $precio = round(max(0, (float)$old['precio']), 2);
                else {
                    $qt = $pdo->prepare('SELECT tarifa_video,tarifa_foto FROM clientes WHERE id=?'); $qt->execute([$c]); $ct = $qt->fetch() ?: [];
                    $tarifa = $tipoEn === 'fotos' ? (int)($ct['tarifa_foto'] ?? 0) : (int)($ct['tarifa_video'] ?? 0);
                    $precio = round(max(0, (float)$tarifa), 2);
                }
            }
            $txt = txt_subir();
            $mp4 = null; $pos = null; $auto = null;
            if ($tipoEn === 'video') {
                $detectado = blens_video_formato((string)($_FILES['mp4']['tmp_name'] ?? ''));
                if ($detectado !== '') $webFormato = $detectado;
                $subido = up('mp4', VIDEOS, 500 * 1048576);
                if ($subido) [$mp4, $auto] = procesar($subido);
                $pos = up('poster', ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'], 8 * 1048576);
                if ($auto) { if ($pos) rmf($auto); else $pos = $auto; }
                $mp4 = privado($mp4); $pos = privado($pos);
                if (!$pos && $portadaDriveId !== '') $pos = 'drive:' . $portadaDriveId;
                if (!$pos && empty($old['poster'])) {
                    $idVideo = blens_drive_id($hd);
                    if ($idVideo !== '') { $pos = 'drive:' . $idVideo; $portadaDriveId = $idVideo; }
                }
                if ($mp4 && !empty($_FILES['mp4']['name'])) @file_put_contents(PRIV . '/' . basename($mp4) . '.name', trim(pathinfo((string)$_FILES['mp4']['name'], PATHINFO_FILENAME)));
            }
            if ($t === '') {
                $tituloAuto = true;
                $nombreArchivo = (string)($_FILES['mp4']['name'] ?? '');
                if ($tipoEn === 'video' && $nombreArchivo !== '') {
                    $t = mb_substr(trim(pathinfo($nombreArchivo, PATHINFO_FILENAME)), 0, 120);
                } elseif ($old && trim((string)$old['titulo']) !== '') {
                    $t = (string)$old['titulo'];
                }
                if ($t === '') $t = $tipoEn === 'fotos' ? 'Pack de fotos sin título' : 'Video sin título';
            }
            if ($old) {
                if ($tipoEn === 'fotos') {
                    $pdo->prepare('UPDATE entregas SET tipo=?,titulo=?,descripcion=?,link_hd=?,link_4k=?,precio=?,preview=NULL,poster=NULL,proyecto_id=NULL,archivo_txt=COALESCE(?,archivo_txt),version_num=version_num+1 WHERE id=?')->execute([$tipoEn, $t, $d, $hd, $k4, $precio, $txt, $id]);
                    blens_borrar_media_archivo($pdo, $old['preview']); blens_borrar_media_archivo($pdo, $old['poster']);
                } else {
                    $pdo->prepare('UPDATE entregas SET tipo=?,titulo=?,descripcion=?,link_hd=?,link_4k=?,precio=?,preview=COALESCE(?,preview),poster=COALESCE(?,poster),proyecto_id=?,archivo_txt=COALESCE(?,archivo_txt),version_num=version_num+1 WHERE id=?')->execute([$tipoEn, $t, $d, $hd, $k4, $precio, $mp4, $pos, $pj, $txt, $id]);
                    if ($mp4) blens_borrar_media_archivo($pdo, $old['preview']); if ($pos) blens_borrar_media_archivo($pdo, $old['poster']);
                }
                if ($txt) txt_borrar((string)($old['archivo_txt'] ?? ''));
            } else {
                $pdo->prepare('INSERT INTO entregas (cliente_id,tipo,titulo,descripcion,link_hd,link_4k,precio,preview,poster,proyecto_id,archivo_txt) VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute([$c, $tipoEn, $t, $d, $hd, $k4, $precio, $mp4, $pos, $pj, $txt]);
            }
            $nid = $id ?: (int)$pdo->lastInsertId();
            if ($portadaDriveId !== '') { try { $pdo->prepare('UPDATE entregas SET portada_drive_id=? WHERE id=?')->execute([$portadaDriveId, $nid]); } catch (Throwable $x2) { error_log('[blens portada drive] ' . $x2->getMessage()); } }
            $publicacion = '';
            if ($publicar) {
                $resWeb = blens_publicar_entrega_web($pdo, $nid, [
                    'cliente_id' => $c, 'proyecto_id' => $webPj, 'titulo' => $t, 'descripcion' => $d,
                    'categoria' => $webCat, 'mostrar_cliente' => $webCli, 'visible' => $webVisible,
                    'formato' => $webFormato,
                ]);
                $publicacion = ' Publicada en la web' . ($resWeb['nuevo'] ? ' con un proyecto nuevo' : '') . '.';
            } elseif ($old && !empty($old['publicado_web'])) {
                blens_despublicar_entrega_web($pdo, $nid);
                $publicacion = ' Publicación web desactivada.';
            }
            $crearTrabajo = isset($_POST['crear_trabajo']);
            $ql = $pdo->prepare('SELECT 1 FROM trabajos WHERE entrega_id=? LIMIT 1'); $ql->execute([$nid]); $tieneTrabajo = (bool)$ql->fetchColumn();
            if ($crearTrabajo || $tieneTrabajo) registrar_trabajo_entrega($pdo, $c, $nid, $t, $tipoEn, $precio, $_POST);
            $_SESSION['flash'] = 'Entrega guardada.' . $publicacion . ($crearTrabajo || $tieneTrabajo ? ' Cobro sincronizado.' : ''); header("Location: clientes.php?c=$c" . ($id ? '' : "&avisar=$nid")); exit;
        }
        if ($a === 'importar_carpeta') {
            if (!$c) throw new RuntimeException('Elegí un cliente para importar las entregas.');
            $fid = drive_folder_id((string)($_POST['carpeta'] ?? ''));
            if (!$fid) throw new RuntimeException('Pegá un link válido de carpeta de Google Drive (drive.google.com/drive/folders/…).');
            $vids = drive_folder_videos($fid);
            if (!$vids) throw new RuntimeException('No encontré videos en esa carpeta. Revisá que esté compartida como «cualquier persona con el enlace» y que tenga archivos MP4, MOV, MKV o WebM.');
            if (!is_dir(COLA)) @mkdir(COLA, 0750, true);
            $ins = $pdo->prepare("INSERT INTO entregas (cliente_id,tipo,titulo,descripcion,link_hd,link_4k,preview,poster,proyecto_id) VALUES (?,'video',?,?,?,?,NULL,NULL,NULL)");
            $n = 0;
            foreach ($vids as $vid => $name) {
                $titulo = trim(pathinfo($name, PATHINFO_FILENAME)); if ($titulo === '') $titulo = $name;
                $titulo = mb_substr($titulo, 0, 120);
                $ins->execute([$c, $titulo, '', 'https://drive.google.com/file/d/' . $vid . '/view', '']);
                $nid = (int)$pdo->lastInsertId();
                if (isset($_POST['crear_trabajo'])) registrar_trabajo_entrega($pdo, $c, $nid, $titulo, 'video', null, $_POST);
                @file_put_contents(COLA . '/drive_' . $vid . '.name', $titulo);
                $n++;
            }
            $_SESSION['flash'] = 'Se importaron ' . $n . ' videos a las entregas.' . (isset($_POST['crear_trabajo']) ? ' Trabajos registrados para cobro.' : '');
            header("Location: clientes.php?c=$c"); exit;
        }
        if ($a === 'del_entrega') {
            $s = $pdo->prepare('SELECT preview,poster,archivo_txt FROM entregas WHERE id=? AND cliente_id=?'); $s->execute([(int)($_POST['id'] ?? 0), $c]);
            if ($r = $s->fetch()) { blens_borrar_media_archivo($pdo, $r['preview']); blens_borrar_media_archivo($pdo, $r['poster']); txt_borrar((string)($r['archivo_txt'] ?? '')); $pdo->prepare('DELETE FROM entregas WHERE id=? AND cliente_id=?')->execute([(int)$_POST['id'], $c]); }
            $_SESSION['flash'] = 'Entrega eliminada.'; header("Location: clientes.php?c=$c"); exit;
        }
    } catch (Throwable $x) {
        if ($x instanceof PDOException) { error_log('[blens clientes] ' . $x->getMessage()); $msg = $x->getCode() === '23000' ? 'Ese usuario ya existe.' : 'Error de base de datos.'; }
        else $msg = $x->getMessage();
    }
}
if (isset($_GET['txt'])) {
    $tid = (int)$_GET['txt']; $tc = (int)($_GET['c'] ?? 0);
    $q = $pdo->prepare('SELECT titulo,archivo_txt FROM entregas WHERE id=? AND cliente_id=?'); $q->execute([$tid, $tc]); $tr = $q->fetch();
    if ($tr && !empty($tr['archivo_txt'])) {
        $abs = BLENS_ENTREGAS_DIR . '/' . basename((string)$tr['archivo_txt']);
        if (is_file($abs) && strtolower(pathinfo($abs, PATHINFO_EXTENSION)) === 'txt') {
            $orig = trim((string)@file_get_contents($abs . '.name')) ?: (blens_slug((string)$tr['titulo']) . '.txt');
            session_write_close(); blens_stream_archivo($abs, 'text/plain; charset=utf-8', $orig); exit;
        }
    }
    http_response_code(404); exit;
}
$vc = isset($_GET['c']) ? (int)$_GET['c'] : null; $ve = isset($_GET['e']) ? (int)$_GET['e'] : null; $T = $e($_SESSION['t']);
$ft = (string)($_GET['ft'] ?? 'todos'); if (!in_array($ft, ['todos', 'video', 'fotos'], true)) $ft = 'todos';
$list = $cli = $ent = null; $ents = []; $entsList = [];
if ($vc === null) { $list = $pdo->query('SELECT c.*, (SELECT COUNT(*) FROM entregas x WHERE x.cliente_id = c.id) AS n FROM clientes c ORDER BY c.nombre')->fetchAll(); }
else {
    $cli = ['id' => 0, 'nombre' => '', 'empresa' => '', 'usuario' => '', 'telefono' => '', 'activo' => 1, 'logo' => null, 'logo_web' => 1, 'tarifa_video' => null, 'tarifa_foto' => null, 'abono_mensual' => null, 'portal_visitas' => 0, 'portal_ultima_visita' => null];
    if ($vc) { $s = $pdo->prepare('SELECT * FROM clientes WHERE id=?'); $s->execute([$vc]); $cli = $s->fetch() ?: $cli; }
    if ($cli['id']) {
        $mpCli = modo_prueba($pdo);
        blens_sincronizar_abonos_mes($pdo, date('Y-m'));
        $sf = $pdo->prepare('SELECT * FROM trabajos WHERE cliente_id=? AND prueba=?'); $sf->execute([$cli['id'], $mpCli]); $trabajosCli = $sf->fetchAll();
        $cobCli = 0.0; $pendCli = 0.0; foreach ($trabajosCli as $tr) { $cobCli += fin_abonado($tr); $pendCli += fin_saldo($tr); }
        $fin = ['cob' => fin_num($cobCli), 'pend' => fin_num($pendCli)];
        $abMes = date('Y-m'); $abonoMes = null;
        foreach ($trabajosCli as $tr) if ((string)$tr['tipo'] === 'abono' && substr((string)$tr['fecha'], 0, 7) === $abMes) { $abonoMes = $tr; break; }
        $sr = $pdo->prepare('SELECT COUNT(*) FROM recibos WHERE cliente_id=? AND prueba=?'); $sr->execute([$cli['id'], $mpCli]); $nRec = (int)$sr->fetchColumn();
        $nomCli = trim((string)$cli['nombre']); $empCli = trim((string)$cli['empresa']);
        $sp = $pdo->prepare("SELECT DISTINCT p.* FROM presupuestos p LEFT JOIN trabajos t ON t.id=p.trabajo_id WHERE p.cliente_nombre=? OR (p.empresa<>'' AND p.empresa=?) OR t.cliente_id=? ORDER BY p.creado_en DESC LIMIT 5");
        $sp->execute([$nomCli, $empCli, $cli['id']]); $presus = $sp->fetchAll();
        $s = $pdo->prepare('SELECT * FROM entregas WHERE cliente_id=? ORDER BY id DESC'); $s->execute([$cli['id']]); $ents = $s->fetchAll();
        $entsList = $ft === 'todos' ? $ents : array_values(array_filter($ents, fn($r) => $tipoDe($r) === $ft));
        if ($ve !== null) { $ent = ['id' => 0, 'tipo' => 'video', 'titulo' => '', 'descripcion' => '', 'link_hd' => '', 'link_4k' => '', 'precio' => null, 'preview' => '', 'poster' => '', 'proyecto_id' => null, 'publicado_web' => 0, 'categoria' => 'reels'];
            foreach ($ents as $r) if ((int)$r['id'] === $ve) $ent = $r; }
    }
}
$formCliente = function (bool $conBorrar = false) use ($e, $cli, $T): string {
    ob_start(); ?>
<form class="f cli-form" method="post" enctype="multipart/form-data"><input type="hidden" name="a" value="cliente"><input type="hidden" name="t" value="<?= $T ?>"><input type="hidden" name="cid" value="<?= (int)$cli['id'] ?>">
<label><span class="lbl">Empresa <span class="opt">(opcional)</span></span><input name="empresa" value="<?= $e($cli['empresa'] ?? '') ?>" maxlength="100"></label>
<label><span class="lbl">Persona de contacto <span class="req">* obligatorio</span></span><input name="nombre" value="<?= $e($cli['nombre']) ?>" maxlength="80" required></label>
<label><span class="lbl">Usuario para entrar <span class="req">* obligatorio</span></span><input name="usuario" value="<?= $e($cli['usuario']) ?>" maxlength="60" autocapitalize="none" required></label>
<label><span class="lbl">WhatsApp de esa persona <span class="opt">(opcional)</span></span><input name="telefono" value="<?= $e($cli['telefono']) ?>" maxlength="30"></label>
<label><span class="lbl">Clave <span class="opt">(opcional)</span> <?= $cli['id'] ? '(vacío = no cambiar)' : '(vacío = se genera una clave temporal fácil de dictar)' ?></span><input name="clave" type="text" autocomplete="off" placeholder="mínimo 6 caracteres"></label>
<label><span class="lbl">Tarifa por video ($) <span class="opt">(opcional)</span></span><input name="tarifa_video" inputmode="numeric" value="<?= $e($cli['tarifa_video'] ?? '') ?>"></label>
<label><span class="lbl">Tarifa por foto ($) <span class="opt">(opcional)</span></span><input name="tarifa_foto" inputmode="numeric" value="<?= $e($cli['tarifa_foto'] ?? '') ?>"></label>
<label><span class="lbl">Abono mensual ($) <span class="opt">(opcional)</span></span><input name="abono_mensual" inputmode="numeric" value="<?= $e($cli['abono_mensual'] ?? '') ?>" placeholder="Cuota fija mensual"></label>
<label class="full"><span class="lbl">Logo del cliente <span class="opt">(opcional)</span> (PNG, JPG o WebP; mejor con fondo transparente)</span><input type="file" name="logo" accept="image/png,image/jpeg,image/webp"></label>
<?php if (!empty($cli['logo'])): ?><div class="full"><img class="clogo" loading="lazy" width="180" height="80" src="../media/logos/<?= $e($cli['logo']) ?>" alt=""><label class="chk"><input type="checkbox" name="quitar_logo">Quitar el logo actual <span class="opt">(opcional)</span></label></div><?php endif; ?>
<label class="chk full"><input type="checkbox" name="logo_web" <?= !empty($cli['logo_web']) ? 'checked' : '' ?>>Mostrar el logo en la página principal <span class="opt">(opcional)</span></label>
<label class="chk full"><input type="checkbox" name="activo" <?= $cli['activo'] ? 'checked' : '' ?>>Puede entrar al portal <span class="opt">(opcional)</span></label>
<div class="row full"><button>Guardar cliente</button><a class="btn g" href="clientes.php">Volver</a></div></form>
<?php if ($conBorrar): ?>
<details class="del-cli"><summary>Eliminar cliente</summary>
<form method="post" class="row"><input type="hidden" name="a" value="del_cliente"><input type="hidden" name="t" value="<?= $T ?>"><input type="hidden" name="cid" value="<?= (int)$cli['id'] ?>"><label class="chk"><input type="checkbox" required>Confirmo: se borran el cliente y todas sus entregas <span class="req">* obligatorio</span></label><button class="r">Eliminar</button></form>
</details>
<?php endif; ?>
<?php return ob_get_clean();
};
?><!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="robots" content="noindex"><title>Clientes | blens.ar</title><link rel="icon" href="../assets/favicon.svg" type="image/svg+xml"><link rel="manifest" href="manifest.webmanifest"><link rel="apple-touch-icon" href="icons/apple-touch-icon.png"><meta name="theme-color" content="#0b0b0b"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-status-bar-style" content="black-translucent"><link rel="stylesheet" href="admin.css?v=38"></head><body>
<svg class="sprite" aria-hidden="true"><symbol id="mark" viewBox="0 0 130 130"><polygon points="0,0 70,0 100,30 100,100 0,100" fill="#F5F1EA"/><polygon points="60,45 125,45 125,125 45,125 45,60" fill="#F5F1EA"/><polygon points="60,45 100,45 100,64 86,72 100,80 100,100 45,100 45,60" fill="#FF5A1F"/></symbol></svg>
<?php require __DIR__ . '/nav.php'; ?>
<?php if (isset($_GET['avisar']) && $cli && $cli['telefono']) { $s2 = $pdo->prepare('SELECT titulo FROM entregas WHERE id=? AND cliente_id=?'); $s2->execute([(int)$_GET['avisar'], $cli['id']]); if ($t2 = $s2->fetchColumn()) { $w = wa_url($cli['telefono'], 'Hola ' . explode(' ', trim($cli['nombre']))[0] . ', ya tenés una nueva entrega disponible en tu portal: «' . $t2 . '». Ingresá acá: ' . (blens_cfg()['sitio'] ?? 'https://blens.ar') . '/portal/'); if ($w) echo '<p class="ok">¿Avisamos al cliente? <a class="btn" href="' . $e($w) . '" target="_blank" rel="noopener">Enviar aviso por WhatsApp</a></p>'; } } ?>
<?php if ($msg) echo '<p class="' . (str_contains($msg, 'guardad') || str_contains($msg, 'eliminad') ? 'ok' : 'err') . '">' . $e($msg) . '</p>'; ?>
<?php if ($acc): $sitio = rtrim((string)(blens_cfg()['sitio'] ?? 'https://blens.ar'), '/'); $pn = explode(' ', trim($acc['n']))[0];
$txt = "Hola $pn! Te dejo tu acceso al portal de blens.ar, donde vas a ver y descargar tus entregas:\n\nPortal: $sitio/portal/\nUsuario: {$acc['u']}\nClave inicial: {$acc['k']}\n\nLa clave inicial vale 7 días: al entrar te pide que elijas la tuya. Cualquier duda, escribinos.";
$wl = $acc['tel'] ? wa_url($acc['tel'], $txt) : null; ?>
<div class="acceso" id="acceso" data-n="<?= $e($pn) ?>" data-u="<?= $e($acc['u']) ?>" data-k="<?= $e($acc['k']) ?>" data-url="<?= $e($sitio . '/portal/') ?>">
<div class="acc-card"><div class="acc-h"><svg class="mark"><use href="#mark"/></svg><b>Tu acceso al portal</b></div>
<dl><dt>Portal</dt><dd><?= $e($sitio) ?>/portal/</dd><dt>Usuario</dt><dd><?= $e($acc['u']) ?></dd><dt>Clave inicial</dt><dd class="k"><?= $e($acc['k']) ?></dd></dl>
<p class="mut">Vale 7 días. Al entrar, elige su propia clave.</p></div>
<div class="acc-btns"><button type="button" data-wa-img data-img="tarjeta" data-wa="<?= $e($wl ?? '') ?>" data-txt="<?= $e($txt) ?>" data-nombre="acceso-<?= $e($acc['u']) ?>">Enviar por WhatsApp con imagen</button><button type="button" class="g" data-copiar="<?= $e($txt) ?>">Copiar mensaje</button><button type="button" class="g" data-tarjeta>Descargar imagen</button></div>
<p class="mut">Esta clave se muestra una sola vez. Si la perdés, generás otra con «Nueva clave inicial».</p></div>
<?php endif; ?>
<?php if ($list !== null): ?>
<h1>Clientes</h1><a class="btn" href="?c=0">Agregar cliente</a>
<table class="cards"><tr><th>Empresa / contacto</th><th>Usuario</th><th>Entregas</th><th>Portal</th><th></th></tr>
<?php foreach ($list as $r): ?><tr class="<?= $r['activo'] ? '' : 'off' ?>"><td data-label="Cliente"><?= !empty($r['logo']) ? '<img class="clogo" loading="lazy" width="180" height="80" src="../media/logos/' . $e($r['logo']) . '" alt="">' : '' ?><?= $e($r['empresa'] ?: $r['nombre']) ?><br><span class="mut"><?= $e($r['empresa'] ? $r['nombre'] : '') ?></span></td><td class="mut" data-label="Usuario"><?= $e($r['usuario']) ?></td><td data-label="Entregas"><?= (int)$r['n'] ?></td><td class="mut" data-label="Portal"><?= $e(portal_info($r)) ?></td><td data-label=""><a class="btn g" href="?c=<?= (int)$r['id'] ?>">Abrir</a></td></tr><?php endforeach; if (!$list) echo '<tr><td colspan="5" class="mut">Todavía no hay clientes.</td></tr>'; ?></table>

<?php elseif ($ent !== null): ?>
<?php
$tipoActual = $tipoDe($ent);
$tarifaVideo = (int)($cli['tarifa_video'] ?? 0); $tarifaFoto = (int)($cli['tarifa_foto'] ?? 0);
$precioAuto = $tipoActual === 'fotos' ? $tarifaFoto : $tarifaVideo;
$precioActual = isset($ent['precio']) && $ent['precio'] !== null ? (float)$ent['precio'] : (float)$precioAuto;
?>
<h1><?= $e($cli['nombre']) ?> · <?= $ent['id'] ? 'Editar entrega' : 'Nueva entrega' ?></h1>
<form class="f ent-form" method="post" enctype="multipart/form-data"><input type="hidden" name="a" value="entrega"><input type="hidden" name="nonce" value="<?= bin2hex(random_bytes(8)) ?>"><input type="hidden" name="t" value="<?= $T ?>"><input type="hidden" name="cid" value="<?= (int)$cli['id'] ?>"><input type="hidden" name="id" value="<?= (int)$ent['id'] ?>">
<label class="full"><span class="lbl">Tipo de entrega</span><select name="tipo_entrega"><option value="video"<?= $tipoActual === 'video' ? ' selected' : '' ?>>Video</option><option value="fotos"<?= $tipoActual === 'fotos' ? ' selected' : '' ?>>Fotos (Pack de fotos)</option></select></label>
<label class="full"><span class="lbl">Título <span class="opt">(opcional - lo completa la IA en videos o toma el nombre del archivo)</span></span><input name="titulo" value="<?= $e($ent['titulo']) ?>" maxlength="120"></label>
<label class="full"><span class="lbl">Descripción / copy para redes <span class="opt">(opcional)</span> (se respetan saltos de línea y emojis)</span><textarea name="descripcion" rows="9" maxlength="4000"><?= $e($ent['descripcion']) ?></textarea></label>
<label class="full"><span class="lbl">Precio / monto ($) <span class="opt">(se guarda en la entrega y en Cobros)</span></span><input name="precio" inputmode="numeric" value="<?= $e($precioActual ? (string)(int)$precioActual : '') ?>" data-precio-entrega data-tarifa-video="<?= $tarifaVideo ?>" data-tarifa-foto="<?= $tarifaFoto ?>" data-auto="<?= $precioAuto ?>" placeholder="Monto a cobrar"></label>
<?php if (trim((string)$ent['descripcion']) !== ''): ?><div class="full"><button type="button" class="g" data-copiar="<?= $e(trim((string)$ent['titulo']) . "\n\n" . trim((string)$ent['descripcion'])) ?>">Copiar título y copy para redes</button></div><?php endif; ?>
<label class="full f-link"><span class="lbl l-video">Link de Google Drive <span class="req">* obligatorio si no vinculás un proyecto</span> (público, en la mejor calidad)</span><span class="lbl l-fotos">Link de la carpeta o archivo de Google Drive <span class="req">* obligatorio</span> (público, con permisos de descarga)</span><input name="link_hd" value="<?= $e($ent['link_hd']) ?>" placeholder="https://drive.google.com/..."></label>
<p class="mut full only-fotos">Pegá el link de la carpeta o de un archivo del pack. El cliente verá una tarjeta de galería y descargará las fotos directo desde Drive. No se sube nada al servidor ni se procesa video.</p>
<?php $ps = $pdo->prepare("SELECT id,titulo,cliente FROM proyectos WHERE categoria <> 'showreel' AND (cliente_id = ? OR cliente_id IS NULL) ORDER BY id DESC"); $ps->execute([(int)$cli['id']]); ?>
<label class="full only-video"><span class="lbl">Proyecto de la web relacionado <span class="opt">(opcional)</span> (si no subís un video de vista previa, se usa el de ese proyecto; además evita que aparezca duplicado en Cobros)</span><select name="proyecto_id"><option value="0">— Ninguno —</option><?php foreach ($ps as $x): ?><option value="<?= (int)$x['id'] ?>"<?= (int)($ent['proyecto_id'] ?? 0) === (int)$x['id'] ? ' selected' : '' ?>><?= $e($x['titulo'] . ($x['cliente'] ? ' · ' . $x['cliente'] : '')) ?></option><?php endforeach; ?></select></label>
<?php
$webCats = ['reels' => 'Reels', 'cobertura' => 'Cobertura', 'estrategia' => 'Estrategia'];
$webCatAct = in_array((string)($ent['categoria'] ?? ''), array_keys($webCats), true) ? (string)$ent['categoria'] : 'reels';
$webVisibleAct = 1; $webCliAct = 1; $webFormatoAct = '9:16';
if (!empty($ent['proyecto_id'])) { $qw = $pdo->prepare('SELECT visible,mostrar_cliente,formato FROM proyectos WHERE id=?'); $qw->execute([(int)$ent['proyecto_id']]); if ($rw = $qw->fetch()) { $webVisibleAct = (int)$rw['visible']; $webCliAct = (int)$rw['mostrar_cliente']; $webFormatoAct = blens_formato((string)$rw['formato']); } }
if ($webFormatoAct === '9:16' && !empty($ent['preview'])) {
    $detectado = blens_video_formato(PRIV . '/' . basename((string)$ent['preview']));
    if ($detectado !== '') $webFormatoAct = $detectado;
}
$ps->execute([(int)$cli['id']]);
?>
<label class="full chk"><input type="checkbox" name="publicar_web"<?= !empty($ent['publicado_web']) ? ' checked' : '' ?>> Publicar esta entrega en la web y vincularla a un proyecto público</label>
<label class="full"><span class="lbl">Proyecto público <span class="opt">(opcional)</span> (si lo dejás vacío, se crea uno nuevo con esta entrega)</span><select name="web_proyecto_id"><option value="0">— Crear proyecto nuevo —</option><?php foreach ($ps as $x): ?><option value="<?= (int)$x['id'] ?>"<?= (int)($ent['proyecto_id'] ?? 0) === (int)$x['id'] ? ' selected' : '' ?>><?= $e($x['titulo'] . ($x['cliente'] ? ' · ' . $x['cliente'] : '')) ?></option><?php endforeach; ?></select></label>
<div class="full fin-opts">
  <label><span class="lbl">Categoría en la web</span><select name="web_categoria"><?php foreach ($webCats as $k => $n): ?><option value="<?= $e($k) ?>"<?= $k === $webCatAct ? ' selected' : '' ?>><?= $e($n) ?></option><?php endforeach; ?></select></label>
  <label><span class="lbl">Formato en la web</span><select name="formato"><option value="9:16"<?= $webFormatoAct === '9:16' ? ' selected' : '' ?>>Vertical 9:16</option><option value="16:9"<?= $webFormatoAct === '16:9' ? ' selected' : '' ?>>Horizontal 16:9</option></select></label>
  <label class="chk"><input type="checkbox" name="web_visible"<?= $webVisibleAct ? ' checked' : '' ?>>Visible en la web</label>
  <label class="chk"><input type="checkbox" name="mostrar_cliente"<?= $webCliAct ? ' checked' : '' ?>>Mostrar el nombre del cliente en la web</label>
</div>
<label class="full only-video"><span class="lbl">Video para la vista previa <span class="opt">(opcional)</span> (si no subís nada, el portal muestra el video desde el link de Drive) <?= $ent['preview'] ? '· ya cargado; dejá vacío para mantenerlo' : '' ?></span><input type="file" name="mp4" accept="video/*"></label>
<p class="mut full only-video">Se convierte solo a 720p y solo lo ve este cliente al entrar con su usuario. Puede tardar unos minutos: no cierres la página.</p>
<label class="full only-video"><span class="lbl">Portada propia <span class="opt">(opcional)</span></span><input type="file" name="poster" accept="image/jpeg,image/png,image/webp"></label>
<label class="full only-video"><span class="lbl">Portada desde Google Drive <span class="opt">(opcional)</span> (si no subís archivo, se usa el video de Drive y también se publica en la web)</span><input name="portada_url" value="<?= $e(!empty($ent['portada_drive_id']) ? 'https://drive.google.com/file/d/' . $ent['portada_drive_id'] . '/view' : '') ?>" placeholder="https://drive.google.com/file/d/..."></label>
<div class="full fin-opts" data-crear-opts>
  <label><span class="lbl">Línea de negocio</span><select name="unidad_negocio"><?= fin_opts(FIN_UNIDADES, 'audiovisual') ?></select></label>
  <label><span class="lbl">Estado de pago</span><select name="estado_pago"><?= fin_opts(FIN_ESTADOS_PAGO, 'pendiente') ?></select></label>
  <label><span class="lbl">Medio de pago</span><select name="medio_pago"><option value="">—</option><?= fin_opts(array_combine(array_keys(FIN_MEDIOS_PAGO), array_keys(FIN_MEDIOS_PAGO)), '') ?></select></label>
  <label><span class="lbl">Seña cobrada <span class="opt">(si es parcial)</span></span><input name="monto_senia" inputmode="numeric" placeholder="0"></label>
</div>
<label class="full"><span class="lbl">Archivo de texto <span class="opt">(opcional, .txt hasta 1 MB)</span><?= !empty($ent['archivo_txt']) ? ' · ya cargado; subí otro para reemplazarlo' : '' ?></span><input type="file" name="archivo_txt" accept=".txt,text/plain"></label>
<label class="full chk"><input type="checkbox" name="crear_trabajo" checked data-crear-trabajo> Registrar también como trabajo a cobrar <span class="opt">(usa la tarifa del cliente y lo vincula a esta entrega)</span></label>
<div class="row full"><button>Guardar</button><a class="btn g" href="?c=<?= (int)$cli['id'] ?>">Cancelar</a></div></form>
<?php if ($ent['id']): ?><h2>Eliminar entrega</h2><form method="post" class="row"><input type="hidden" name="a" value="del_entrega"><input type="hidden" name="t" value="<?= $T ?>"><input type="hidden" name="cid" value="<?= (int)$cli['id'] ?>"><input type="hidden" name="id" value="<?= (int)$ent['id'] ?>"><label class="chk"><input type="checkbox" required>Confirmo que quiero eliminarla <span class="req">* obligatorio</span></label><button class="r">Eliminar</button></form><?php endif; ?>

<?php else: ?>
<h1 class="cli-title"><?= $cli['id'] ? $e(($cli['empresa'] ? $cli['empresa'] . ' · ' : '') . $cli['nombre']) : 'Nuevo cliente' ?></h1>
<?php if ($cli['id']):
$waTpl = wa_plantillas($pdo);
$waNombre = explode(' ', trim((string)$cli['nombre']))[0] ?: 'hola';
$waDatos = ['{nombre}' => $waNombre, '{empresa}' => (string)($cli['empresa'] ?? ''), '{usuario}' => (string)($cli['usuario'] ?? ''), '{link_portal}' => wa_link_portal(), '{monto}' => peso((float)($fin['pend'] ?? 0))];
$waLinks = [
    'entrega' => wa_link((string)($cli['telefono'] ?? ''), $waTpl['entrega'], $waDatos),
    'cobro' => wa_link((string)($cli['telefono'] ?? ''), $waTpl['cobro'], $waDatos),
    'libre' => wa_link((string)($cli['telefono'] ?? ''), 'Hola {nombre},', $waDatos),
];
?>
<nav class="tabs" id="cli-tabs" role="tablist" aria-label="Ficha del cliente">
  <a class="tab on" href="#tab-resumen" role="tab" aria-selected="true" aria-controls="tab-resumen">Resumen y Entregas</a>
  <a class="tab" href="#tab-datos" role="tab" aria-selected="false" aria-controls="tab-datos">Datos y Tarifas</a>
  <a class="tab" href="#tab-historial" role="tab" aria-selected="false" aria-controls="tab-historial">Historial</a>
</nav>
<section class="tab-panel" id="tab-resumen" role="tabpanel">
  <div class="c360 resumen-grid">
    <section class="c360-card">
      <div class="c360-stats">
        <div><span>Cobrado</span><b><?= $e(peso((float)$fin['cob'])) ?></b></div>
        <div><span>Pendiente</span><b class="<?= (float)$fin['pend'] > 0 ? 'warn' : '' ?>"><?= $e(peso((float)$fin['pend'])) ?></b></div>
        <div><span>Recibos</span><b><?= $nRec ?></b></div>
      </div>
      <form method="post" action="cobros.php" class="f cli-abono"><input type="hidden" name="a" value="abono_set"><input type="hidden" name="t" value="<?= $T ?>"><input type="hidden" name="cid" value="<?= (int)$cli['id'] ?>"><input type="hidden" name="abono_mes" value="<?= $e($abMes) ?>"><label><span class="lbl">Abono mensual ($) <span class="opt">(cuota automática)</span></span><input name="abono_mensual" inputmode="numeric" value="<?= $e((string)(int)($cli['abono_mensual'] ?? 0)) ?>" placeholder="0"></label><div class="row"><button class="g">Guardar abono</button></div></form>
      <p class="mut">Cuota de <?= $e($abMes) ?>: <span class="badge <?= $abonoMes && (string)$abonoMes['estado'] === 'cobrado' ? 'ok' : 'pend' ?>"><?= $abonoMes ? $e(fin_estado_txt($abonoMes)) : 'Sin cuota generada' ?></span> · Modo prueba <?= $mpCli ? 'activo' : 'desactivado' ?> · Último acceso: <?= !empty($cli['portal_ultima_visita']) ? $e(date('d/m/Y H:i', strtotime((string)$cli['portal_ultima_visita']))) : 'Nunca ingresó' ?></p>
    </section>
    <section class="c360-card">
      <div class="c360-actions">
        <?php if (!empty($cli['telefono']) && $waLinks['entrega']): ?>
        <div class="wa-quick" data-wa-quick data-tel="<?= $e((string)$cli['telefono']) ?>" data-wa-msg-entrega="<?= $e(wa_render($waTpl['entrega'], $waDatos)) ?>" data-wa-msg-cobro="<?= $e(wa_render($waTpl['cobro'], $waDatos)) ?>" data-wa-msg-libre="<?= $e(wa_render('Hola {nombre},', $waDatos)) ?>">
          <select class="wa-q-sel" data-wa-q-mode aria-label="Elegir mensaje de WhatsApp"><option value="entrega">Avisar entrega lista</option><option value="cobro">Recordatorio de saldo</option><option value="libre">Chat libre</option></select>
          <a class="btn" href="<?= $e($waLinks['entrega']) ?>" target="_blank" rel="noopener" data-wa-q-link>WhatsApp</a>
        </div>
        <?php else: ?><span class="mut">Sin teléfono cargado</span><?php endif; ?>
        <form method="post"><input type="hidden" name="a" value="ver_como"><input type="hidden" name="t" value="<?= $T ?>"><input type="hidden" name="cid" value="<?= (int)$cli['id'] ?>"><button class="g">Ver portal</button></form>
        <a class="btn g" href="cobros.php?cliente=<?= (int)$cli['id'] ?>">Cobros</a>
        <form method="post"><input type="hidden" name="a" value="nueva_clave"><input type="hidden" name="t" value="<?= $T ?>"><input type="hidden" name="cid" value="<?= (int)$cli['id'] ?>"><button class="g">Regenerar clave</button></form>
      </div>
    </section>
  </div>
  <div class="lh2 ent-head">
    <h2>Entregas</h2>
    <div class="row">
      <button type="button" class="g" data-importar="#impe">Importar carpeta de Drive</button>
      <a class="btn" href="?c=<?= (int)$cli['id'] ?>&e=0">+ Nueva entrega</a>
    </div>
  </div>
  <dialog id="impe" class="imp">
  <form method="post" class="f">
  <input type="hidden" name="a" value="importar_carpeta"><input type="hidden" name="t" value="<?= $T ?>"><input type="hidden" name="cid" value="<?= (int)$cli['id'] ?>">
  <h2 class="full">Importar carpeta de Google Drive</h2>
  <p class="mut full">Pegá el link de una carpeta pública. Se crea una entrega por cada video encontrado, con el nombre del archivo como título y su link individual. No se sube ningún archivo al servidor.</p>
  <label class="full"><span class="lbl">Link de la carpeta <span class="req">* obligatorio</span></span><input name="carpeta" type="url" required placeholder="https://drive.google.com/drive/folders/…"></label>
  <div class="full fin-opts" data-crear-opts>
    <label><span class="lbl">Línea de negocio</span><select name="unidad_negocio"><?= fin_opts(FIN_UNIDADES, 'audiovisual') ?></select></label>
    <label><span class="lbl">Estado de pago</span><select name="estado_pago"><?= fin_opts(FIN_ESTADOS_PAGO, 'pendiente') ?></select></label>
    <label><span class="lbl">Medio de pago</span><select name="medio_pago"><option value="">—</option><?= fin_opts(array_combine(array_keys(FIN_MEDIOS_PAGO), array_keys(FIN_MEDIOS_PAGO)), '') ?></select></label>
    <label><span class="lbl">Seña cobrada <span class="opt">(si es parcial)</span></span><input name="monto_senia" inputmode="numeric" placeholder="0"></label>
  </div>
  <label class="full chk"><input type="checkbox" name="crear_trabajo" checked data-crear-trabajo> Registrar también como trabajo a cobrar <span class="opt">(uno por cada video importado)</span></label>
  <div class="row full"><button>Importar videos</button><button type="button" class="g" data-cerrar>Cancelar</button></div>
  </form>
  </dialog>
  <?php $nVidEnt = count(array_filter($ents, fn($r) => $tipoDe($r) === 'video')); $nFotEnt = count($ents) - $nVidEnt; ?>
  <div class="lf-filtros"><a class="lf-pill<?= $ft === 'todos' ? ' on' : '' ?>" href="?c=<?= (int)$cli['id'] ?>&ft=todos#tab-resumen">Todos <b><?= count($ents) ?></b></a><a class="lf-pill<?= $ft === 'video' ? ' on' : '' ?>" href="?c=<?= (int)$cli['id'] ?>&ft=video#tab-resumen">Videos <b><?= $nVidEnt ?></b></a><a class="lf-pill<?= $ft === 'fotos' ? ' on' : '' ?>" href="?c=<?= (int)$cli['id'] ?>&ft=fotos#tab-resumen">Fotos <b><?= $nFotEnt ?></b></a></div>
  <table class="cards ent-table"><tr><th>Tipo</th><th>Título</th><th>Fecha</th><th>TXT</th><th>Acciones</th></tr>
  <?php foreach ($entsList as $r): $ver = max(1, (int)($r['version_num'] ?? 1)); $txtEnt = 'Hola ' . $waNombre . ', te comparto la entrega «' . trim((string)$r['titulo']) . '» (v' . $ver . ') en tu portal de blens.ar: ' . wa_link_portal(); ?>
  <tr><td data-label="Tipo"><span class="b tipo-<?= $tipoDe($r) ?>"><?= $tipoDe($r) === 'fotos' ? 'FOTOS' : 'VIDEO' ?></span></td><td data-label="Título"><?= $e($r['titulo']) ?> <span class="ent-ver">v<?= $ver ?></span><?php if (!empty($r['publicado_web'])): ?><span class="badge ok">Web</span><?php endif; ?></td><td class="mut" data-label="Fecha"><?= $e(substr((string)$r['creado'], 0, 10)) ?></td>
  <td data-label="TXT"><?= !empty($r['archivo_txt']) ? '<a class="badge ok" href="?c=' . (int)$cli['id'] . '&amp;txt=' . (int)$r['id'] . '">Descargar</a>' : '<span class="mut">—</span>' ?></td>
    <td data-label="Acciones"><div class="ent-actions"><button type="button" class="g" data-copiar="<?= $e($txtEnt) ?>">Copiar mensaje WhatsApp</button><a class="btn g" href="?c=<?= (int)$cli['id'] ?>&e=<?= (int)$r['id'] ?>">Editar</a>
<form method="post" class="del-f"><input type="hidden" name="a" value="del_entrega"><input type="hidden" name="t" value="<?= $T ?>"><input type="hidden" name="cid" value="<?= (int)$cli['id'] ?>"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="r" data-confirm="¿Borrar esta entrega?">Borrar</button></form></div></td></tr>
  <?php endforeach; if (!$entsList) echo '<tr><td colspan="5" class="mut">Sin entregas todavía.</td></tr>'; ?></table>
</section>
<section class="tab-panel" id="tab-datos" role="tabpanel" hidden>
  <?= $formCliente(true) ?>
</section>
<section class="tab-panel" id="tab-historial" role="tabpanel" hidden>
  <div class="c360 hist-grid">
    <section class="c360-card">
      <h2>Presupuestos vinculados</h2>
      <div class="c360-list">
      <?php foreach ($presus as $r): ?><div class="c360-item"><span><a href="presupuesto_ver.php?id=<?= (int)$r['id'] ?>"><b><?= $e($r['numero'] ?: ('Presupuesto #' . (int)$r['id'])) ?></b></a><br><span class="mut"><?= $e(substr((string)$r['creado_en'], 0, 10)) ?></span></span><b><?= $e(peso((float)$r['total'])) ?></b></div><?php endforeach; if (!$presus) echo '<p class="mut">Sin presupuestos vinculados.</p>'; ?>
      </div>
    </section>
  </div>
</section>
<?php else: ?>
<?= $formCliente(false) ?>
<?php endif; ?>
<?php endif; ?><script src="admin.js?v=37"></script></body></html>
