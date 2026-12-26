<?php
/**
 * API lado CLIENTE: la usa el portal web publico (veterinarias, granjas).
 * Autenticacion simple por codigo de acceso (no hay contrasenas ni cuentas).
 */
require __DIR__ . '/config.php';
cors();

$accion = $_GET['accion'] ?? '';
$mysqli = db();

/** Actualiza la base sola, una unica vez (columnas de Mercado Pago). Si la
 * base no deja hacerlo, no rompe nada y se vuelve a intentar en el proximo
 * pedido. Es lo mismo que migracion_segura.sql, para no depender de phpMyAdmin. */
function migrar_mercado_pago(mysqli $m): void {
    try {
        $r = $m->query("SELECT valor FROM config_portal WHERE clave='migracion_mp_v1'");
        if ($r && $r->fetch_assoc()) return;
        $sqls = [
            "ALTER TABLE pedidos ADD COLUMN IF NOT EXISTS mp_link VARCHAR(600) NULL",
            "ALTER TABLE pedidos ADD COLUMN IF NOT EXISTS mp_preference_id VARCHAR(100) NULL",
            "ALTER TABLE pedidos ADD COLUMN IF NOT EXISTS mp_payment_id VARCHAR(40) NULL",
            "ALTER TABLE pedidos ADD COLUMN IF NOT EXISTS pagado TINYINT(1) NOT NULL DEFAULT 0",
            "ALTER TABLE pedidos ADD COLUMN IF NOT EXISTS pagado_en DATETIME NULL",
            "ALTER TABLE pedidos ADD COLUMN IF NOT EXISTS pago_monto DECIMAL(12,2) NULL",
            "ALTER TABLE pedidos MODIFY estado ENUM('nuevo','visto','confirmado','pendiente_pago','preparando','listo','enviado','entregado','completado','cancelado') NOT NULL DEFAULT 'nuevo'",
            "ALTER TABLE clientes ADD COLUMN IF NOT EXISTS margen_reventa DECIMAL(6,2) NOT NULL DEFAULT 0",
        ];
        foreach ($sqls as $sql) {
            if (!$m->query($sql)) return; // sin permisos u otro error: reintenta la proxima vez
        }
        $m->query("INSERT INTO config_portal (clave, valor) VALUES ('migracion_mp_v1', '1') ON DUPLICATE KEY UPDATE valor='1'");
    } catch (Throwable $e) {
        // no se pudo: se reintenta en la proxima llamada
    }
}
migrar_mercado_pago($mysqli);

/** v2: medio de pago de Mercado Pago (ej. "Visa credito - 3 cuotas"). */
function migrar_mercado_pago_v2(mysqli $m): void {
    try {
        $r = $m->query("SELECT valor FROM config_portal WHERE clave='migracion_mp_v2'");
        if ($r && $r->fetch_assoc()) return;
        if (!$m->query("ALTER TABLE pedidos ADD COLUMN IF NOT EXISTS mp_medio VARCHAR(120) NULL")) return;
        $m->query("INSERT INTO config_portal (clave, valor) VALUES ('migracion_mp_v2', '1') ON DUPLICATE KEY UPDATE valor='1'");
    } catch (Throwable $e) {
    }
}
migrar_mercado_pago_v2($mysqli);

/** v3: ultima conexion de cada cliente y bloqueo automatico por inactividad.
 * A los clientes existentes se les da "hoy" como ultima conexion (3 meses de gracia). */
function migrar_conexion(mysqli $m): void {
    try {
        $r = $m->query("SELECT valor FROM config_portal WHERE clave='migracion_conexion_v1'");
        if ($r && $r->fetch_assoc()) return;
        if (!$m->query("ALTER TABLE clientes ADD COLUMN IF NOT EXISTS ultima_conexion DATETIME NULL")) return;
        if (!$m->query("ALTER TABLE clientes ADD COLUMN IF NOT EXISTS bloqueo_auto TINYINT(1) NOT NULL DEFAULT 0")) return;
        $m->query("UPDATE clientes SET ultima_conexion=NOW() WHERE ultima_conexion IS NULL");
        $m->query("INSERT INTO config_portal (clave, valor) VALUES ('migracion_conexion_v1', '1') ON DUPLICATE KEY UPDATE valor='1'");
    } catch (Throwable $e) {
    }
}
migrar_conexion($mysqli);

