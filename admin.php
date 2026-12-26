<?php
/**
 * API lado ADMIN: la usa el programa de escritorio (Gestor de Productos).
 * Requiere el header X-Admin-Key en cada pedido.
 */
require __DIR__ . '/config.php';
cors();
require_admin();

$accion = $_GET['accion'] ?? '';
$mysqli = db();

/** Re-vincula fotos que estan en /fotos pero se perdieron del producto
 * (busca fotos/<sku-en-minusculas-con-guiones>.<ext> para cada producto sin
 * imagen). Devuelve [recuperadas, sin_foto, archivos]. */
function recuperar_imagenes(mysqli $mysqli): array {
    $archivos = [];
    foreach (glob(__DIR__ . '/fotos/*') ?: [] as $f) {
        if (!is_file($f)) continue;
        $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) continue;
        $archivos[strtolower(pathinfo($f, PATHINFO_FILENAME))] = basename($f);
    }
    $base = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'catalogofogon.com') . '/fotos/';
    $res = $mysqli->query("SELECT id, sku FROM productos WHERE imagen_url IS NULL OR imagen_url = ''");
    $upd = $mysqli->prepare("UPDATE productos SET imagen_url=? WHERE id=?");
    $recuperadas = 0;
    $sinFoto = 0;
    while ($p = $res->fetch_assoc()) {
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($p['sku'])), '-');
        if ($slug === '') $slug = 'producto';
        if (isset($archivos[$slug])) {
            $url = $base . rawurlencode($archivos[$slug]) . '?v=' . time();
            $id = (int)$p['id'];
            $upd->bind_param('si', $url, $id);
            $upd->execute();
            $recuperadas++;
        } else {
            $sinFoto++;
        }
    }
    return [$recuperadas, $sinFoto, count($archivos)];
}

