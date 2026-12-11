<?php
/**
 * API para agregar Sectores, Recintos y Mesas Electorales adicionales (Solo Administradores)
 * Almacenado en tabla `configuracion` clave `recintos_custom_json` para persistencia en MySQL.
 */

require_once __DIR__ . '/db.php';

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];
$input = getJsonInput();

if ($method === 'GET') {
    $stmt = $db->prepare("SELECT valor FROM configuracion WHERE clave = 'recintos_custom_json'");
    $stmt->execute();
    $raw = $stmt->fetchColumn();
    $list = $raw ? (json_decode($raw, true) ?: []) : [];
    jsonResponse(['success' => true, 'data' => $list]);
}

if ($method === 'POST') {
    $userId = trim($input['userId'] ?? '');
    $sector = trim($input['sector'] ?? '');
    $recinto = trim($input['recinto'] ?? '');
    $mesasRaw = $input['mesas'] ?? '';
    $operador = trim($input['operador'] ?? 'Administrador');
    $operadorRol = trim($input['operadorRol'] ?? 'Administrador');

    if (empty($userId)) {
        jsonResponse(['success' => false, 'error' => 'Debe iniciar sesión como administrador.'], 401);
    }

    // Verificar permiso de administrador en MySQL
    $stmtU = $db->prepare("SELECT id, rol, username FROM usuarios WHERE id = ?");
    $stmtU->execute([$userId]);
    $u = $stmtU->fetch();
    if (!$u) {
        jsonResponse(['success' => false, 'error' => 'Usuario no encontrado.'], 403);
    }
    $esAdmin = in_array(strtolower($u['rol'] ?? ''), ['admin', 'directora', 'campana']);
    if (!$esAdmin && strpos($u['rol'], 'coord_') === 0) {
        $stmtC = $db->prepare("SELECT es_admin FROM coordinadores WHERE id = ?");
        $stmtC->execute([$u['rol']]);
        $esAdmin = (bool)$stmtC->fetchColumn();
    }
    if (!$esAdmin) {
        jsonResponse(['success' => false, 'error' => 'Solo los administradores pueden crear sectores, recintos o mesas.'], 403);
    }

    if (empty($sector) || empty($recinto) || empty($mesasRaw)) {
        jsonResponse(['success' => false, 'error' => 'Sector, recinto electoral y mesa son obligatorios.'], 400);
    }

    // Normalizar lista de mesas
    $mesasArr = is_array($mesasRaw) ? $mesasRaw : explode(',', (string)$mesasRaw);
    $mesasLimpias = [];
    foreach ($mesasArr as $m) {
        $clean = strtoupper(preg_replace('/\s+/', '', trim($m)));
        $clean = preg_replace('/^(MESA|COLEGIO)/i', '', $clean);
        if ($clean !== '') $mesasLimpias[] = $clean;
    }
    $mesasLimpias = array_values(array_unique($mesasLimpias));
    if (empty($mesasLimpias)) {
        jsonResponse(['success' => false, 'error' => 'Ingrese al menos una mesa electoral válida.'], 400);
    }

    // Cargar catálogo custom existente
    $stmtCfg = $db->prepare("SELECT valor FROM configuracion WHERE clave = 'recintos_custom_json'");
    $stmtCfg->execute();
    $raw = $stmtCfg->fetchColumn();
    $custom = $raw ? (json_decode($raw, true) ?: []) : [];

    // Si ya existe en custom, fusionar mesas; si no, agregar nuevo registro
    $foundIdx = -1;
    foreach ($custom as $i => $item) {
        if (mb_strtolower(trim($item['recinto'] ?? ''), 'UTF-8') === mb_strtolower($recinto, 'UTF-8')) {
            $foundIdx = $i;
            break;
        }
    }

    if ($foundIdx >= 0) {
        $custom[$foundIdx]['sector'] = $sector;
        $custom[$foundIdx]['mesas'] = array_values(array_unique(array_merge($custom[$foundIdx]['mesas'] ?? [], $mesasLimpias)));
    } else {
        $custom[] = [
            'id' => 'custom_' . time() . '_' . mt_rand(10, 99),
            'recinto' => $recinto,
            'sector' => $sector,
            'encargado' => '',
            'mesas' => $mesasLimpias
        ];
    }

    $jsonOut = json_encode($custom, JSON_UNESCAPED_UNICODE);
    $stmtSave = $db->prepare("INSERT INTO configuracion (clave, valor) VALUES ('recintos_custom_json', ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)");
    $stmtSave->execute([$jsonOut]);

    registrarBitacora($db, $operador, $operadorRol, "Agregó al catálogo: $recinto ($sector) · Mesas: " . implode(', ', $mesasLimpias));

    jsonResponse([
        'success' => true,
        'message' => 'Sector, recinto y mesa agregados correctamente al catálogo oficial.',
        'data' => $custom,
        'added' => [
            'sector' => $sector,
            'recinto' => $recinto,
            'mesas' => $mesasLimpias
        ]
    ], 201);
}

jsonResponse(['success' => false, 'error' => 'Método no soportado.'], 405);
