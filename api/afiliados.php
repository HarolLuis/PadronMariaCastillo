<?php
/**
 * API para Afiliados / Militantes (Padrón Electoral)
 */

require_once __DIR__ . '/db.php';

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];
$input = getJsonInput();

function validarRecintoYMesaOficial($db, $centro, $mesa) {
    $file = __DIR__ . '/recintos-alcarrizos.json';
    $catalogo = file_exists($file) ? (json_decode(file_get_contents($file), true) ?: []) : [];

    // Fusionar recintos/mesas agregados por administradores desde MySQL
    try {
        $stmtCfg = $db->prepare("SELECT valor FROM configuracion WHERE clave = 'recintos_custom_json'");
        $stmtCfg->execute();
        $rawCustom = $stmtCfg->fetchColumn();
        $custom = $rawCustom ? (json_decode($rawCustom, true) ?: []) : [];
        foreach ($custom as $cItem) {
            $merged = false;
            foreach ($catalogo as &$baseItem) {
                if (mb_strtolower(trim($baseItem['recinto']), 'UTF-8') === mb_strtolower(trim($cItem['recinto'] ?? ''), 'UTF-8')) {
                    $baseItem['mesas'] = array_values(array_unique(array_merge($baseItem['mesas'], $cItem['mesas'] ?? [])));
                    $merged = true;
                    break;
                }
            }
            unset($baseItem);
            if (!$merged && !empty($cItem['recinto'])) {
                $catalogo[] = $cItem;
            }
        }
    } catch (\Throwable $e) {}

    if (empty($catalogo)) return true;

    $centroNorm = mb_strtolower(trim($centro), 'UTF-8');
    $mesaNorm = strtoupper(preg_replace('/\s+/', '', trim($mesa)));
    $mesaNorm = preg_replace('/^(MESA|COLEGIO)\s*/i', '', $mesaNorm);

    foreach ($catalogo as $r) {
        if (mb_strtolower(trim($r['recinto']), 'UTF-8') === $centroNorm) {
            foreach ($r['mesas'] as $m) {
                if (strtoupper(trim($m)) === $mesaNorm) {
                    return true;
                }
            }
            return 'La mesa electoral "' . $mesa . '" no pertenece al recinto "' . $r['recinto'] . '" de Los Alcarrizos.';
        }
    }
    return 'El recinto electoral "' . $centro . '" no pertenece a los recintos oficiales de Los Alcarrizos. Solo se permiten personas de Los Alcarrizos.';
}

if ($method === 'GET') {
    $coordId = $_GET['coordId'] ?? '';
    if (!empty($coordId) && $coordId !== 'todos') {
        $stmt = $db->prepare("SELECT id, folio, cedula, nombre, telefono, centro_direccion AS centroDireccion, mesa_electoral AS mesaElectoral, coord_id AS coordId, mes, fecha FROM afiliados WHERE coord_id = ? ORDER BY id DESC");
        $stmt->execute([$coordId]);
    } else {
        $stmt = $db->query("SELECT id, folio, cedula, nombre, telefono, centro_direccion AS centroDireccion, mesa_electoral AS mesaElectoral, coord_id AS coordId, mes, fecha FROM afiliados ORDER BY id DESC");
    }
    $afiliados = $stmt->fetchAll();
    foreach ($afiliados as &$a) {
        $a['id'] = (int)$a['id'];
    }
    jsonResponse(['success' => true, 'data' => $afiliados]);
}