switch ($accion) {

    // ------------------------------------------------------------------
    // Sincroniza TODA la lista de productos que administra el programa.
    // Body: { "productos": [ {sku, nombre, ...}, ... ] }
    // Hace upsert por sku y desactiva (activo=0) los que ya no vienen.
    // ------------------------------------------------------------------
    case 'productos_sync':
        $body = body_json();
        $productos = $body['productos'] ?? [];
        if (!is_array($productos)) json_error('Formato invalido: se esperaba "productos".');

        $mysqli->begin_transaction();
        try {
            $stmt = $mysqli->prepare(
                "INSERT INTO productos
                    (sku, nombre, descripcion, rubro, subrubro, laboratorio, imagen_url,
                     precio_mostrador, precio_mostrador_descuento,
                     precio_comercio, precio_comercio_descuento,
                     precio_ganaderos, precio_ganaderos_descuento,
                     stock_status, stock_actual, stock_minimo, stock_maximo, activo)
                 VALUES (?,?,?,?,?,?,?, ?,?, ?,?, ?,?, ?,?,?,?, 1)
                 ON DUPLICATE KEY UPDATE
                    nombre=VALUES(nombre), descripcion=VALUES(descripcion),
                    rubro=VALUES(rubro), subrubro=VALUES(subrubro), laboratorio=VALUES(laboratorio),
                    precio_mostrador=VALUES(precio_mostrador), precio_mostrador_descuento=VALUES(precio_mostrador_descuento),
                    precio_comercio=VALUES(precio_comercio), precio_comercio_descuento=VALUES(precio_comercio_descuento),
                    precio_ganaderos=VALUES(precio_ganaderos), precio_ganaderos_descuento=VALUES(precio_ganaderos_descuento),
                    stock_status=VALUES(stock_status),
                    stock_actual=VALUES(stock_actual), stock_minimo=VALUES(stock_minimo), stock_maximo=VALUES(stock_maximo),
                    activo=1"
            );

            $sku = $nombre = $descripcion = $rubro = $subrubro = $laboratorio = $imagenUrl = $stock = '';
            $pm = $pmd = $pc = $pcd = $pg = $pgd = 0.0;
            $stockActual = $stockMinimo = $stockMaximo = null;
            // 17 placeholders: sku,nombre,descripcion,rubro,subrubro,laboratorio,imagen_url (7x s),
            // precio_mostrador..precio_ganaderos_descuento (6x d), stock_status (1x s),
            // stock_actual, stock_minimo, stock_maximo (3x i)
            $stmt->bind_param(
                'sssssssdddddds' . 'iii',
                $sku, $nombre, $descripcion, $rubro, $subrubro, $laboratorio, $imagenUrl,
                $pm, $pmd, $pc, $pcd, $pg, $pgd, $stock,
                $stockActual, $stockMinimo, $stockMaximo
            );

            $skusVistos = [];
            foreach ($productos as $p) {
                $sku = trim((string)($p['sku'] ?? ''));
                if ($sku === '') continue;
                $skusVistos[] = $sku;

                $nombre = (string)($p['nombre'] ?? '');
                $descripcion = (string)($p['descripcion'] ?? '');
                $rubro = (string)($p['rubro'] ?? '');
                $subrubro = (string)($p['subrubro'] ?? '');
                $laboratorio = (string)($p['laboratorio'] ?? '');
                $imagenUrl = (string)($p['imagen_url'] ?? '');
                $pm = (float)($p['precio_mostrador'] ?? 0);
                $pmd = (isset($p['precio_mostrador_descuento']) && $p['precio_mostrador_descuento'] !== null && $p['precio_mostrador_descuento'] !== '')
                    ? (float)$p['precio_mostrador_descuento'] : null;
                $pc = (float)($p['precio_comercio'] ?? 0);
                $pcd = (isset($p['precio_comercio_descuento']) && $p['precio_comercio_descuento'] !== null && $p['precio_comercio_descuento'] !== '')
                    ? (float)$p['precio_comercio_descuento'] : null;
                $pg = (float)($p['precio_ganaderos'] ?? 0);
                $pgd = (isset($p['precio_ganaderos_descuento']) && $p['precio_ganaderos_descuento'] !== null && $p['precio_ganaderos_descuento'] !== '')
                    ? (float)$p['precio_ganaderos_descuento'] : null;
                $stock = (string)($p['stock_status'] ?? 'instock');
                $stockActual = ctype_digit((string)($p['stock_actual'] ?? '')) ? (int)$p['stock_actual'] : null;
                $stockMinimo = ctype_digit((string)($p['stock_minimo'] ?? '')) ? (int)$p['stock_minimo'] : null;
                $stockMaximo = ctype_digit((string)($p['stock_maximo'] ?? '')) ? (int)$p['stock_maximo'] : null;

                $stmt->execute();
                if (array_key_exists('precio_venta_plus', $p)) {
                    $vp = (float)($p['precio_venta_plus'] ?? 0);
                    $vpd = (isset($p['precio_venta_plus_descuento']) && $p['precio_venta_plus_descuento'] !== null && $p['precio_venta_plus_descuento'] !== '')
                        ? (float)$p['precio_venta_plus_descuento'] : null;
                    $stmtV = $mysqli->prepare("UPDATE productos SET precio_venta_plus=?, precio_venta_plus_descuento=? WHERE sku=?");
                    $stmtV->bind_param('dds', $vp, $vpd, $sku);
                    $stmtV->execute();
                }
                if (array_key_exists('max_por_pedido', $p)) {
                    $mp = ($p['max_por_pedido'] !== null && ctype_digit((string)$p['max_por_pedido'])) ? (int)$p['max_por_pedido'] : null;
                    $stmtM = $mysqli->prepare("UPDATE productos SET max_por_pedido=? WHERE sku=?");
                    $stmtM->bind_param('is', $mp, $sku);
                    $stmtM->execute();
                }
            }

            // Cualquier producto que ya estaba en la base y no vino en este sync
            // se marca inactivo (no se borra, para no romper pedidos anteriores).
            if (count($skusVistos) > 0) {
                $placeholders = implode(',', array_fill(0, count($skusVistos), '?'));
                $tipos = str_repeat('s', count($skusVistos));
                $stmtOff = $mysqli->prepare("UPDATE productos SET activo=0 WHERE sku NOT IN ($placeholders)");
                $stmtOff->bind_param($tipos, ...$skusVistos);
                $stmtOff->execute();
            } else {
                $mysqli->query("UPDATE productos SET activo=0");
            }

            $mysqli->commit();
        } catch (Throwable $e) {
            $mysqli->rollback();
            json_error('Error al sincronizar: ' . $e->getMessage(), 500);
        }

        // Cada sincronizacion/importacion vuelve a vincular las fotos que falten.
        try { recuperar_imagenes($mysqli); } catch (Throwable $e) { /* no es critico */ }

        json_out(['ok' => true, 'total' => count($skusVistos)]);
        break;

    // ------------------------------------------------------------------
    // Catalogo completo (para que el programa pueda "traer" lo que ya esta
    // guardado en el servidor, por ejemplo al abrir en otra PC).
    // ------------------------------------------------------------------
    case 'productos_listar':
        $res = $mysqli->query("SELECT * FROM productos ORDER BY nombre ASC");
        json_out(['productos' => $res->fetch_all(MYSQLI_ASSOC)]);
        break;

    // ------------------------------------------------------------------
    // Guarda UN producto (alta o edicion individual desde el panel del
    // programa). Reemplaza el guardado contra WooCommerce.
    // Body: { sku, sku_original (si se renombro), nombre, ... }
    // ------------------------------------------------------------------
    case 'producto_guardar':
        $b = body_json();
        $sku = trim((string)($b['sku'] ?? ''));
        $skuOriginal = trim((string)($b['sku_original'] ?? ''));
        if ($sku === '') json_error('El codigo (SKU) es obligatorio.');
        $nombre = trim((string)($b['nombre'] ?? ''));
        if ($nombre === '') json_error('El nombre es obligatorio.');

        $descripcion = (string)($b['descripcion'] ?? '');
        $rubro = (string)($b['rubro'] ?? '');
        $subrubro = (string)($b['subrubro'] ?? '');
        $laboratorio = (string)($b['laboratorio'] ?? '');
        $imagenUrl = trim((string)($b['imagen_url'] ?? ''));
        // Las importaciones y sincronizaciones NO tocan las fotos: la imagen
        // solo cambia cuando el editor de producto del programa lo pide
        // (actualizar_imagen=true; ahi tambien entra "Quitar imagen").
        if (empty($b['actualizar_imagen'])) {
            $qi = $mysqli->prepare("SELECT imagen_url FROM productos WHERE sku=?");
            $skuBuscar = ($skuOriginal !== '') ? $skuOriginal : $sku;
            $qi->bind_param('s', $skuBuscar);
            $qi->execute();
            $ri = $qi->get_result()->fetch_assoc();
            if ($ri) $imagenUrl = (string)$ri['imagen_url'];
        }
        $pm = (float)($b['precio_mostrador'] ?? 0);
        $pmd = (isset($b['precio_mostrador_descuento']) && $b['precio_mostrador_descuento'] !== null && $b['precio_mostrador_descuento'] !== '')
            ? (float)$b['precio_mostrador_descuento'] : null;
        $pc = (float)($b['precio_comercio'] ?? 0);
        $pcd = (isset($b['precio_comercio_descuento']) && $b['precio_comercio_descuento'] !== null && $b['precio_comercio_descuento'] !== '')
            ? (float)$b['precio_comercio_descuento'] : null;
        $pg = (float)($b['precio_ganaderos'] ?? 0);
        $pgd = (isset($b['precio_ganaderos_descuento']) && $b['precio_ganaderos_descuento'] !== null && $b['precio_ganaderos_descuento'] !== '')
            ? (float)$b['precio_ganaderos_descuento'] : null;
        $stock = (string)($b['stock_status'] ?? 'instock');
        $stockActual = ctype_digit((string)($b['stock_actual'] ?? '')) ? (int)$b['stock_actual'] : null;
        $stockMinimo = ctype_digit((string)($b['stock_minimo'] ?? '')) ? (int)$b['stock_minimo'] : null;
        $stockMaximo = ctype_digit((string)($b['stock_maximo'] ?? '')) ? (int)$b['stock_maximo'] : null;
        $activo = isset($b['activo']) ? (int)!!$b['activo'] : 1;

        try {
            if ($skuOriginal !== '' && $skuOriginal !== $sku) {
                // Se cambio el SKU: actualiza la fila que ya existia con el sku viejo,
                // en vez de crear una fila nueva (asi no queda un producto duplicado).
                $stmt = $mysqli->prepare(
                    "UPDATE productos SET
                        sku=?, nombre=?, descripcion=?, rubro=?, subrubro=?, laboratorio=?, imagen_url=?,
                        precio_mostrador=?, precio_mostrador_descuento=?,
                        precio_comercio=?, precio_comercio_descuento=?,
                        precio_ganaderos=?, precio_ganaderos_descuento=?,
                        stock_status=?, stock_actual=?, stock_minimo=?, stock_maximo=?, activo=?
                     WHERE sku=?"
                );
                $stmt->bind_param(
                    'sssssssddddddsiiiis',
                    $sku, $nombre, $descripcion, $rubro, $subrubro, $laboratorio, $imagenUrl,
                    $pm, $pmd, $pc, $pcd, $pg, $pgd, $stock, $stockActual, $stockMinimo, $stockMaximo, $activo, $skuOriginal
                );
                if (!$stmt->execute()) {
                    throw new RuntimeException($mysqli->error);
                }
                if ($mysqli->affected_rows === 0) {
                    json_error('No se encontro el producto a renombrar (sku original: ' . $skuOriginal . ').', 404);
                }
            } else {
                // Alta o edicion sin cambio de sku: upsert normal.
                $stmt = $mysqli->prepare(
                    "INSERT INTO productos
                        (sku, nombre, descripcion, rubro, subrubro, laboratorio, imagen_url,
                         precio_mostrador, precio_mostrador_descuento,
                         precio_comercio, precio_comercio_descuento,
                         precio_ganaderos, precio_ganaderos_descuento,
                         stock_status, stock_actual, stock_minimo, stock_maximo, activo)
                     VALUES (?,?,?,?,?,?,?, ?,?, ?,?, ?,?, ?,?,?,?,?)
                     ON DUPLICATE KEY UPDATE
                        nombre=VALUES(nombre), descripcion=VALUES(descripcion),
                        rubro=VALUES(rubro), subrubro=VALUES(subrubro), laboratorio=VALUES(laboratorio),
                        imagen_url=VALUES(imagen_url),
                        precio_mostrador=VALUES(precio_mostrador), precio_mostrador_descuento=VALUES(precio_mostrador_descuento),
                        precio_comercio=VALUES(precio_comercio), precio_comercio_descuento=VALUES(precio_comercio_descuento),
                        precio_ganaderos=VALUES(precio_ganaderos), precio_ganaderos_descuento=VALUES(precio_ganaderos_descuento),
                        stock_status=VALUES(stock_status),
                        stock_actual=VALUES(stock_actual), stock_minimo=VALUES(stock_minimo), stock_maximo=VALUES(stock_maximo),
                        activo=VALUES(activo)"
                );
                $stmt->bind_param(
                    'sssssssddddddsiiii',
                    $sku, $nombre, $descripcion, $rubro, $subrubro, $laboratorio, $imagenUrl,
                    $pm, $pmd, $pc, $pcd, $pg, $pgd, $stock, $stockActual, $stockMinimo, $stockMaximo, $activo
                );
                if (!$stmt->execute()) {
                    throw new RuntimeException($mysqli->error);
                }
            }
            if (array_key_exists('precio_venta_plus', $b)) {
                $vp = (float)($b['precio_venta_plus'] ?? 0);
                $vpd = (isset($b['precio_venta_plus_descuento']) && $b['precio_venta_plus_descuento'] !== null && $b['precio_venta_plus_descuento'] !== '')
                    ? (float)$b['precio_venta_plus_descuento'] : null;
                $stmtV = $mysqli->prepare("UPDATE productos SET precio_venta_plus=?, precio_venta_plus_descuento=? WHERE sku=?");
                $stmtV->bind_param('dds', $vp, $vpd, $sku);
                $stmtV->execute();
            }
            if (array_key_exists('max_por_pedido', $b)) {
                $mp = ($b['max_por_pedido'] !== null && ctype_digit((string)$b['max_por_pedido'])) ? (int)$b['max_por_pedido'] : null;
                $stmtM = $mysqli->prepare("UPDATE productos SET max_por_pedido=? WHERE sku=?");
                $stmtM->bind_param('is', $mp, $sku);
                $stmtM->execute();
            }
            json_out(['ok' => true, 'sku' => $sku]);
        } catch (Throwable $e) {
            json_error('Error al guardar el producto: ' . $e->getMessage(), 500);
        }
        break;

    // ------------------------------------------------------------------
    // Elimina UN producto por sku (edicion individual desde el panel).
    // Es seguro: pedido_items.producto_id queda en NULL si el producto
    // ya se uso en algun pedido (no se pierde el historial del pedido).
    // ------------------------------------------------------------------
    case 'producto_eliminar':
        $b = body_json();
        $sku = trim((string)($b['sku'] ?? ''));
        if ($sku === '') json_error('Falta el sku.');
        $stmt = $mysqli->prepare("DELETE FROM productos WHERE sku=?");
        $stmt->bind_param('s', $sku);
        $stmt->execute();
        json_out(['ok' => true]);
        break;

    // ------------------------------------------------------------------
    case 'clientes_listar':
        // Asegura las columnas y aplica el bloqueo por inactividad (3 meses sin entrar).
        try {
            $r = $mysqli->query("SELECT valor FROM config_portal WHERE clave='migracion_conexion_v1'");
            if (!($r && $r->fetch_assoc())) {
                if ($mysqli->query("ALTER TABLE clientes ADD COLUMN IF NOT EXISTS ultima_conexion DATETIME NULL")
                    && $mysqli->query("ALTER TABLE clientes ADD COLUMN IF NOT EXISTS bloqueo_auto TINYINT(1) NOT NULL DEFAULT 0")) {
                    $mysqli->query("UPDATE clientes SET ultima_conexion=NOW() WHERE ultima_conexion IS NULL");
                    $mysqli->query("INSERT INTO config_portal (clave, valor) VALUES ('migracion_conexion_v1', '1') ON DUPLICATE KEY UPDATE valor='1'");
                }
            }
            $mysqli->query("UPDATE clientes SET activo=0, bloqueo_auto=1
                            WHERE activo=1 AND es_invitado=0 AND ultima_conexion IS NOT NULL
                              AND ultima_conexion < (NOW() - INTERVAL 3 MONTH)");
        } catch (Throwable $e) {
        }
        $res = $mysqli->query("SELECT * FROM clientes WHERE es_invitado=0 ORDER BY nombre ASC");
        json_out(['clientes' => $res->fetch_all(MYSQLI_ASSOC)]);
        break;

    case 'clientes_guardar':
        $b = body_json();
        $id = isset($b['id']) ? (int)$b['id'] : 0;
        $nombre = trim((string)($b['nombre'] ?? ''));
        $codigo = trim((string)($b['codigo_acceso'] ?? ''));
        $nivel = (string)($b['nivel_precio'] ?? 'mostrador');
        if ($nombre === '' || $codigo === '') json_error('Nombre y codigo de acceso son obligatorios.');
        if (!in_array($nivel, ['mostrador', 'comercio', 'ganaderos', 'venta_plus', 'sin_precio'], true)) $nivel = 'mostrador';
        $email = (string)($b['email'] ?? '');
        $telefono = (string)($b['telefono'] ?? '');
        $notas = (string)($b['notas'] ?? '');
        $activo = isset($b['activo']) ? (int)!!$b['activo'] : 1;
        $maxDia = (isset($b['max_pedidos_dia']) && $b['max_pedidos_dia'] !== '' && ctype_digit((string)$b['max_pedidos_dia']))
            ? (int)$b['max_pedidos_dia'] : null;

        if ($id > 0) {
            $stmt = $mysqli->prepare(
                "UPDATE clientes SET nombre=?, codigo_acceso=?, nivel_precio=?, email=?, telefono=?, notas=?, activo=?, max_pedidos_dia=? WHERE id=?"
            );
            $stmt->bind_param('ssssssiii', $nombre, $codigo, $nivel, $email, $telefono, $notas, $activo, $maxDia, $id);
        } else {
            $stmt = $mysqli->prepare(
                "INSERT INTO clientes (nombre, codigo_acceso, nivel_precio, email, telefono, notas, activo, max_pedidos_dia) VALUES (?,?,?,?,?,?,?,?)"
            );
            $stmt->bind_param('ssssssii', $nombre, $codigo, $nivel, $email, $telefono, $notas, $activo, $maxDia);
        }
        if (!$stmt->execute()) {
            $dup = $mysqli->errno === 1062;
            json_error($dup ? 'Ese codigo de acceso ya esta en uso.' : ('Error al guardar: ' . $mysqli->error));
        }
        $idGuardado = $id > 0 ? $id : $mysqli->insert_id;
        // Cliente activo: si estaba bloqueado por inactividad (o es nuevo), se reinicia su plazo de 3 meses.
        try {
            $st = $mysqli->prepare("UPDATE clientes SET bloqueo_auto=0, ultima_conexion=NOW()
                                    WHERE id=? AND activo=1
                                      AND (ultima_conexion IS NULL OR bloqueo_auto=1 OR ultima_conexion < (NOW() - INTERVAL 3 MONTH))");
            $st->bind_param('i', $idGuardado);
            $st->execute();
        } catch (Throwable $e) {
        }
        json_out(['ok' => true, 'id' => $idGuardado]);
        break;

    case 'clientes_eliminar':
        $b = body_json();
        $id = (int)($b['id'] ?? 0);
        if ($id <= 0) json_error('Falta id.');
        try {
            $stmt = $mysqli->prepare("DELETE FROM clientes WHERE id=?");
            $stmt->bind_param('i', $id);
            if (!$stmt->execute()) {
                throw new RuntimeException($mysqli->error);
            }
            json_out(['ok' => true]);
        } catch (Throwable $e) {
            // Si el cliente ya tiene pedidos asociados, la FK no deja borrarlo
            // (asi no se pierde ese historial). El programa, ante este error,
            // ofrece desactivarlo en su lugar.
            json_error('No se pudo eliminar (probablemente ya tiene pedidos asociados).', 409);
        }
        break;

    // ------------------------------------------------------------------
    case 'pedidos_listar':
        $estado = $_GET['estado'] ?? '';
        $sql = "SELECT p.*, IF(p.tipo='cotizacion', CONCAT('COTIZACION - ', p.contacto_nombre), c.nombre) AS cliente_nombre,
                       IF(p.tipo='cotizacion', 'invitado', c.codigo_acceso) AS codigo_acceso
                FROM pedidos p JOIN clientes c ON c.id = p.cliente_id";
        if ($estado !== '') {
            $stmt = $mysqli->prepare($sql . " WHERE p.estado=? ORDER BY p.creado_en DESC");
            $stmt->bind_param('s', $estado);
            $stmt->execute();
            $res = $stmt->get_result();
        } else {
            $res = $mysqli->query($sql . " ORDER BY p.creado_en DESC");
        }
        json_out(['pedidos' => $res->fetch_all(MYSQLI_ASSOC)]);
        break;

    case 'pedido_detalle':
        $id = (int)($_GET['id'] ?? 0);
        $stmt = $mysqli->prepare(
            "SELECT p.*, IF(p.tipo='cotizacion', CONCAT('COTIZACION - ', p.contacto_nombre), c.nombre) AS cliente_nombre,
                    IF(p.tipo='cotizacion', 'invitado', c.codigo_acceso) AS codigo_acceso
             FROM pedidos p JOIN clientes c ON c.id = p.cliente_id WHERE p.id=?"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $pedido = $stmt->get_result()->fetch_assoc();
        if (!$pedido) json_error('Pedido no encontrado.', 404);

        $stmt2 = $mysqli->prepare("SELECT * FROM pedido_items WHERE pedido_id=?");
        $stmt2->bind_param('i', $id);
        $stmt2->execute();
        $pedido['items'] = $stmt2->get_result()->fetch_all(MYSQLI_ASSOC);

        json_out(['pedido' => $pedido]);
        break;

    case 'pedido_estado':
        $b = body_json();
        $id = (int)($b['id'] ?? 0);
        $estado = (string)($b['estado'] ?? '');
        if (!in_array($estado, ['nuevo', 'visto', 'confirmado', 'pendiente_pago', 'preparando', 'listo', 'enviado', 'entregado', 'completado', 'cancelado'], true)) {
            json_error('Estado invalido.');
        }
        $stmt = $mysqli->prepare(
            "UPDATE pedidos SET estado=?, visto_en = IF(visto_en IS NULL AND ? != 'nuevo', NOW(), visto_en) WHERE id=?"
        );
        $stmt->bind_param('ssi', $estado, $estado, $id);
        $stmt->execute();
        json_out(['ok' => true]);
        break;

    // Elimina un pedido (y sus items por ON DELETE CASCADE). Irreversible.
    case 'pedido_eliminar':
        $b = body_json();
        $id = (int)($b['id'] ?? 0);
        if ($id <= 0) json_error('Falta el numero de pedido.');
        $stmt = $mysqli->prepare("DELETE FROM pedidos WHERE id=?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        if ($stmt->affected_rows < 1) json_error('El pedido no existe o ya fue eliminado.');
        json_out(['ok' => true]);
        break;

    // ------------------------------------------------------------------
    // Valores por defecto de limites (0 = sin limite).
    // Re-vincula fotos que quedaron en la carpeta /fotos pero se perdieron del
    // producto: busca fotos/<sku-en-minusculas-con-guiones>.<ext> para cada
    // producto sin imagen y se la vuelve a asignar.
    case 'imagenes_recuperar':
        [$recuperadas, $sinFoto, $nArchivos] = recuperar_imagenes($mysqli);
        json_out(['ok' => true, 'recuperadas' => $recuperadas, 'sin_foto' => $sinFoto, 'archivos' => $nArchivos]);
        break;

    case 'config_get':
        $out = ['max_unidades_default' => 10, 'max_pedidos_dia_default' => 5, 'max_cotizaciones_dia_invitado' => 3];
        $res = $mysqli->query("SELECT clave, valor FROM config_portal");
        $mpTok = '';
        $out['mp_solo_codigo'] = '1234'; // por defecto solo el codigo de prueba
        $out['whatsapp_numero'] = '';
        while ($r = $res->fetch_assoc()) {
            if ($r['clave'] === 'mp_solo_codigo') $out['mp_solo_codigo'] = (string)$r['valor'];
            if ($r['clave'] === 'whatsapp_numero') $out['whatsapp_numero'] = (string)$r['valor'];
            if (array_key_exists($r['clave'], $out)) $out[$r['clave']] = (int)$r['valor'];
            if ($r['clave'] === 'mp_access_token') $mpTok = trim((string)$r['valor']);
        }
        // El Access Token nunca se devuelve: solo si esta cargado y de que tipo es.
        $out['mp_configurado'] = $mpTok !== '';
        $out['mp_modo'] = $mpTok === '' ? '' : (strpos($mpTok, 'TEST-') === 0 ? 'prueba' : 'produccion');
        json_out(['config' => $out]);
        break;

    // ------------------------------------------------------------------
    // Mercado Pago: crea un link de pago (Checkout Pro) para un pedido.
    // Body: { "id": 12, "nuevo": false }
    // ------------------------------------------------------------------
    case 'pedido_link_pago':
        $b = body_json();
        $id = (int)($b['id'] ?? 0);
        $r = $mysqli->query("SELECT valor FROM config_portal WHERE clave='mp_access_token'");
        $token = ($r && ($row = $r->fetch_assoc())) ? trim((string)$row['valor']) : '';
        if ($token === '') json_error('Falta cargar el Access Token de Mercado Pago (pestaña Clientes del programa).');

        $stmt = $mysqli->prepare("SELECT id, tipo, total, pagado, mp_link FROM pedidos WHERE id=?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $ped = $stmt->get_result()->fetch_assoc();
        if (!$ped) json_error('Pedido no encontrado.', 404);
        if ($ped['tipo'] === 'cotizacion') json_error('Una cotizacion no se cobra: primero tiene que ser un pedido.');
        if ((int)$ped['pagado'] === 1) json_error('Este pedido ya esta pagado.');
        $total = round((float)$ped['total'], 2);
        if ($total <= 0) json_error('El pedido no tiene un total para cobrar.');
        if (!empty($ped['mp_link']) && empty($b['nuevo'])) {
            json_out(['ok' => true, 'link' => $ped['mp_link'], 'total' => $total, 'existente' => true]);
        }

        $stmt = $mysqli->prepare("SELECT nombre, cantidad, precio_unitario FROM pedido_items WHERE pedido_id=?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $items = [];
        $suma = 0.0;
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $it) {
            $items[] = [
                'title' => mb_substr((string)$it['nombre'], 0, 250),
                'quantity' => (int)$it['cantidad'],
                'unit_price' => round((float)$it['precio_unitario'], 2),
                'currency_id' => 'ARS',
            ];
            $suma += round((float)$it['precio_unitario'], 2) * (int)$it['cantidad'];
        }
        // Si los renglones no suman el total (descuentos, redondeos), se cobra un solo item.
        if (!$items || abs($suma - $total) > 0.5) {
            $items = [['title' => "Pedido #$id - El Fogon", 'quantity' => 1, 'unit_price' => $total, 'currency_id' => 'ARS']];
        }

        $base = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'catalogofogon.com') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');
        $pref = [
            'items' => $items,
            'external_reference' => (string)$id,
            'notification_url' => $base . '/api.php?accion=mp_webhook',
            'back_urls' => ['success' => $base . '/?mp=ok', 'failure' => $base . '/?mp=error', 'pending' => $base . '/?mp=pendiente'],
            'auto_return' => 'approved',
            'statement_descriptor' => 'EL FOGON',
        ];
        $ch = curl_init('https://api.mercadopago.com/checkout/preferences');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($pref, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $resp = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $data = $resp ? json_decode($resp, true) : null;
        if (!in_array($http, [200, 201], true) || !is_array($data) || empty($data['init_point'])) {
            $msg = is_array($data) ? (string)($data['message'] ?? $data['error'] ?? '') : '';
            json_error('Mercado Pago rechazo la solicitud (' . $http . '). ' . $msg, 502);
        }
        $link = strpos($token, 'TEST-') === 0 && !empty($data['sandbox_init_point'])
            ? (string)$data['sandbox_init_point'] : (string)$data['init_point'];
        $prefId = (string)($data['id'] ?? '');
        $stmt = $mysqli->prepare(
            "UPDATE pedidos SET mp_link=?, mp_preference_id=?,
                    estado = IF(estado IN ('nuevo','visto'), 'pendiente_pago', estado) WHERE id=?"
        );
        $stmt->bind_param('ssi', $link, $prefId, $id);
        $stmt->execute();
        json_out(['ok' => true, 'link' => $link, 'total' => $total, 'existente' => false]);
        break;

    case 'ofertas_get':
        $cfg = [];
        $res = $mysqli->query("SELECT clave, valor FROM config_portal WHERE clave LIKE 'oferta\\_%'");
        while ($r = $res->fetch_assoc()) $cfg[$r['clave']] = $r['valor'];
        $out = [];
        for ($n = 1; $n <= 4; $n++) {
            $out[] = [
                'slot' => $n,
                'imagen_url' => $cfg["oferta_{$n}_imagen"] ?? '',
                'titulo' => $cfg["oferta_{$n}_titulo"] ?? '',
                'activo' => ($cfg["oferta_{$n}_activo"] ?? '1') !== '0',
            ];
        }
        json_out(['ofertas' => $out]);
        break;

    case 'ofertas_set':
        $b = body_json();
        $stmt = $mysqli->prepare("INSERT INTO config_portal (clave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor=VALUES(valor)");
        foreach (($b['ofertas'] ?? []) as $o) {
            $n = (int)($o['slot'] ?? 0);
            if ($n < 1 || $n > 4) continue;
            $vals = [
                "oferta_{$n}_imagen" => substr(trim((string)($o['imagen_url'] ?? '')), 0, 250),
                "oferta_{$n}_titulo" => substr(trim((string)($o['titulo'] ?? '')), 0, 120),
                "oferta_{$n}_activo" => !empty($o['activo']) ? '1' : '0',
            ];
            foreach ($vals as $k => $v) {
                $stmt->bind_param('ss', $k, $v);
                $stmt->execute();
            }
        }
        json_out(['ok' => true]);
        break;

    case 'config_set':
        $b = body_json();
        $stmt = $mysqli->prepare("INSERT INTO config_portal (clave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor=VALUES(valor)");
        foreach (['max_unidades_default', 'max_pedidos_dia_default', 'max_cotizaciones_dia_invitado'] as $k) {
            if (!isset($b[$k]) || !ctype_digit((string)$b[$k])) continue;
            $v = (string)(int)$b[$k];
            $stmt->bind_param('ss', $k, $v);
            $stmt->execute();
        }
        // Access Token de Mercado Pago (se guarda solo si viene con valor; "-" lo borra).
        if (isset($b['mp_access_token']) && trim((string)$b['mp_access_token']) !== '') {
            $k = 'mp_access_token';
            $v = trim((string)$b['mp_access_token']);
            if ($v === '-') $v = '';
            $stmt->bind_param('ss', $k, $v);
            $stmt->execute();
        }
        // Quien puede pagar online: un codigo de cliente, o "-" = todos (se guarda vacio).
        if (array_key_exists('mp_solo_codigo', $b)) {
            $k = 'mp_solo_codigo';
            $v = trim((string)$b['mp_solo_codigo']);
            if ($v === '-') $v = '';
            $stmt->bind_param('ss', $k, $v);
            $stmt->execute();
        }
        // WhatsApp del negocio: solo digitos, con codigo de pais.
        if (isset($b['whatsapp_numero'])) {
            $k = 'whatsapp_numero';
            $v = preg_replace('/\D+/', '', (string)$b['whatsapp_numero']);
            $stmt->bind_param('ss', $k, $v);
            $stmt->execute();
        }
        json_out(['ok' => true]);
        break;

    default:
        json_error('Accion desconocida.', 404);
}
