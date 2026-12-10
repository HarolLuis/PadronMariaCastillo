<?php
/**
 * Bootstrap API: Carga rápida de estado inicial del sistema en una sola petición
 */

require_once __DIR__ . '/db.php';

$db = getDB();

try {
    // Migración transparente si aún no existen columnas
    try { $db->exec("ALTER TABLE `coordinadores` ADD COLUMN `tipo` VARCHAR(30) NOT NULL DEFAULT 'sectorial'"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE `coordinadores` ADD COLUMN `sectorial_id` VARCHAR(50) DEFAULT NULL"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE `coordinadores` ADD COLUMN `email` VARCHAR(150) DEFAULT ''"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE `usuarios` ADD COLUMN `telefono` VARCHAR(30) DEFAULT ''"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE `usuarios` ADD COLUMN `email` VARCHAR(150) DEFAULT ''"); } catch (Exception $e) {}

    // Migración única: iniciar todos los usuarios existentes con clave provisional 1234 y exigir personalización al entrar
    try {
        $stmtMig = $db->prepare("SELECT valor FROM configuracion WHERE clave = 'migracion_clave_inicial_1234_v1'");
        $stmtMig->execute();
        if (!$stmtMig->fetchColumn()) {
            $db->exec("UPDATE usuarios SET password = '1234', primer_login = 1, intentos_fallidos = 0, bloqueado = 0");
            $db->exec("INSERT INTO configuracion (clave, valor) VALUES ('migracion_clave_inicial_1234_v1', '1')");
        }
    } catch (Exception $e) {}

    // Asegurar perfiles ejecutivos principales y cuentas de acceso para todos los coordinadores activos (INSERT IGNORE no sobrescribe existentes)
    try {
        $stmtExec = $db->prepare("INSERT IGNORE INTO usuarios (id, username, aliases, nombre_completo, rol, rol_label, cedula, password, intentos_fallidos, bloqueado, primer_login) VALUES (?, ?, ?, ?, ?, ?, ?, '1234', 0, 0, 1)");
        $stmtExec->execute(['u_admin', 'Administrador', '["admin","administrador"]', 'Administrador General del Sistema', 'admin', 'Administrador', '001-1234567-8']);
        $stmtExec->execute(['u_directora', 'Directora Maria Castillo', '["directora","directora maria castillo","directora maría castillo","maria castillo","maría castillo","maria"]', 'Directora Maria Castillo', 'directora', 'Directora Maria Castillo', '001-4567890-2']);
        $stmtExec->execute(['u_campana', 'Robert Ritz M. Roque Rivas', '["robert","robert rivas","robert ritz","roque rivas","coordinador de campaña","campana"]', 'Robert Ritz M. Roque Rivas', 'campana', 'Coordinador de Campaña', '001-7788990-5']);

        $stmtAllC = $db->query("SELECT id, nombre, zona, cedula, telefono, email, tipo, es_admin FROM coordinadores WHERE activo = 1");
        $allC = $stmtAllC->fetchAll();
        $stmtChkU = $db->prepare("SELECT COUNT(*) FROM usuarios WHERE rol = ? OR id = ?");
        $stmtInsC = $db->prepare("INSERT IGNORE INTO usuarios (id, username, aliases, nombre_completo, rol, rol_label, cedula, telefono, email, password, intentos_fallidos, bloqueado, primer_login) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, '1234', 0, 0, 1)");
        foreach ($allC as $cRow) {
            $uidC = 'u_' . $cRow['id'];
            $stmtChkU->execute([$cRow['id'], $uidC]);
            if ((int)$stmtChkU->fetchColumn() === 0) {
                $rLbl = (($cRow['tipo'] ?? 'sectorial') === 'sectorial') ? (!empty($cRow['es_admin']) ? 'Coordinador Sectorial (Admin)' : 'Coordinador Sectorial') : 'Coordinador';
                $cedDig = preg_replace('/[^0-9]/', '', $cRow['cedula'] ?? '');
                $alJson = json_encode(array_values(array_unique(array_filter([strtolower($cRow['nombre']), strtolower($cRow['zona'] ?? ''), strtolower($cRow['cedula'] ?? ''), $cedDig, strtolower($cRow['email'] ?? ''), $cRow['id']]))), JSON_UNESCAPED_UNICODE);
                $stmtInsC->execute([$uidC, $cRow['nombre'], $alJson, $cRow['nombre'] . ' (' . $rLbl . ' ' . ($cRow['zona'] ?? '') . ')', $cRow['id'], $rLbl, $cRow['cedula'] ?? '', $cRow['telefono'] ?? '', $cRow['email'] ?? '']);
            }
        }
    } catch (Exception $e) {}

    // 1. Coordinadores
    $stmtCoords = $db->query("SELECT id, nombre, zona, cedula, telefono, email, tipo, sectorial_id AS sectorialId, es_admin AS esAdmin, activo FROM coordinadores WHERE activo = 1 ORDER BY nombre ASC");
    $coordsList = $stmtCoords->fetchAll();
    $coordinadores = [];
    foreach ($coordsList as $c) {
        $c['esAdmin'] = (bool)$c['esAdmin'];
        $c['tipo'] = !empty($c['tipo']) ? $c['tipo'] : 'sectorial';
        $c['sectorialId'] = $c['sectorialId'] ?? null;
        $c['email'] = $c['email'] ?? '';
        $coordinadores[$c['id']] = $c;
    }

    // 2. Usuarios
    $stmtUsers = $db->query("SELECT id, username, aliases, nombre_completo AS nombreCompleto, rol, rol_label AS rolLabel, cedula, telefono, email, password, intentos_fallidos AS intentosFallidos, bloqueado, primer_login AS primerLogin, ultimo_acceso AS ultimoAcceso FROM usuarios ORDER BY id ASC");
    $usersList = $stmtUsers->fetchAll();
    $usuarios = [];
    foreach ($usersList as $u) {
        $u['aliases'] = json_decode($u['aliases'] ?? '[]', true) ?: [];
        $u['intentosFallidos'] = (int)$u['intentosFallidos'];
        $u['bloqueado'] = (bool)$u['bloqueado'];
        $u['primerLogin'] = (bool)$u['primerLogin'];
        // Si el usuario es un coordinador que tiene esAdmin activo, reflejarlo
        if (isset($coordinadores[$u['rol']]) && $coordinadores[$u['rol']]['esAdmin']) {
            $u['esAdmin'] = true;
        }
        $usuarios[] = $u;
    }

    // 3. Afiliados
    $stmtAfiliados = $db->query("SELECT id, folio, cedula, nombre, telefono, centro_direccion AS centroDireccion, mesa_electoral AS mesaElectoral, coord_id AS coordId, mes, fecha FROM afiliados ORDER BY id DESC");
    $afiliados = $stmtAfiliados->fetchAll();
    foreach ($afiliados as &$a) {
        $a['id'] = (int)$a['id'];
    }
    unset($a);

    // 4. Reuniones
    $stmtReu = $db->query("SELECT id, titulo, fecha, hora, lugar, asistencia_json, notas_json FROM reuniones ORDER BY fecha DESC, id DESC");
    $reuList = $stmtReu->fetchAll();
    $reuniones = [];
    foreach ($reuList as $r) {
        $reuniones[] = [
            'id' => $r['id'],
            'titulo' => $r['titulo'],
            'fecha' => $r['fecha'],
            'hora' => $r['hora'] ?? '',
            'lugar' => $r['lugar'] ?? '',
            'asistencia' => json_decode($r['asistencia_json'] ?? '{}', true) ?: (object)[],
            'notas' => json_decode($r['notas_json'] ?? '{}', true) ?: (object)[]
        ];
    }

    // 5. Bitácora
    $stmtBit = $db->query("SELECT fecha_hora AS fechaHora, username, rol_label AS rolLabel, estado FROM bitacora ORDER BY id DESC LIMIT 100");
    $bitacora = $stmtBit->fetchAll();

    // 6. Configuración
    $stmtConfig = $db->query("SELECT clave, valor FROM configuracion");
    $configRows = $stmtConfig->fetchAll();
    $config = [];
    foreach ($configRows as $row) {
        $config[$row['clave']] = $row['valor'];
    }

    jsonResponse([
        'success' => true,
        'data' => [
            'coordinadores' => $coordinadores,
            'usuarios' => $usuarios,
            'afiliados' => $afiliados,
            'reuniones' => $reuniones,
            'bitacora' => $bitacora,
            'config' => $config
        ]
    ]);
} catch (Exception $e) {
    jsonResponse([
        'success' => false,
        'error' => 'Error al cargar datos del sistema: ' . $e->getMessage()
    ], 500);
}