if ($method === 'POST') {
    $action = $input['action'] ?? 'create';

    if ($action === 'create') {
        $cedula = trim($input['cedula'] ?? '');
        $nombre = trim($input['nombre'] ?? '');
        $telefono = trim($input['telefono'] ?? '');
        $centroDireccion = trim($input['centroDireccion'] ?? '');
        $mesaElectoral = trim($input['mesaElectoral'] ?? '');
        $coordId = trim($input['coordId'] ?? '');
        $mes = trim($input['mes'] ?? 'Jun');
        $operador = trim($input['operador'] ?? 'Usuario');
        $operadorRol = trim($input['operadorRol'] ?? 'Coordinador');

        if (empty($cedula) || empty($nombre) || empty($coordId)) {
            jsonResponse(['success' => false, 'error' => 'Cédula, nombre y coordinador son obligatorios.'], 400);
        }

        // Validación oficial de Recinto y Mesa Electoral de Los Alcarrizos
        $valRecinto = validarRecintoYMesaOficial($db, $centroDireccion, $mesaElectoral);
        if ($valRecinto !== true) {
            jsonResponse(['success' => false, 'error' => $valRecinto], 400);
        }

        // Control de duplicidad por cédula normalizada
        $cedulaNorm = strtolower(preg_replace('/[^0-9a-zA-Z]/', '', $cedula));
        $stmtDup = $db->prepare("SELECT id, nombre, cedula FROM afiliados WHERE LOWER(REPLACE(REPLACE(REPLACE(TRIM(cedula), '-', ''), ' ', ''), '.', '')) = ? LIMIT 1");
        $stmtDup->execute([$cedulaNorm]);
        $dup = $stmtDup->fetch();
        if ($dup) {
            jsonResponse([
                'success' => false,
                'error' => "Esta persona ya está registrada en el padrón ({$dup['nombre']} · Cédula: {$dup['cedula']}). No se permite agregar una persona dos veces."
            ], 409);
        }

        // Generar Folio único
        $folio = 'PAD-' . date('Y') . '-' . rand(100, 999);
        $fecha = date('d/m/Y');

        $stmt = $db->prepare("INSERT INTO afiliados (folio, cedula, nombre, telefono, centro_direccion, mesa_electoral, coord_id, mes, fecha) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$folio, $cedula, $nombre, $telefono, $centroDireccion, $mesaElectoral, $coordId, $mes, $fecha]);
        $nuevoId = (int)$db->lastInsertId();

        registrarBitacora($db, $operador, $operadorRol, "Inscribió a: $nombre (Cédula: $cedula)");

        jsonResponse([
            'success' => true,
            'message' => 'Afiliado inscrito correctamente en la base de datos.',
            'data' => [
                'id' => $nuevoId,
                'folio' => $folio,
                'cedula' => $cedula,
                'nombre' => $nombre,
                'telefono' => $telefono,
                'centroDireccion' => $centroDireccion,
                'mesaElectoral' => $mesaElectoral,
                'coordId' => $coordId,
                'mes' => $mes,
                'fecha' => $fecha
            ]
        ], 201);
    }

    if ($action === 'update') {
        $id = (int)($input['id'] ?? 0);
        $cedula = trim($input['cedula'] ?? '');
        $nombre = trim($input['nombre'] ?? '');
        $telefono = trim($input['telefono'] ?? '');
        $centroDireccion = trim($input['centroDireccion'] ?? '');
        $mesaElectoral = trim($input['mesaElectoral'] ?? '');
        $coordId = trim($input['coordId'] ?? '');
        $mes = trim($input['mes'] ?? 'Jun');
        $operador = trim($input['operador'] ?? 'Usuario');
        $operadorRol = trim($input['operadorRol'] ?? 'Administrador');

        if ($id <= 0 || empty($cedula) || empty($nombre) || empty($coordId)) {
            jsonResponse(['success' => false, 'error' => 'Datos inválidos para actualizar.'], 400);
        }

        // Validación oficial de Recinto y Mesa Electoral de Los Alcarrizos
        $valRecinto = validarRecintoYMesaOficial($db, $centroDireccion, $mesaElectoral);
        if ($valRecinto !== true) {
            jsonResponse(['success' => false, 'error' => $valRecinto], 400);
        }

        // Control de duplicidad al editar (excluyendo el propio ID)
        $cedulaNorm = strtolower(preg_replace('/[^0-9a-zA-Z]/', '', $cedula));
        $stmtDup = $db->prepare("SELECT id, nombre, cedula FROM afiliados WHERE id <> ? AND LOWER(REPLACE(REPLACE(REPLACE(TRIM(cedula), '-', ''), ' ', ''), '.', '')) = ? LIMIT 1");
        $stmtDup->execute([$id, $cedulaNorm]);
        $dup = $stmtDup->fetch();
        if ($dup) {
            jsonResponse([
                'success' => false,
                'error' => "Ya existe otra persona registrada con esa cédula ({$dup['nombre']} · Cédula: {$dup['cedula']}). No se permiten duplicados."
            ], 409);
        }

        $stmt = $db->prepare("UPDATE afiliados SET cedula = ?, nombre = ?, telefono = ?, centro_direccion = ?, mesa_electoral = ?, coord_id = ?, mes = ? WHERE id = ?");
        $stmt->execute([$cedula, $nombre, $telefono, $centroDireccion, $mesaElectoral, $coordId, $mes, $id]);

        registrarBitacora($db, $operador, $operadorRol, "Modificó datos del afiliado ID #$id: $nombre");

        jsonResponse(['success' => true, 'message' => 'Datos del afiliado actualizados correctamente.']);
    }

    if ($action === 'delete') {
        $id = (int)($input['id'] ?? 0);
        $operador = trim($input['operador'] ?? 'Usuario');
        $operadorRol = trim($input['operadorRol'] ?? 'Administrador');

        if ($id <= 0) {
            jsonResponse(['success' => false, 'error' => 'ID inválido.'], 400);
        }

        // Obtener nombre para la bitácora
        $stmtGet = $db->prepare("SELECT nombre FROM afiliados WHERE id = ?");
        $stmtGet->execute([$id]);
        $nombre = $stmtGet->fetchColumn() ?: "ID #$id";

        $stmt = $db->prepare("DELETE FROM afiliados WHERE id = ?");
        $stmt->execute([$id]);

        registrarBitacora($db, $operador, $operadorRol, "Eliminó del padrón a: $nombre");

        jsonResponse(['success' => true, 'message' => 'Afiliado eliminado de la base de datos.']);
    }
}

jsonResponse(['success' => false, 'error' => 'Método no soportado.'], 405);