/** Desactiva solo a los clientes que no entraron en los ultimos 3 meses. */
function bloquear_inactivos(mysqli $m): void {
    try {
        $m->query("UPDATE clientes SET activo=0, bloqueo_auto=1
                   WHERE activo=1 AND es_invitado=0 AND ultima_conexion IS NOT NULL
                     AND ultima_conexion < (NOW() - INTERVAL 3 MONTH)");
    } catch (Throwable $e) {
    }
}
bloquear_inactivos($mysqli);

/** Registra la conexion (como mucho una vez por hora en el catalogo). */
function registrar_conexion(mysqli $m, int $id, bool $siempre): void {
    try {
        $sql = $siempre
            ? "UPDATE clientes SET ultima_conexion=NOW() WHERE id=?"
            : "UPDATE clientes SET ultima_conexion=NOW() WHERE id=? AND (ultima_conexion IS NULL OR ultima_conexion < (NOW() - INTERVAL 1 HOUR))";
        $st = $m->prepare($sql);
        $st->bind_param('i', $id);
        $st->execute();
    } catch (Throwable $e) {
    }
}

/** true si a este nivel de cliente se le puede mostrar el precio en el portal.
 * Definida aca (no en config.php) porque config.php no se despliega por Git
 * (tiene contrasenas) y este archivo si. */
function ver_precio(string $nivel): bool {
    return $nivel !== 'sin_precio';
}

/** Bucket de stock para el semaforo del portal, a partir de actual/minimo y
 * el stock_status que ya se usaba. 'agotado' siempre gana (se muestra en rojo
 * con el texto "Consultar stock"); si no hay datos de minimo/actual cargados,
 * se asume 'alto' (disponible) para no romper productos viejos sin esos datos. */
/** Crea (o reutiliza) el link de pago de Mercado Pago de un pedido. Corta con
 * json_error si algo falla. Devuelve ['link' => ..., 'total' => ...]. */
function mp_link_pedido(mysqli $mysqli, int $id): array {
    $r = $mysqli->query("SELECT valor FROM config_portal WHERE clave='mp_access_token'");
    $token = ($r && ($row = $r->fetch_assoc())) ? trim((string)$row['valor']) : '';
    if ($token === '') json_error('El pago online todavia no esta disponible.', 503);

    $stmt = $mysqli->prepare("SELECT id, tipo, total, pagado, mp_link FROM pedidos WHERE id=?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $ped = $stmt->get_result()->fetch_assoc();
    if (!$ped) json_error('Pedido no encontrado.', 404);
    if ($ped['tipo'] === 'cotizacion') json_error('Una cotizacion no se paga.');
    if ((int)$ped['pagado'] === 1) json_error('Este pedido ya esta pagado.');
    $total = round((float)$ped['total'], 2);
    if ($total <= 0) json_error('El pedido no tiene un total para pagar.');
    if (!empty($ped['mp_link'])) return ['link' => $ped['mp_link'], 'total' => $total];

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
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 25,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($pref, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    $resp = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = $resp ? json_decode($resp, true) : null;
    if (!in_array($http, [200, 201], true) || !is_array($data) || empty($data['init_point'])) {
        json_error('No se pudo generar el pago. Proba de nuevo en un momento.', 502);
    }
    $link = (strpos($token, 'TEST-') === 0 && !empty($data['sandbox_init_point']))
        ? (string)$data['sandbox_init_point'] : (string)$data['init_point'];
    $prefId = (string)($data['id'] ?? '');
    $stmt = $mysqli->prepare(
        "UPDATE pedidos SET mp_link=?, mp_preference_id=?,
                estado = IF(estado IN ('nuevo','visto'), 'pendiente_pago', estado) WHERE id=?"
    );
    $stmt->bind_param('ssi', $link, $prefId, $id);
    $stmt->execute();
    return ['link' => $link, 'total' => $total];
}

function config_texto(mysqli $mysqli, string $clave, ?string $defecto = null): ?string {
    $stmt = $mysqli->prepare("SELECT valor FROM config_portal WHERE clave=?");
    $stmt->bind_param('s', $clave);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row ? (string)$row['valor'] : $defecto;
}
// Se configura desde el programa (pestaña Mercado Pago y WhatsApp). Sin dato = solo '1234'; '' = todos.
function mp_habilitado(array $cliente): bool {
    global $mysqli;
    if (!empty($cliente['es_invitado'])) return false;
    $solo = config_texto($mysqli, 'mp_solo_codigo', '1234');
    return $solo === '' || (string)$cliente['codigo_acceso'] === $solo;
}

function stock_nivel(?int $actual, ?int $minimo): string {
    if ($actual !== null && $actual <= 0) return 'agotado';
    if ($actual !== null && $minimo !== null && $actual <= $minimo) return 'bajo';
    return 'alto';
}

/** true si el producto esta sin stock ahora mismo (mismo criterio que se usa
 * para el punto rojo "Consultar stock" del catalogo). Se usa al crear un
 * pedido para marcar el renglon como "a confirmar" en vez de bloquear el
 * pedido. */
function producto_sin_stock(array $producto): bool {
    if (($producto['stock_status'] ?? '') === 'outofstock') return true;
    $actual = $producto['stock_actual'] ?? null;
    return $actual !== null && (int)$actual <= 0;
}

/** Valor numerico de config_portal (defaults editables desde el programa).
 * 0 significa "sin limite". Si la tabla/clave no existe, usa $defecto. */
function config_num(mysqli $mysqli, string $clave, int $defecto): int {
    try {
        $stmt = $mysqli->prepare("SELECT valor FROM config_portal WHERE clave=?");
        $stmt->bind_param('s', $clave);
        $stmt->execute();
        $r = $stmt->get_result()->fetch_assoc();
        return $r ? max(0, (int)$r['valor']) : $defecto;
    } catch (Throwable $e) {
        return $defecto;
    }
}

/** Cantidad maxima que se puede pedir de un producto en un pedido, o null
 * si no hay limite: el menor entre el limite por producto (o el general por
 * defecto) y el stock disponible (si hay stock cargado y es mayor que 0). */
function max_cantidad_producto(array $p, int $defecto): ?int {
    $lim = isset($p['max_por_pedido']) && $p['max_por_pedido'] !== null ? (int)$p['max_por_pedido'] : $defecto;
    $max = $lim > 0 ? $lim : null;
    $actual = $p['stock_actual'] ?? null;
    if ($actual !== null && (int)$actual > 0 && ($p['stock_status'] ?? '') !== 'outofstock') {
        $max = $max === null ? (int)$actual : min($max, (int)$actual);
    }
    return $max;
}

/** Precio del producto para el nivel del cliente. Se define aca (y no se usa
 * precio_para_nivel de config.php) porque config.php no se despliega por Git.
 * 'ganaderos' se muestra como VENTA; 'venta_plus' es el nivel nuevo. */
function precio_nivel(array $producto, string $nivel): array {
    $map = [
        'mostrador'  => ['precio_mostrador', 'precio_mostrador_descuento'],
        'comercio'   => ['precio_comercio', 'precio_comercio_descuento'],
        'ganaderos'  => ['precio_ganaderos', 'precio_ganaderos_descuento'],
        'venta_plus' => ['precio_venta_plus', 'precio_venta_plus_descuento'],
        'sin_precio' => ['precio_mostrador', 'precio_mostrador_descuento'],
    ];
    [$campoBase, $campoDesc] = $map[$nivel] ?? $map['mostrador'];
    $base = (float)($producto[$campoBase] ?? 0);
    $desc = $producto[$campoDesc] ?? null;
    $desc = ($desc !== null && (float)$desc > 0 && (float)$desc < $base) ? (float)$desc : null;
    return ['precio' => $desc ?? $base, 'precio_regular' => $base, 'precio_descuento' => $desc];
}

function cliente_invitado(mysqli $mysqli): ?array {
    $res = $mysqli->query("SELECT * FROM clientes WHERE es_invitado=1 AND activo=1 LIMIT 1");
    $c = $res ? $res->fetch_assoc() : null;
    // El invitado NUNCA ve precios (siempre nivel sin_precio), sin importar lo guardado en la base.
    if ($c) $c['nivel_precio'] = 'sin_precio';
    return $c ?: null;
}

/** Cliente de la peticion: el invitado si viene {"invitado": true}, o el que
 * corresponde al codigo de acceso. */
function resolver_cliente(mysqli $mysqli, array $b): ?array {
    if (!empty($b['invitado'])) return cliente_invitado($mysqli);
    return cliente_por_codigo($mysqli, (string)($b['codigo'] ?? ''));
}

function cliente_por_codigo(mysqli $mysqli, string $codigo): ?array {
    $codigo = trim($codigo);
    if ($codigo === '') return null;
    $stmt = $mysqli->prepare("SELECT * FROM clientes WHERE codigo_acceso=? AND activo=1 AND es_invitado=0");
    $stmt->bind_param('s', $codigo);
    $stmt->execute();
    $c = $stmt->get_result()->fetch_assoc();
    return $c ?: null;
}

switch ($accion) {

    // ------------------------------------------------------------------
    // Body: { "codigo": "..." }
    // ------------------------------------------------------------------
    case 'login':
        $b = body_json();
        $cliente = cliente_por_codigo($mysqli, (string)($b['codigo'] ?? ''));
        if (!$cliente) {
            try {
                $cod = trim((string)($b['codigo'] ?? ''));
                $st = $mysqli->prepare("SELECT id FROM clientes WHERE codigo_acceso=? AND bloqueo_auto=1 AND activo=0 AND es_invitado=0");
                $st->bind_param('s', $cod);
                $st->execute();
                if ($st->get_result()->fetch_assoc()) {
                    json_error('Tu acceso se desactivo por mas de 3 meses sin ingresar. Comunicate con El Fogon para reactivarlo.', 403);
                }
            } catch (Throwable $e) {
            }
            json_error('Codigo de acceso invalido.', 401);
        }
        registrar_conexion($mysqli, (int)$cliente['id'], true);
        json_out([
            'ok' => true,
            'cliente' => [
                'id' => (int)$cliente['id'],
                'nombre' => $cliente['nombre'],
                'nivel_precio' => $cliente['nivel_precio'],
                'ver_precio' => ver_precio($cliente['nivel_precio']),
                'margen_reventa' => (float)($cliente['margen_reventa'] ?? 0),
                'pago_mp' => mp_habilitado($cliente),
            ],
        ]);
        break;

    // Margen de reventa: cada cliente define su % para calcular su precio de venta.
    // Body: { "codigo": "...", "margen": 25.5 }
    case 'margen_guardar':
        $b = body_json();
        $cliente = cliente_por_codigo($mysqli, (string)($b['codigo'] ?? ''));
        if (!$cliente) json_error('Codigo de acceso invalido.', 401);
        $m = round((float)($b['margen'] ?? 0), 2);
        if ($m < 0 || $m > 1000) json_error('Margen invalido.');
        $stmt = $mysqli->prepare("UPDATE clientes SET margen_reventa=? WHERE id=?");
        $id = (int)$cliente['id'];
        $stmt->bind_param('di', $m, $id);
        $stmt->execute();
        json_out(['ok' => true, 'margen' => $m]);
        break;

    // Ofertas: hasta 4 afiches configurados desde el programa (config_portal).
    case 'ofertas':
        $ofertas = [];
        try {
            $res = $mysqli->query("SELECT clave, valor FROM config_portal WHERE clave LIKE 'oferta\\_%'");
            $cfg = [];
            while ($r = $res->fetch_assoc()) $cfg[$r['clave']] = $r['valor'];
            for ($n = 1; $n <= 4; $n++) {
                $img = trim($cfg["oferta_{$n}_imagen"] ?? '');
                if ($img === '' || ($cfg["oferta_{$n}_activo"] ?? '1') === '0') continue;
                $ofertas[] = ['slot' => $n, 'imagen_url' => $img, 'titulo' => trim($cfg["oferta_{$n}_titulo"] ?? '')];
            }
        } catch (Throwable $e) {
            $ofertas = [];
        }
        json_out(['ofertas' => $ofertas]);
        break;

    // Entrada como invitado (sin codigo): ve precios de lista y solo puede
    // solicitar cotizaciones.
    case 'login_invitado':
        $g = cliente_invitado($mysqli);
        if (!$g) json_error('El acceso como invitado no esta habilitado.', 403);
        json_out([
            'ok' => true,
            'cliente' => [
                'id' => (int)$g['id'],
                'nombre' => 'Invitado',
                'nivel_precio' => $g['nivel_precio'],
                'ver_precio' => ver_precio($g['nivel_precio']),
                'invitado' => true,
            ],
        ]);
        break;

    // ------------------------------------------------------------------
    // Body: { "codigo": "..." }  -> catalogo completo con precio segun el
    // nivel del cliente. El front lo filtra por rubro en el navegador.
    // ------------------------------------------------------------------
    case 'catalogo':
        $b = body_json();
        $cliente = resolver_cliente($mysqli, $b);
        if (!$cliente) json_error('Codigo de acceso invalido.', 401);
        if (empty($cliente['es_invitado'])) registrar_conexion($mysqli, (int)$cliente['id'], false);
        $defUnidades = config_num($mysqli, 'max_unidades_default', 10);

        $res = $mysqli->query(
            "SELECT id, sku, nombre, descripcion, rubro, subrubro, laboratorio, imagen_url, max_por_pedido,
                    precio_mostrador, precio_mostrador_descuento,
                    precio_comercio, precio_comercio_descuento,
                    precio_ganaderos, precio_ganaderos_descuento,
                    precio_venta_plus, precio_venta_plus_descuento,
                    stock_status, stock_actual, stock_minimo, stock_maximo
             FROM productos WHERE activo=1
               AND stock_status <> 'outofstock'
               AND (stock_actual IS NULL OR stock_actual > 0)
             ORDER BY rubro, nombre"
        );

        $verPrecio = ver_precio($cliente['nivel_precio']);
        $productos = [];
        while ($p = $res->fetch_assoc()) {
            $precios = precio_nivel($p, $cliente['nivel_precio']);
            $actual = $p['stock_actual'] !== null ? (int)$p['stock_actual'] : null;
            $minimo = $p['stock_minimo'] !== null ? (int)$p['stock_minimo'] : null;
            $maximo = $p['stock_maximo'] !== null ? (int)$p['stock_maximo'] : null;
            $nivelStock = $p['stock_status'] === 'outofstock' ? 'agotado' : stock_nivel($actual, $minimo);
            $productos[] = [
                'id' => (int)$p['id'],
                'sku' => $p['sku'],
                'nombre' => $p['nombre'],
                'descripcion' => $p['descripcion'],
                'rubro' => $p['rubro'],
                'subrubro' => $p['subrubro'],
                'laboratorio' => $p['laboratorio'],
                'imagen_url' => $p['imagen_url'],
                'stock_status' => $p['stock_status'],
                'stock_actual' => $actual,
                'stock_minimo' => $minimo,
                'stock_maximo' => $maximo,
                'stock_nivel' => $nivelStock,
                'max_cantidad' => max_cantidad_producto($p, $defUnidades),
                'precio' => $verPrecio ? $precios['precio'] : null,
                'precio_regular' => $verPrecio ? $precios['precio_regular'] : null,
                'precio_descuento' => $verPrecio ? $precios['precio_descuento'] : null,
            ];
        }
        json_out(['productos' => $productos, 'nivel_precio' => $cliente['nivel_precio'], 'ver_precio' => $verPrecio, 'whatsapp' => config_texto($mysqli, 'whatsapp_numero', ''), 'invitado' => (bool)$cliente['es_invitado'], 'margen_reventa' => (float)($cliente['margen_reventa'] ?? 0)]);
        break;

    // ------------------------------------------------------------------
    // Body: { "codigo": "...", "items": [{"sku": "...", "cantidad": 2}], "notas": "..." }
    // Los precios se recalculan en el servidor (nunca se confia en el precio
    // que mande el navegador).
    // ------------------------------------------------------------------
    case 'pedido_crear':
        $b = body_json();
        $cliente = resolver_cliente($mysqli, $b);
        if (!$cliente) json_error('Codigo de acceso invalido.', 401);
        $esInvitado = (int)$cliente['es_invitado'] === 1;
        $clienteId = (int)$cliente['id'];
        $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);

        // Datos de contacto (obligatorios para invitados).
        $contactoNombre = trim((string)($b['contacto_nombre'] ?? ''));
        $contactoTel = trim((string)($b['contacto_telefono'] ?? ''));
        $contactoMail = trim((string)($b['contacto_email'] ?? ''));
        if ($esInvitado) {
            if ($contactoNombre === '' || ($contactoTel === '' && $contactoMail === '')) {
                json_error('Para solicitar una cotizacion ingresa tu nombre y un telefono o email de contacto.');
            }
            if ($contactoMail !== '' && !filter_var($contactoMail, FILTER_VALIDATE_EMAIL)) {
                json_error('El email ingresado no es valido.');
            }
        }

        // Limite de pedidos por dia (los cancelados no cuentan).
        if ($esInvitado) {
            $limDia = config_num($mysqli, 'max_cotizaciones_dia_invitado', 3);
            if ($limDia > 0) {
                $q = $mysqli->prepare("SELECT COUNT(*) n FROM pedidos WHERE cliente_id=? AND ip=? AND DATE(creado_en)=CURDATE() AND estado<>'cancelado'");
                $q->bind_param('is', $clienteId, $ip);
                $q->execute();
                if ((int)$q->get_result()->fetch_assoc()['n'] >= $limDia) {
                    json_error('Alcanzaste el maximo de cotizaciones por dia. Proba de nuevo manana o comunicate con nosotros.', 429);
                }
            }
        } else {
            $limDia = $cliente['max_pedidos_dia'] !== null
                ? (int)$cliente['max_pedidos_dia']
                : config_num($mysqli, 'max_pedidos_dia_default', 5);
            if ($limDia > 0) {
                $q = $mysqli->prepare("SELECT COUNT(*) n FROM pedidos WHERE cliente_id=? AND DATE(creado_en)=CURDATE() AND estado<>'cancelado'");
                $q->bind_param('i', $clienteId);
                $q->execute();
                if ((int)$q->get_result()->fetch_assoc()['n'] >= $limDia) {
                    json_error("Alcanzaste el maximo de $limDia pedido(s) por dia. Para hacer otro, comunicate con nosotros.", 429);
                }
            }
        }
        $defUnidades = config_num($mysqli, 'max_unidades_default', 10);

        $items = $b['items'] ?? [];
        if (!is_array($items) || count($items) === 0) json_error('El pedido esta vacio.');

        $skus = array_values(array_unique(array_map(fn($i) => trim((string)($i['sku'] ?? '')), $items)));
        $skus = array_filter($skus, fn($s) => $s !== '');
        if (count($skus) === 0) json_error('El pedido esta vacio.');

        $placeholders = implode(',', array_fill(0, count($skus), '?'));
        $stmt = $mysqli->prepare("SELECT * FROM productos WHERE sku IN ($placeholders) AND activo=1");
        $stmt->bind_param(str_repeat('s', count($skus)), ...array_values($skus));
        $stmt->execute();
        $filas = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $porSku = [];
        foreach ($filas as $f) $porSku[$f['sku']] = $f;

        $lineas = [];
        $total = 0.0;
        $pedidoPorSku = [];
        foreach ($items as $it) {
            $sku = trim((string)($it['sku'] ?? ''));
            $pedidoPorSku[$sku] = ($pedidoPorSku[$sku] ?? 0) + max(1, (int)($it['cantidad'] ?? 1));
        }
        foreach ($pedidoPorSku as $sku => $cantidad) {
            if ($sku === '' || !isset($porSku[$sku])) continue;
            $prod = $porSku[$sku];
            $maxC = max_cantidad_producto($prod, $defUnidades);
            if ($maxC !== null && $cantidad > $maxC) {
                json_error('Maximo ' . $maxC . ' unidad(es) por pedido de "' . $prod['nombre'] . '". Ajusta la cantidad y volve a enviar.');
            }
            $precios = precio_nivel($prod, $cliente['nivel_precio']);
            $precioFinal = $precios['precio'];
            $subtotal = round($precioFinal * $cantidad, 2);
            $total += $subtotal;
            $lineas[] = [
                'producto_id' => (int)$prod['id'],
                'sku' => $sku,
                'nombre' => $prod['nombre'],
                'cantidad' => $cantidad,
                'precio_unitario' => $precioFinal,
                'subtotal' => $subtotal,
                'sin_stock_confirmar' => producto_sin_stock($prod) ? 1 : 0,
            ];
        }
        if (count($lineas) === 0) json_error('Ninguno de los productos del pedido esta disponible.');

        $notas = trim((string)($b['notas'] ?? ''));

        $mysqli->begin_transaction();
        try {
            $tipo = $esInvitado ? 'cotizacion' : 'pedido';
            if ($esInvitado) {
                $contacto = 'COTIZACION - Contacto: ' . $contactoNombre
                    . ($contactoTel !== '' ? ' | Tel: ' . $contactoTel : '')
                    . ($contactoMail !== '' ? ' | Email: ' . $contactoMail : '');
                $notas = $contacto . ($notas !== '' ? "\n" . $notas : '');
            }
            $stmtP = $mysqli->prepare(
                "INSERT INTO pedidos (cliente_id, estado, tipo, notas, total, contacto_nombre, contacto_telefono, contacto_email, ip)
                 VALUES (?, 'nuevo', ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmtP->bind_param('issdssss', $clienteId, $tipo, $notas, $total, $contactoNombre, $contactoTel, $contactoMail, $ip);
            $stmtP->execute();
            $pedidoId = $mysqli->insert_id;

            $stmtI = $mysqli->prepare(
                "INSERT INTO pedido_items (pedido_id, producto_id, sku, nombre, cantidad, precio_unitario, subtotal, sin_stock_confirmar)
                 VALUES (?,?,?,?,?,?,?,?)"
            );
            foreach ($lineas as $l) {
                $stmtI->bind_param(
                    'iissiddi',
                    $pedidoId, $l['producto_id'], $l['sku'], $l['nombre'],
                    $l['cantidad'], $l['precio_unitario'], $l['subtotal'], $l['sin_stock_confirmar']
                );
                $stmtI->execute();
            }
            $mysqli->commit();
        } catch (Throwable $e) {
            $mysqli->rollback();
            json_error('No se pudo registrar el pedido: ' . $e->getMessage(), 500);
        }

        $stmtF = $mysqli->prepare("SELECT creado_en FROM pedidos WHERE id=?");
        $stmtF->bind_param('i', $pedidoId);
        $stmtF->execute();
        $creado = $stmtF->get_result()->fetch_assoc()['creado_en'] ?? null;

        $verPrecio = ver_precio($cliente['nivel_precio']);
        $itemsSalida = array_map(function ($l) use ($verPrecio) {
            if (!$verPrecio) {
                unset($l['precio_unitario'], $l['subtotal']);
            }
            return $l;
        }, $lineas);

        json_out([
            'ok' => true,
            'pedido' => [
                'id' => (int)$pedidoId,
                'creado_en' => $creado,
                'total' => $verPrecio ? round($total, 2) : null,
                'items' => $itemsSalida,
                'cliente' => $esInvitado ? $contactoNombre : $cliente['nombre'],
                'tipo' => $tipo,
                'ver_precio' => $verPrecio,
            ],
        ]);
        break;

    // ------------------------------------------------------------------
    // Body: { "codigo": "..." } -> historial de pedidos de ese cliente, con
    // el detalle de items de cada uno (para que pueda hacer seguimiento).
    // ------------------------------------------------------------------
    case 'mis_pedidos':
        $b = body_json();
        $cliente = cliente_por_codigo($mysqli, (string)($b['codigo'] ?? ''));
        if (!$cliente) json_error('Codigo de acceso invalido.', 401);

        $clienteId = (int)$cliente['id'];
        $stmt = $mysqli->prepare(
            "SELECT id, estado, total, notas, creado_en, pagado, tipo, mp_payment_id, pagado_en, pago_monto, mp_medio FROM pedidos WHERE cliente_id=? ORDER BY creado_en DESC LIMIT 50"
        );
        $stmt->bind_param('i', $clienteId);
        $stmt->execute();
        $pedidos = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

        if ($pedidos) {
            $ids = array_map(fn($p) => (int)$p['id'], $pedidos);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmtI = $mysqli->prepare(
                "SELECT pedido_id, sku, nombre, cantidad, precio_unitario, subtotal, sin_stock_confirmar
                 FROM pedido_items WHERE pedido_id IN ($placeholders) ORDER BY id"
            );
            $stmtI->bind_param(str_repeat('i', count($ids)), ...$ids);
            $stmtI->execute();
            $itemsPorPedido = [];
            foreach ($stmtI->get_result()->fetch_all(MYSQLI_ASSOC) as $it) {
                $itemsPorPedido[(int)$it['pedido_id']][] = $it;
            }
            $verPrecio = ver_precio($cliente['nivel_precio']);
            foreach ($pedidos as &$p) {
                $p['id'] = (int)$p['id'];
                $items = $itemsPorPedido[$p['id']] ?? [];
                if ($verPrecio) {
                    $p['total'] = (float)$p['total'];
                } else {
                    unset($p['total']);
                    $items = array_map(function ($it) {
                        unset($it['precio_unitario'], $it['subtotal']);
                        return $it;
                    }, $items);
                }
                $p['items'] = $items;
            }
            unset($p);
        }

        json_out(['pedidos' => $pedidos, 'ver_precio' => ver_precio($cliente['nivel_precio'])]);
        break;

    // Pago online del propio pedido (solo clientes con pago_mp habilitado).
    // Body: { "codigo": "...", "pedido_id": 12 }
    case 'pedido_pagar':
        $b = body_json();
        $cliente = cliente_por_codigo($mysqli, (string)($b['codigo'] ?? ''));
        if (!$cliente) json_error('Codigo de acceso invalido.', 401);
        if (!mp_habilitado($cliente)) json_error('El pago online no esta habilitado para tu cuenta.', 403);
        $pid = (int)($b['pedido_id'] ?? 0);
        $stmt = $mysqli->prepare("SELECT cliente_id FROM pedidos WHERE id=?");
        $stmt->bind_param('i', $pid);
        $stmt->execute();
        $dueno = $stmt->get_result()->fetch_assoc();
        if (!$dueno || (int)$dueno['cliente_id'] !== (int)$cliente['id']) json_error('Pedido no encontrado.', 404);
        $res = mp_link_pedido($mysqli, $pid);
        json_out(['ok' => true, 'link' => $res['link'], 'total' => $res['total']]);
        break;

    // ------------------------------------------------------------------
    // Webhook de Mercado Pago. No se confia en lo que manda el POST: solo se
    // toma el id del pago y se lo consulta a Mercado Pago con el Access Token.
    // ------------------------------------------------------------------
    case 'mp_webhook':
        $token = '';
        $r = $mysqli->query("SELECT valor FROM config_portal WHERE clave='mp_access_token'");
        if ($r && ($row = $r->fetch_assoc())) $token = trim((string)$row['valor']);
        if ($token === '') json_out(['ok' => true, 'ignorado' => 'sin token']);

        $b = body_json();
        $tipo = (string)($b['type'] ?? $_GET['type'] ?? $_GET['topic'] ?? '');
        $pagoId = (string)($b['data']['id'] ?? $_GET['data_id'] ?? $_GET['data.id'] ?? $_GET['id'] ?? '');
        if ($tipo !== 'payment' || !preg_match('/^\d+$/', $pagoId)) json_out(['ok' => true, 'ignorado' => 'no es un pago']);

        $ch = curl_init('https://api.mercadopago.com/v1/payments/' . $pagoId);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token],
        ]);
        $resp = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $pago = $resp ? json_decode($resp, true) : null;
        if ($http !== 200 || !is_array($pago)) json_error('No se pudo consultar el pago.', 502); // MP reintenta

        if (($pago['status'] ?? '') === 'approved' && preg_match('/^\d+$/', (string)($pago['external_reference'] ?? ''))) {
            $pid = (int)$pago['external_reference'];
            $monto = (float)($pago['transaction_amount'] ?? 0);
            $stmt = $mysqli->prepare("SELECT total FROM pedidos WHERE id=?");
            $stmt->bind_param('i', $pid);
            $stmt->execute();
            $ped = $stmt->get_result()->fetch_assoc();
            if ($ped && $monto + 0.01 >= (float)$ped['total']) {
                // Medio de pago legible: "Visa - credito - 3 cuotas"
                $tipos = ['credit_card' => 'credito', 'debit_card' => 'debito', 'account_money' => 'dinero en cuenta',
                          'ticket' => 'efectivo', 'bank_transfer' => 'transferencia', 'prepaid_card' => 'prepaga'];
                $medio = ucfirst((string)($pago['payment_method_id'] ?? ''));
                $t = (string)($pago['payment_type_id'] ?? '');
                if ($t !== '') $medio .= ' - ' . ($tipos[$t] ?? $t);
                $cuotas = (int)($pago['installments'] ?? 1);
                if ($cuotas > 1) $medio .= " - $cuotas cuotas";
                $medio = mb_substr(trim($medio, ' -'), 0, 120);
                $stmt = $mysqli->prepare(
                    "UPDATE pedidos SET pagado=1, pagado_en=IFNULL(pagado_en, NOW()), mp_payment_id=?, pago_monto=?, mp_medio=?,
                            estado = IF(estado IN ('nuevo','visto','pendiente_pago'), 'confirmado', estado)
                     WHERE id=?"
                );
                $stmt->bind_param('sdsi', $pagoId, $monto, $medio, $pid);
                $stmt->execute();
            }
        }
        json_out(['ok' => true]);
        break;

    default:
        json_error('Accion desconocida.', 404);
}
