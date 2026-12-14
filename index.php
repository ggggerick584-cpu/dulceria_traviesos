<?php
// ==========================================
// CONEXIÓN A LA BASE DE DATOS (XAMPP)
// ==========================================
$host = "127.0.0.1";
$user = "root";
$pass = "";
$dbname = "dulceria_traviesos";

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $user, $pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Error de conexión: " . $e->getMessage() . "<br>Asegúrate de haber creado la base de datos en phpMyAdmin.");
}

// ==========================================
// API (JAVASCRIPT <-> MYSQL)
// ==========================================
if (isset($_GET['api'])) {
    header('Content-Type: application/json');
    
    // 1. Inventario
    if ($_GET['api'] == 'get_inventario') {
        $stmt = $pdo->query("SELECT * FROM inventario ORDER BY categoria, producto");
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
        exit;
    }
    
    // 2. Ventas
    if ($_GET['api'] == 'vender') {
        $datos = json_decode(file_get_contents("php://input"), true);
        if (!$datos || empty($datos['carrito'])) { echo json_encode(["error" => "El carrito está vacío"]); exit; }
        try {
            $pdo->beginTransaction();
            $transaccion_id = "V-" . strtoupper(uniqid());
            $total_venta = 0;
            foreach ($datos['carrito'] as $item) {
                $stmt = $pdo->prepare("SELECT stock, p_venta, p_compra FROM inventario WHERE sku = ?");
                $stmt->execute([$item['sku']]);
                $prod = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$prod || $prod['stock'] < $item['cantidad']) throw new Exception("Stock insuficiente de: " . $item['producto']);
                
                $pdo->prepare("UPDATE inventario SET stock = stock - ? WHERE sku = ?")->execute([$item['cantidad'], $item['sku']]);
                $subtotal = $prod['p_venta'] * $item['cantidad'];
                $total_venta += $subtotal;
                $pdo->prepare("INSERT INTO ventas (transaccion_id, sku, producto, cantidad, total, p_compra) VALUES (?,?,?,?,?,?)")->execute([$transaccion_id, $item['sku'], $item['producto'], $item['cantidad'], $subtotal, $prod['p_compra']]);
            }
            $pdo->commit();
            echo json_encode(["success" => true, "folio" => $transaccion_id, "total" => $total_venta]);
        } catch (Exception $e) { $pdo->rollBack(); echo json_encode(["error" => $e->getMessage()]); }
        exit;
    }

    // 3. Compras
    if ($_GET['api'] == 'comprar') {
        $datos = json_decode(file_get_contents("php://input"), true);
        try {
            $pdo->beginTransaction();
            $folio = "C-" . strtoupper(uniqid());
            $prod = $pdo->prepare("SELECT producto, p_compra FROM inventario WHERE sku = ?");
            $prod->execute([$datos['sku']]);
            $producto = $prod->fetch(PDO::FETCH_ASSOC);

            $pdo->prepare("INSERT INTO compras (folio, proveedor, sku, producto, cantidad, costo) VALUES (?,?,?,?,?,?)")->execute([$folio, $datos['proveedor'], $datos['sku'], $producto['producto'], $datos['cantidad'], $producto['p_compra']]);
            $pdo->prepare("UPDATE inventario SET stock = stock + ? WHERE sku = ?")->execute([$datos['cantidad'], $datos['sku']]);
            $pdo->commit();
            echo json_encode(["success" => true]);
        } catch (Exception $e) { $pdo->rollBack(); echo json_encode(["error" => $e->getMessage()]); }
        exit;
    }

    // 4. Apartados (Guardar)
    if ($_GET['api'] == 'guardar_apartado') {
        $datos = json_decode(file_get_contents("php://input"), true);
        try {
            $pdo->beginTransaction();
            $folio = "AP-" . strtoupper(substr(uniqid(), -4));
            $prod = $pdo->prepare("SELECT producto, p_venta FROM inventario WHERE sku = ?");
            $prod->execute([$datos['sku']]);
            $producto = $prod->fetch(PDO::FETCH_ASSOC);
            $total = $producto['p_venta'] * $datos['cantidad'];

            $pdo->prepare("INSERT INTO apartados (folio, cliente, telefono, sku, producto, cantidad, anticipo, total, estado) VALUES (?,?,?,?,?,?,?,?, 'ACTIVO')")->execute([$folio, $datos['cliente'], $datos['telefono'], $datos['sku'], $producto['producto'], $datos['cantidad'], $datos['anticipo'], $total]);
            $pdo->prepare("UPDATE inventario SET stock = stock - ? WHERE sku = ?")->execute([$datos['cantidad'], $datos['sku']]);
            $pdo->commit();
            echo json_encode(["success" => true]);
        } catch (Exception $e) { $pdo->rollBack(); echo json_encode(["error" => $e->getMessage()]); }
        exit;
    }
    if ($_GET['api'] == 'get_apartados') {
        $stmt = $pdo->query("SELECT * FROM apartados WHERE estado = 'ACTIVO' ORDER BY fecha DESC");
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
        exit;
    }

    // 5. Corte de Caja
    if ($_GET['api'] == 'get_corte') {
        $hoy = date("Y-m-d");
        $stmt = $pdo->prepare("SELECT SUM(total) as ventas, SUM(cantidad * p_compra) as costos FROM ventas WHERE DATE(fecha) = ?");
        $stmt->execute([$hoy]);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);
        $ventas = $res['ventas'] ?? 0;
        $costos = $res['costos'] ?? 0;
        echo json_encode(["ventas" => $ventas, "costos" => $costos, "ganancia" => $ventas - $costos]);
        exit;
    }

    // 6. Historial
    if ($_GET['api'] == 'get_historial') {
        $stmt = $pdo->query("SELECT transaccion_id, fecha, producto, cantidad, total FROM ventas ORDER BY fecha DESC LIMIT 50");
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
        exit;
    }

    // 7. Admin (Agregar Producto)
    if ($_GET['api'] == 'agregar_producto') {
        $datos = json_decode(file_get_contents("php://input"), true);
        try {
            $stmt = $pdo->prepare("INSERT INTO inventario (sku, producto, categoria, marca, unidad, stock, stock_min, p_compra, p_venta) VALUES (?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE producto=?, stock=stock+?, p_compra=?, p_venta=?");
            $stmt->execute([
                $datos['sku'], $datos['producto'], $datos['categoria'], $datos['marca'], $datos['unidad'], 
                $datos['stock'], 5, $datos['p_compra'], $datos['p_venta'],
                $datos['producto'], $datos['stock'], $datos['p_compra'], $datos['p_venta']
            ]);
            echo json_encode(["success" => true]);
        } catch (Exception $e) { echo json_encode(["error" => "Error al guardar: " . $e->getMessage()]); }
        exit;
    }
}
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Dulcería Los Traviesos - Sistema</title>
    <link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@400;600;700&family=Grandstander:wght@700;800&display=swap" rel="stylesheet">
    <style>
        :root { --pri: #ff007f; --sec: #8e44ad; --ama: #ffeb3b; --txt: #3a1c5d; --bg: #fef2f4; --card: #ffffff; }
        body { margin:0; font-family:'Fredoka', sans-serif; background:var(--bg); color:var(--txt); display:flex; height:100vh; overflow:hidden; }
        
        /* SIDEBAR */
        .sidebar { width: 280px; background: #3a1c5d; color: white; display: flex; flex-direction: column; box-shadow: 4px 0 15px rgba(0,0,0,0.1); z-index: 10; overflow-y: auto; }
        .sidebar h1 { font-family:'Grandstander', cursive; color: var(--ama); text-align: center; padding: 20px 10px; margin: 0; font-size: 2rem; border-bottom: 2px dashed var(--pri); text-shadow: 2px 2px 0px var(--sec); }
        .menu-item { padding: 12px 20px; margin: 5px 15px; border-radius: 12px; cursor: pointer; font-weight: 600; transition: 0.3s; display: flex; align-items: center; gap: 10px; color: #f3e5f5; font-size: 0.95rem; }
        .menu-item:hover { background: #532883; color: white; }
        .menu-item.active { background: linear-gradient(90deg, var(--pri), #ff4081); color: white; box-shadow: 0 4px 10px rgba(255,0,127,0.4); }
        .status-box { margin: 20px 15px; background: #2ecc71; padding: 12px; border-radius: 12px; text-align: center; font-weight: bold; color: white; box-shadow: 0 4px 10px rgba(46,204,113,0.3); }

        /* MAIN CONTENT */
        .main-content { flex: 1; display: flex; flex-direction: column; overflow-y: auto; background: var(--bg); }
        .top-banner { background: linear-gradient(90deg, var(--pri) 0%, var(--sec) 100%); padding: 15px 30px; color: white; display: flex; justify-content: space-between; align-items: center; border-radius: 15px 15px 0 0; margin: 15px 30px 0 30px; box-shadow: 0 4px 15px rgba(255, 0, 127, 0.3); }
        .top-banner h2 { margin: 0; font-family:'Grandstander', cursive; font-size: 2rem; text-shadow: 2px 2px 0px var(--sec); }
        .top-banner p { margin: 5px 0 0 0; font-size: 0.9rem; color: #ffe0f0; }
        .hazard-bar { height: 10px; background: repeating-linear-gradient(45deg, var(--ama) 0 15px, var(--pri) 15px 30px, #00d2ff 30px 45px); margin: 0 30px 20px 30px; border-radius: 0 0 15px 15px; }
        
        .view-section { padding: 0 30px 30px 30px; display: none; }
        .view-section.active { display: block; }
        
        .card { background: var(--card); border-radius: 15px; padding: 25px; box-shadow: 0 4px 10px rgba(0,0,0,.05); border-top: 5px solid var(--pri); }
        h3 { color: var(--sec); font-family:'Grandstander', cursive; border-bottom: 2px solid var(--pri); padding-bottom: 10px; margin-top: 0; }
        
        /* TABLES */
        table { width:100%; border-collapse:collapse; margin-top: 15px; }
        th, td { padding: 12px; text-align: left; border-bottom: 1px solid #eee; font-size: 0.95rem; }
        th { background: var(--sec); color: white; font-weight: 600; }
        tr:nth-child(even) { background: #fbf0f8; }
        .agotado { background:#f8d7da !important; color:#842029; font-weight:bold; }
        .bajo { background:#fff3cd !important; color:#664d03; font-weight:bold; }
        .normal { background:#d1e7dd !important; color:#0f5132; font-weight:bold; }
        
        /* FORMS */
        select, input { width:100%; padding:12px; margin-bottom:15px; border:2px solid var(--pri); border-radius:10px; font-family:'Fredoka'; box-sizing:border-box; outline: none; font-size: 1rem; background: #fff; }
        button { background: linear-gradient(90deg, var(--pri), #ff4081); color:#fff; border:none; padding:14px; border-radius:20px; font-weight:bold; cursor:pointer; width:100%; transition:.2s; font-size:1rem; box-shadow: 0 4px 10px rgba(255,0,127,0.3); }
        button:hover { transform: translateY(-2px); box-shadow: 0 6px 15px rgba(255,0,127,0.4); }
        button.vaciar { background: #e74c3c; box-shadow: 0 4px 10px rgba(231,76,60,0.3); margin-top:10px; }
        
        .total { font-size:1.8rem; text-align:right; color:var(--pri); font-weight:bold; margin:20px 0; font-family: 'Grandstander'; }
        
        /* MÉTRICAS CORTE DE CAJA */
        .metrics { display: flex; gap: 20px; margin-top: 20px; }
        .metric-box { background: #fff; border-left: 5px solid var(--pri); padding: 20px; border-radius: 10px; flex: 1; box-shadow: 0 2px 5px rgba(0,0,0,0.05); }
        .metric-box h4 { margin: 0 0 10px 0; color: #666; font-size: 0.9rem; text-transform: uppercase; }
        .metric-box .value { font-size: 1.8rem; font-weight: bold; color: var(--sec); font-family: 'Grandstander'; }
        
        .grid-ventas, .grid-admin { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        .alerta { padding:12px; border-radius:10px; margin-bottom:15px; display:none; font-weight:bold; text-align: center; }

        /* MODAL DEL TICKET */
        .modal-ticket { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); display: none; justify-content: center; align-items: center; z-index: 1000; }
        .modal-content { background: #fff; padding: 20px; border-radius: 10px; box-shadow: 0 4px 15px rgba(0,0,0,0.2); text-align: center; width: 350px; max-width: 90%; }
        .modal-content .ticket { border: 2px dashed #000; padding: 20px; font-family: monospace; text-align: left; margin-bottom: 20px; }
        .modal-content h3 { color: var(--pri); text-align: center; border: none; margin-top:0; }
        .botones-modal { display: flex; gap: 10px; }

        /* REGLAS DE IMPRESIÓN */
        @media print {
            body * { visibility: hidden; }
            .modal-ticket, .modal-ticket * { visibility: visible; }
            .modal-ticket { position: absolute; left: 0; top: 0; width: 100%; height: auto; background: none; }
            .modal-content { box-shadow: none; width: 100%; max-width: 80mm; }
            .modal-content .ticket { border: none; }
            .botones-modal { display: none; }
        }
    </style>
</head>
<body>

    <!-- SIDEBAR -->
    <div class="sidebar">
        <h1>🍭 LOS TRAVIESOS</h1>
        <div class="menu-item active" onclick="mostrarVista('vista-inventario', this)">📦 Dulce Inventario</div>
        <div class="menu-item" onclick="mostrarVista('vista-ventas', this)">🛒 Punto de Venta</div>
        <div class="menu-item" onclick="mostrarVista('vista-compras', this)">🚚 Compras a Proveedor</div>
        <div class="menu-item" onclick="mostrarVista('vista-apartados', this)">📝 Apartados de Dulces</div>
        <div class="menu-item" onclick="mostrarVista('vista-corte', this)">📊 Corte de Caja</div>
        <div class="menu-item" onclick="mostrarVista('vista-historial', this)">📉 Historial</div>
        <div class="menu-item" onclick="mostrarVista('vista-admin', this)">🛠 Admin Dulcería</div>
        <div class="status-box">✅ ¡Dulcería surtida!</div>
    </div>

    <!-- MAIN CONTENT -->
    <div class="main-content">
        <div class="top-banner">
            <div>
                <h2>🍬 DULCERÍA LOS TRAVIESOS 🍭</h2>
                <p>¡La diversión más dulce para todos!</p>
            </div>
            <div style="text-align:right;">
                <b>SAN MATEO TEQUIXQUIAC</b><br>Punto de venta dulce
            </div>
        </div>
        <div class="hazard-bar"></div>

        <!-- VISTA 1: INVENTARIO -->
        <div id="vista-inventario" class="view-section active">
            <div class="card">
                <h3>Inventario de Golosinas y Dulces</h3>
                <div style="max-height: 600px; overflow-y: auto;">
                    <table>
                        <thead><tr><th>SKU</th><th>Producto</th><th>Categoría</th><th>Marca</th><th>Unidad</th><th>Stock</th><th>Costo</th><th>Precio</th></tr></thead>
                        <tbody id="tabla-inventario"></tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- VISTA 2: PUNTO DE VENTA -->
        <div id="vista-ventas" class="view-section">
            <div class="grid-ventas">
                <div class="card">
                    <h3>Selección de Golosinas</h3>
                    <div id="alerta" class="alerta"></div>
                    <label>Categoría</label>
                    <select id="select-categoria" onchange="filtrarProductos()"></select>
                    <label>Producto Dulce</label>
                    <select id="select-producto" onchange="actualizarPrecio()"></select>
                    <label>Cantidad</label>
                    <input type="number" id="input-cantidad" value="1" min="1">
                    <button onclick="agregarAlCarrito()">➕ Agregar al Carrito Dulce</button>
                </div>
                
                <div class="card">
                    <h3>Resumen de la Venta</h3>
                    <table style="margin-bottom:10px;">
                        <thead><tr><th>Producto</th><th>Cant</th><th>Subtotal</th></tr></thead>
                        <tbody id="tabla-carrito"><tr><td colspan="3" style="text-align:center; color:#999;">El carrito está vacío</td></tr></tbody>
                    </table>
                    <div class="total" id="total-venta">Total: $0.00</div>
                    <button onclick="finalizarVenta()" style="background:#2ecc71;">✅ Cobrar e Imprimir</button>
                    <button class="vaciar" onclick="vaciarCarrito()">🗑️ Vaciar Carrito</button>
                </div>
            </div>
        </div>

        <!-- VISTA 3: COMPRAS A PROVEEDOR -->
        <div id="vista-compras" class="view-section">
            <div class="card">
                <h3>🚚 Surtido y Compras a Proveedores</h3>
                <div id="alerta-compra" class="alerta"></div>
                <div class="grid-admin" style="grid-template-columns: 1fr 1fr;">
                    <div>
                        <label>Proveedor</label>
                        <input type="text" id="compra-proveedor" placeholder="Ej. Sabritas">
                        <label>Producto a Surtir</label>
                        <select id="compra-producto"></select>
                    </div>
                    <div>
                        <label>Cantidad</label>
                        <input type="number" id="compra-cantidad" value="10" min="1">
                        <label>Costo (Automático)</label>
                        <input type="number" step="0.01" id="compra-costo" disabled style="background:#eee;">
                    </div>
                </div>
                <button onclick="guardarCompra()" style="background:linear-gradient(90deg, #27ae60, #2ecc71);">📦 Registrar Entrada al Inventario</button>
            </div>
        </div>

        <!-- VISTA 4: APARTADOS -->
        <div id="vista-apartados" class="view-section">
            <div class="card">
                <h3>📝 Apartados de Dulces</h3>
                <div id="alerta-apartado" class="alerta"></div>
                <div class="grid-admin">
                    <div>
                        <label>Nombre del Cliente</label>
                        <input type="text" id="ap-cliente" placeholder="Nombre completo">
                        <label>Teléfono</label>
                        <input type="text" id="ap-telefono" placeholder="Teléfono de contacto">
                        <label>Producto a Apartar</label>
                        <select id="ap-producto"></select>
                    </div>
                    <div>
                        <label>Cantidad</label>
                        <input type="number" id="ap-cantidad" value="1" min="1">
                        <label>Anticipo ($)</label>
                        <input type="number" step="0.01" id="ap-anticipo" value="0.00">
                    </div>
                </div>
                <button onclick="guardarApartado()">💾 Guardar Apartado</button>

                <h3 style="margin-top:30px;">Apartados Activos</h3>
                <table>
                    <thead><tr><th>Folio</th><th>Cliente</th><th>Producto</th><th>Total</th><th>Anticipo</th></tr></thead>
                    <tbody id="tabla-apartados"></tbody>
                </table>
            </div>
        </div>

        <!-- VISTA 5: CORTE DE CAJA -->
        <div id="vista-corte" class="view-section">
            <div class="card">
                <h3>📊 Corte de Caja (Hoy)</h3>
                <div class="metrics">
                    <div class="metric-box">
                        <h4>Ventas Totales</h4>
                        <div class="value" id="corte-ventas">$0.00</div>
                    </div>
                    <div class="metric-box" style="border-left-color: #e74c3c;">
                        <h4>Costo de Dulces</h4>
                        <div class="value" id="corte-costos" style="color: #e74c3c;">$0.00</div>
                    </div>
                    <div class="metric-box" style="border-left-color: #2ecc71;">
                        <h4>Ganancia Neta</h4>
                        <div class="value" id="corte-ganancia" style="color: #2ecc71;">$0.00</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- VISTA 6: HISTORIAL -->
        <div id="vista-historial" class="view-section">
            <div class="card">
                <h3>Historial de Ventas</h3>
                <table>
                    <thead><tr><th>Folio</th><th>Fecha</th><th>Producto</th><th>Cantidad</th><th>Total</th></tr></thead>
                    <tbody id="tabla-historial"></tbody>
                </table>
            </div>
        </div>

        <!-- VISTA 7: ADMINISTRACIÓN (MEJORADA) -->
        <div id="vista-admin" class="view-section">
            <div class="card">
                <h3>🛠 Registrar Nuevo Dulce Fácilmente</h3>
                <p style="color:#666; margin-bottom: 20px;">Solo llena los datos, el SKU y el Precio de Venta se calculan automáticamente.</p>
                
                <div id="alerta-admin" class="alerta"></div>
                
                <div class="grid-admin">
                    <div>
                        <label>Nombre del Producto</label>
                        <input type="text" id="add-producto" placeholder="Ej. Paleta de Caramelo">
                        
                        <label>Categoría</label>
                        <select id="add-categoria" onchange="generarSKU()">
                            <option value="Chocolates">Chocolates</option>
                            <option value="Paletas">Paletas</option>
                            <option value="Gomitas y Caramelos">Gomitas y Caramelos</option>
                            <option value="Botanas y Frituras">Botanas y Frituras</option>
                            <option value="Mazapanes y Tradicionales">Mazapanes y Tradicionales</option>
                            <option value="Bebidas y Refrescos">Bebidas y Refrescos</option>
                            <option value="Piñatas y Fiestas">Piñatas y Fiestas</option>
                        </select>
                        
                        <label>Marca</label>
                        <input type="text" id="add-marca" placeholder="Ej. Ricolino">
                        
                        <label>Unidad</label>
                        <select id="add-unidad">
                            <option value="Pieza">Pieza</option>
                            <option value="Caja">Caja</option>
                            <option value="Bolsa">Bolsa</option>
                            <option value="Paquete">Paquete</option>
                        </select>
                    </div>
                    <div>
                        <label>SKU (Se genera automático, pero puedes editarlo)</label>
                        <input type="text" id="add-sku" placeholder="Ej. PAL-011" readonly style="background:#f0f0f0; font-weight:bold; color:var(--sec);">
                        
                        <label>Stock Inicial</label>
                        <input type="number" id="add-stock" value="10">
                        
                        <label>Costo de Compra ($)</label>
                        <input type="number" step="0.01" id="add-p_compra" value="5.00" oninput="calcularPrecioVenta()">
                        
                        <label>Precio de Venta ($) - Sugerido</label>
                        <input type="number" step="0.01" id="add-p_venta" value="10.00" readonly style="background:#e8f5e9; font-weight:bold; color:#2ecc71;">
                    </div>
                </div>
                <button onclick="guardarProducto()" style="background:linear-gradient(90deg, #2980b9, #3498db);">💾 Guardar Producto en MySQL</button>
            </div>
        </div>

    </div>

    <!-- MODAL DEL TICKET -->
    <div id="modal-ticket" class="modal-ticket">
        <div class="modal-content">
            <div class="ticket">
                <h3>LOS TRAVIESOS</h3>
                <div style="text-align:center; font-size:12px; margin-bottom:15px;">¡Gracias por su compra!</div>
                <div id="ticket-detalle"></div>
                <hr style="border-top:1px dashed #ff007f;">
                <div style="text-align:right; font-weight:bold; font-size:1.2rem;" id="ticket-total"></div>
            </div>
            <div class="botones-modal">
                <button onclick="window.print()" style="background:#000; color:#fff;">🖨️ Imprimir</button>
                <button onclick="cerrarTicket()" style="background:#e74c3c;">✖️ Cerrar</button>
            </div>
        </div>
    </div>

    <script>
        let inventario = [];
        let carrito = [];
        let categorias = [];

        // NAVEGACIÓN Y CARGAS
        function mostrarVista(id, el) {
            document.querySelectorAll('.view-section').forEach(v => v.classList.remove('active'));
            document.querySelectorAll('.menu-item').forEach(m => m.classList.remove('active'));
            document.getElementById(id).classList.add('active');
            el.classList.add('active');
            
            if(id === 'vista-historial') cargarHistorial();
            if(id === 'vista-corte') cargarCorteCaja();
            if(id === 'vista-compras') llenarSelectCompras();
            if(id === 'vista-apartados') cargarApartados();
        }

        async function cargarInventario() {
            const res = await fetch('?api=get_inventario');
            inventario = await res.json();
            
            const tbody = document.getElementById('tabla-inventario');
            const selectCat = document.getElementById('select-categoria');
            const apProducto = document.getElementById('ap-producto');
            tbody.innerHTML = '';
            
            categorias = [...new Set(inventario.map(p => p.categoria))].sort();
            selectCat.innerHTML = '<option value="">Todas</option>';
            categorias.forEach(c => { selectCat.innerHTML += `<option value="${c}">${c}</option>`; });

            apProducto.innerHTML = '';
            inventario.forEach(p => {
                let clase = p.stock <= 0 ? 'agotado' : (p.stock <= p.stock_min ? 'bajo' : 'normal');
                tbody.innerHTML += `<tr>
                    <td>${p.sku}</td><td>${p.producto}</td><td>${p.categoria}</td><td>${p.marca}</td><td>${p.unidad}</td>
                    <td class="${clase}">${p.stock}</td><td>$${parseFloat(p.p_compra).toFixed(2)}</td><td>$${parseFloat(p.p_venta).toFixed(2)}</td>
                </tr>`;
                if(p.stock > 0) apProducto.innerHTML += `<option value="${p.sku}">${p.producto} (Stock: ${p.stock})</option>`;
            });
            filtrarProductos();
        }

        // VENTAS
        function filtrarProductos() {
            const cat = document.getElementById('select-categoria').value;
            const selectProd = document.getElementById('select-producto');
            selectProd.innerHTML = '<option value="">-- Selecciona --</option>';
            const filtrados = cat ? inventario.filter(p => p.categoria === cat) : inventario;
            filtrados.forEach(p => {
                if (p.stock > 0) selectProd.innerHTML += `<option value="${p.sku}">${p.producto} (Stock: ${p.stock})</option>`;
            });
        }
        function actualizarPrecio() {
            const sku = document.getElementById('select-producto').value;
            const prod = inventario.find(p => p.sku === sku);
            if (prod) document.getElementById('input-cantidad').max = prod.stock;
        }
        function agregarAlCarrito() {
            const sku = document.getElementById('select-producto').value;
            const cant = parseInt(document.getElementById('input-cantidad').value);
            const prod = inventario.find(p => p.sku === sku);
            if (!prod || cant < 1) return mostrarAlerta("Selecciona un producto válido", "error");
            if (cant > prod.stock) return mostrarAlerta("No hay suficiente stock", "error");

            const existente = carrito.find(i => i.sku === sku);
            if (existente) {
                if (existente.cantidad + cant > prod.stock) return mostrarAlerta("Excede el stock disponible", "error");
                existente.cantidad += cant;
            } else {
                carrito.push({ sku, producto: prod.producto, precio: parseFloat(prod.p_venta), cantidad: cant });
            }
            renderizarCarrito();
        }
        function renderizarCarrito() {
            const tbody = document.getElementById('tabla-carrito');
            tbody.innerHTML = '';
            let total = 0;
            if (carrito.length === 0) {
                tbody.innerHTML = '<tr><td colspan="3" style="text-align:center; color:#999;">El carrito está vacío</td></tr>';
            } else {
                carrito.forEach((item) => {
                    const subtotal = item.precio * item.cantidad;
                    total += subtotal;
                    tbody.innerHTML += `<tr><td>${item.producto}</td><td>${item.cantidad}</td><td>$${subtotal.toFixed(2)}</td></tr>`;
                });
            }
            document.getElementById('total-venta').innerText = `Total: $${total.toFixed(2)}`;
        }
        function vaciarCarrito() {
            carrito = [];
            renderizarCarrito();
        }

        // TICKET (MODAL)
        function mostrarTicket(folio, total, items) {
            let ticketHtml = `<div style="text-align:center;font-size:12px;">Folio: ${folio}<br>Fecha: ${new Date().toLocaleString()}</div><br>`;
            items.forEach(i => {
                ticketHtml += `<div style="display:flex;justify-content:space-between;">
                    <span>${i.cantidad}x ${i.producto}</span>
                    <span>$${(i.precio * i.cantidad).toFixed(2)}</span>
                </div>`;
            });
            document.getElementById('ticket-detalle').innerHTML = ticketHtml;
            document.getElementById('ticket-total').innerText = `TOTAL: $${parseFloat(total).toFixed(2)}`;
            document.getElementById('modal-ticket').style.display = 'flex';
        }
        function cerrarTicket() {
            document.getElementById('modal-ticket').style.display = 'none';
        }

        async function finalizarVenta() {
            if (carrito.length === 0) return mostrarAlerta("El carrito está vacío", "error");
            const itemsVendidos = [...carrito];
            
            const res = await fetch('?api=vender', {
                method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ carrito })
            });
            const data = await res.json();
            
            if (data.error) {
                mostrarAlerta(data.error, "error");
            } else {
                mostrarAlerta("¡Venta exitosa!", "success");
                mostrarTicket(data.folio, data.total, itemsVendidos);
                carrito = [];
                renderizarCarrito();
                cargarInventario();
            }
        }

        // COMPRAS
        function llenarSelectCompras() {
            const select = document.getElementById('compra-producto');
            select.innerHTML = '';
            inventario.forEach(p => {
                select.innerHTML += `<option value="${p.sku}">${p.producto} (Stock: ${p.stock})</option>`;
            });
            actualizarCostoCompra();
            select.onchange = actualizarCostoCompra;
        }
        function actualizarCostoCompra() {
            const sku = document.getElementById('compra-producto').value;
            const prod = inventario.find(p => p.sku === sku);
            if (prod) document.getElementById('compra-costo').value = prod.p_compra;
        }
        async function guardarCompra() {
            const sku = document.getElementById('compra-producto').value;
            const cantidad = parseInt(document.getElementById('compra-cantidad').value);
            const proveedor = document.getElementById('compra-proveedor').value.trim() || "General";
            if(cantidad < 1) return mostrarAlerta("Cantidad inválida", "error", "alerta-compra");

            const res = await fetch('?api=comprar', {
                method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ sku, cantidad, proveedor })
            });
            const data = await res.json();
            if(data.error) {
                mostrarAlerta(data.error, "error", "alerta-compra");
            } else {
                mostrarAlerta("¡Stock actualizado y compra registrada!", "success", "alerta-compra");
                await cargarInventario();
                llenarSelectCompras();
            }
        }

        // APARTADOS
        async function guardarApartado() {
            const cliente = document.getElementById('ap-cliente').value.trim();
            const telefono = document.getElementById('ap-telefono').value.trim();
            const sku = document.getElementById('ap-producto').value;
            const cantidad = parseInt(document.getElementById('ap-cantidad').value);
            const anticipo = parseFloat(document.getElementById('ap-anticipo').value);

            if(!cliente) return mostrarAlerta("Ingresa el nombre del cliente", "error", "alerta-apartado");

            const res = await fetch('?api=guardar_apartado', {
                method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ cliente, telefono, sku, cantidad, anticipo })
            });
            const data = await res.json();
            if(data.error) {
                mostrarAlerta(data.error, "error", "alerta-apartado");
            } else {
                mostrarAlerta("¡Apartado guardado exitosamente!", "success", "alerta-apartado");
                cargarApartados();
                cargarInventario();
            }
        }
        async function cargarApartados() {
            const res = await fetch('?api=get_apartados');
            const apartados = await res.json();
            const tbody = document.getElementById('tabla-apartados');
            tbody.innerHTML = '';
            if(apartados.length === 0) {
                tbody.innerHTML = '<tr><td colspan="5" style="text-align:center; color:#999;">No hay apartados activos.</td></tr>';
                return;
            }
            apartados.forEach(a => {
                tbody.innerHTML += `<tr><td>${a.folio}</td><td>${a.cliente}</td><td>${a.producto}</td><td>$${parseFloat(a.total).toFixed(2)}</td><td>$${parseFloat(a.anticipo).toFixed(2)}</td></tr>`;
            });
        }

        // CORTE E HISTORIAL
        async function cargarCorteCaja() {
            const res = await fetch('?api=get_corte');
            const data = await res.json();
            document.getElementById('corte-ventas').innerText = `$${parseFloat(data.ventas).toFixed(2)}`;
            document.getElementById('corte-costos').innerText = `$${parseFloat(data.costos).toFixed(2)}`;
            document.getElementById('corte-ganancia').innerText = `$${parseFloat(data.ganancia).toFixed(2)}`;
        }
        async function cargarHistorial() {
            const res = await fetch('?api=get_historial');
            const historial = await res.json();
            const tbody = document.getElementById('tabla-historial');
            tbody.innerHTML = '';
            if(historial.length === 0) {
                tbody.innerHTML = '<tr><td colspan="5" style="text-align:center; color:#999;">No hay ventas registradas.</td></tr>';
                return;
            }
            historial.forEach(v => {
                tbody.innerHTML += `<tr><td>${v.transaccion_id}</td><td>${v.fecha}</td><td>${v.producto}</td><td>${v.cantidad}</td><td>$${parseFloat(v.total).toFixed(2)}</td></tr>`;
            });
        }

        // ADMIN (SKU y Precio Automáticos)
        function generarSKU() {
            const cat = document.getElementById('add-categoria').value;
            let prefijo = "GEN";
            if(cat === "Chocolates") prefijo = "CHO";
            else if(cat === "Paletas") prefijo = "PAL";
            else if(cat === "Gomitas y Caramelos") prefijo = "GOM";
            else if(cat === "Botanas y Frituras") prefijo = "BOT";
            else if(cat === "Mazapanes y Tradicionales") prefijo = "MAZ";
            else if(cat === "Bebidas y Refrescos") prefijo = "BEB";
            else if(cat === "Piñatas y Fiestas") prefijo = "PIÑ";
            
            // Contar cuántos productos hay de esa categoría para asignar el siguiente número
            const count = inventario.filter(p => p.categoria === cat).length + 1;
            const num = String(count).padStart(3, '0');
            document.getElementById('add-sku').value = `${prefijo}-${num}`;
        }

        function calcularPrecioVenta() {
            const costo = parseFloat(document.getElementById('add-p_compra').value) || 0;
            // Margen de ganancia del 40% (puedes ajustarlo)
            const precioVenta = Math.ceil(costo * 1.40);
            document.getElementById('add-p_venta').value = precioVenta.toFixed(2);
        }

        async function guardarProducto() {
            const sku = document.getElementById('add-sku').value.trim();
            const producto = document.getElementById('add-producto').value.trim();
            const categoria = document.getElementById('add-categoria').value;
            if(!producto) return mostrarAlerta("El Nombre del producto es obligatorio", "error", "alerta-admin");

            const datos = {
                sku: sku, producto: producto,
                categoria: categoria,
                marca: document.getElementById('add-marca').value.trim() || "Genérica",
                unidad: document.getElementById('add-unidad').value,
                stock: parseInt(document.getElementById('add-stock').value) || 0,
                p_compra: parseFloat(document.getElementById('add-p_compra').value) || 0,
                p_venta: parseFloat(document.getElementById('add-p_venta').value) || 0
            };

            const res = await fetch('?api=agregar_producto', {
                method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(datos)
            });
            const data = await res.json();
            if(data.error) {
                mostrarAlerta(data.error, "error", "alerta-admin");
            } else {
                mostrarAlerta("¡Producto guardado en MySQL!", "success", "alerta-admin");
                document.getElementById('add-producto').value = "";
                document.getElementById('add-p_compra').value = "5.00";
                cargarInventario(); // Recargar para actualizar los SKUs
                generarSKU(); // Regenerar SKU
            }
        }

        // UTILERIA
        function mostrarAlerta(msg, tipo, id = 'alerta') {
            const alerta = document.getElementById(id);
            alerta.innerText = msg;
            alerta.style.display = 'block';
            alerta.style.background = tipo === 'error' ? '#f8d7da' : '#d1e7dd';
            alerta.style.color = tipo === 'error' ? '#842029' : '#0f5132';
            setTimeout(() => alerta.style.display = 'none', 4000);
        }

        window.onload = () => {
            cargarInventario();
            generarSKU(); // Inicia con SKU CHO-011 por defecto
        };
    </script>
</body>
</html>