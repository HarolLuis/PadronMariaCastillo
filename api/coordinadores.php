<?php
/**
 * API para Coordinadores Territoriales (Sectoriales y Operativos)
 */

require_once __DIR__ . '/db.php';

$db = getDB();

// Migración transparente de columnas si aún no existen en la base de datos
try {
    $db->exec("ALTER TABLE `coordinadores` ADD COLUMN `tipo` VARCHAR(30) NOT NULL DEFAULT 'sectorial'");
} catch (Exception $e) {}
try {
    $db->exec("ALTER TABLE `coordinadores` ADD COLUMN `sectorial_id` VARCHAR(50) DEFAULT NULL");
} catch (Exception $e) {}
try {
    $db->exec("ALTER TABLE `coordinadores` ADD COLUMN `email` VARCHAR(150) DEFAULT ''");
} catch (Exception $e) {}
try {
    $db->exec("ALTER TABLE `usuarios` ADD COLUMN `telefono` VARCHAR(30) DEFAULT ''");
} catch (Exception $e) {}
try {
    $db->exec("ALTER TABLE `usuarios` ADD COLUMN `email` VARCHAR(150) DEFAULT ''");
} catch (Exception $e) {}

$method = $_SERVER['REQUEST_METHOD'];
$input = getJsonInput();

if ($method === 'GET') {
    $stmt = $db->query("SELECT id, nombre, zona, cedula, telefono, email, tipo, sectorial_id AS sectorialId, es_admin AS esAdmin, activo FROM coordinadores WHERE activo = 1 ORDER BY nombre ASC");
    $list = $stmt->fetchAll();
    $coords = [];
    foreach ($list as $c) {
        $c['esAdmin'] = (bool)$c['esAdmin'];
        $c['tipo'] = !empty($c['tipo']) ? $c['tipo'] : 'sectorial';
        $c['sectorialId'] = $c['sectorialId'] ?? null;
        $coords[$c['id']] = $c;
    }
    jsonResponse(['success' => true, 'data' => $coords]);
}

if ($method === 'POST') {
    $action = $input['action'] ?? 'create';

    try {
        // 1. CREAR COORDINADOR (Sectorial u Operativo)
        if ($action === 'create') {
            $nombre = trim($input['nombre'] ?? '');
            $zona = trim($input['zona'] ?? '');
            $cedula = trim($input['cedula'] ?? '');
            $telefono = trim($input['telefono'] ?? '');
            $email = trim($input['email'] ?? '');
            $tipo = trim($input['tipo'] ?? 'sectorial'); // 'sectorial' o 'operativo'
            $sectorialId = !empty($input['sectorialId']) ? trim($input['sectorialId']) : null;
            $esAdmin = !empty($input['esAdmin']) ? 1 : 0;
            $operador = trim($input['operador'] ?? 'Administración');
            $operadorRol = trim($input['operadorRol'] ?? 'Administrador');

            if (empty($nombre) || empty($zona) || empty($cedula)) {
                jsonResponse(['success' => false, 'error' => 'Nombre, zona territorial y cédula son obligatorios.'], 400);
            }

            $clientId = trim($input['id'] ?? '');
            if (!empty($clientId) && preg_match('/^coord_[a-zA-Z0-9_]+$/', $clientId)) {
                $id = $clientId;
            } else {
                $id = 'coord_' . time() . '_' . mt_rand(100, 999);
            }

            // Verificar que el ID no exista ya
            $chkId = $db->prepare("SELECT COUNT(*) FROM coordinadores WHERE id = ?");
            $chkId->execute([$id]);
            if ((int)$chkId->fetchColumn() > 0) {
                $id = 'coord_' . time() . '_' . mt_rand(1000, 9999);
            }

            $rolLabel = ($tipo === 'sectorial') ? ($esAdmin ? 'Coordinador Sectorial (Admin)' : 'Coordinador Sectorial') : 'Coordinador';
            $subtitulo = ($tipo === 'sectorial') ? "$nombre (Coord. Sectorial $zona)" : "$nombre (Coord. Equipo $zona)";

            // 1. Insertar coordinador
            $stmt = $db->prepare("INSERT INTO coordinadores (id, nombre, zona, cedula, telefono, email, tipo, sectorial_id, es_admin, activo) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)");
            $stmt->execute([$id, $nombre, $zona, $cedula, $telefono, $email, $tipo, $sectorialId, $esAdmin]);

            // 2. Crear usuario correspondiente evitando colisión de username UNIQUE
            $userId = 'u_' . $id;
            $passDefault = trim($input['passDefault'] ?? '1234') ?: '1234';
            $usernameFinal = $nombre;
            $chkU = $db->prepare("SELECT COUNT(*) FROM usuarios WHERE username = ?");
            $chkU->execute([$usernameFinal]);
            if ((int)$chkU->fetchColumn() > 0) {
                $usernameFinal = "$nombre ($zona)";
                $chkU->execute([$usernameFinal]);
                if ((int)$chkU->fetchColumn() > 0) {
                    $usernameFinal = "$nombre ($id)";
                }
            }

            $cedulaDigits = preg_replace('/[^0-9]/', '', $cedula);
            $aliases = json_encode(array_values(array_unique(array_filter([
                strtolower($nombre), strtolower($usernameFinal), strtolower($zona), strtolower($cedula), $cedulaDigits, strtolower($email), $id
            ]))), JSON_UNESCAPED_UNICODE);

            $stmtUser = $db->prepare("INSERT INTO usuarios (id, username, aliases, nombre_completo, rol, rol_label, cedula, telefono, email, password, intentos_fallidos, bloqueado, primer_login) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 1) ON DUPLICATE KEY UPDATE nombre_completo=VALUES(nombre_completo), rol=VALUES(rol), telefono=VALUES(telefono), email=VALUES(email)");
            $stmtUser->execute([$userId, $usernameFinal, $aliases, $subtitulo, $id, $rolLabel, $cedula, $telefono, $email, $passDefault]);

            registrarBitacora($db, $operador, $operadorRol, "Creó nuevo $rolLabel: $nombre ($zona)");

            jsonResponse([
                'success' => true,
                'message' => "$rolLabel y cuenta de acceso creados exitosamente.",
                'data' => [
                    'id' => $id,
                    'nombre' => $nombre,
                    'username' => $usernameFinal,
                    'zona' => $zona,
                    'cedula' => $cedula,
                    'telefono' => $telefono,
                    'email' => $email,
                    'tipo' => $tipo,
                    'sectorialId' => $sectorialId,
                    'esAdmin' => (bool)$esAdmin,
                    'passDefault' => $passDefault
                ]
            ], 201);
        }

        // 2. PROMOVER MILITANTE/AFILIADO A COORDINADOR DE EQUIPO
        if ($action === 'promote_member') {
            $afiliadoId = (int)($input['afiliadoId'] ?? 0);
            $sectorialId = trim($input['sectorialId'] ?? '');
            $zona = trim($input['zona'] ?? '');
            $operador = trim($input['operador'] ?? 'Coordinador Sectorial');
            $operadorRol = trim($input['operadorRol'] ?? 'Coordinador Sectorial');

            if ($afiliadoId <= 0) {
                jsonResponse(['success' => false, 'error' => 'ID de militante inválido.'], 400);
            }

            // Obtener datos del militante
            $stmtAf = $db->prepare("SELECT id, nombre, cedula, telefono, centro_direccion FROM afiliados WHERE id = ?");
            $stmtAf->execute([$afiliadoId]);
            $af = $stmtAf->fetch();

            if (!$af) {
                jsonResponse(['success' => false, 'error' => 'Militante no encontrado en el padrón.'], 404);
            }

            $nombre = trim($af['nombre']);
            $cedula = trim($af['cedula']);
            $telefono = trim($af['telefono'] ?? '');
            $zonaFinal = !empty($zona) ? $zona : ($af['centro_direccion'] ?: 'Sector Asignado');
            $nuevoId = 'coord_' . time() . '_' . mt_rand(100, 999);
            $tipo = 'operativo';
            $rolLabel = 'Coordinador';
            $passDefault = '1234';

            // 1. Insertar nuevo coordinador de equipo
            $stmtC = $db->prepare("INSERT INTO coordinadores (id, nombre, zona, cedula, telefono, tipo, sectorial_id, es_admin, activo) VALUES (?, ?, ?, ?, ?, ?, ?, 0, 1)");
            $stmtC->execute([$nuevoId, $nombre, $zonaFinal, $cedula, $telefono, $tipo, $sectorialId ?: null]);

            // 2. Crear usuario para acceso
            $userId = 'u_' . $nuevoId;
            $usernameFinal = $nombre;
            $chkU = $db->prepare("SELECT COUNT(*) FROM usuarios WHERE username = ?");
            $chkU->execute([$usernameFinal]);
            if ((int)$chkU->fetchColumn() > 0) {
                $usernameFinal = "$nombre ($nuevoId)";
            }
            $cedulaDigits = preg_replace('/[^0-9]/', '', $cedula);
            $aliases = json_encode(array_values(array_unique(array_filter([
                strtolower($nombre), strtolower($usernameFinal), $nuevoId, strtolower($cedula), $cedulaDigits
            ]))), JSON_UNESCAPED_UNICODE);
            $stmtU = $db->prepare("INSERT INTO usuarios (id, username, aliases, nombre_completo, rol, rol_label, cedula, password, intentos_fallidos, bloqueado, primer_login) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 1) ON DUPLICATE KEY UPDATE rol=VALUES(rol)");
            $stmtU->execute([$userId, $usernameFinal, $aliases, "$nombre (Coord. Equipo $zonaFinal)", $nuevoId, $rolLabel, $cedula, $passDefault]);

            // 3. Reasignar al militante para que sea el titular de su propio nuevo equipo
            $stmtUpd = $db->prepare("UPDATE afiliados SET coord_id = ? WHERE id = ?");
            $stmtUpd->execute([$nuevoId, $afiliadoId]);

            registrarBitacora($db, $operador, $operadorRol, "Promovió a $nombre como Coordinador de Equipo en $zonaFinal");

            jsonResponse([
                'success' => true,
                'message' => "¡$nombre promovido exitosamente a Coordinador de Equipo!",
                'data' => [
                    'id' => $nuevoId,
                    'nombre' => $nombre,
                    'username' => $usernameFinal,
                    'zona' => $zonaFinal,
                    'cedula' => $cedula,
                    'telefono' => $telefono,
                    'tipo' => $tipo,
                    'sectorialId' => $sectorialId,
                    'passDefault' => $passDefault
                ]
            ], 201);
        }

        // 3. ACTUALIZAR COORDINADOR
        if ($action === 'update') {
            $id = trim($input['id'] ?? '');
            $nombre = trim($input['nombre'] ?? '');
            $zona = trim($input['zona'] ?? '');
            $cedula = trim($input['cedula'] ?? '');
            $telefono = trim($input['telefono'] ?? '');
            $email = trim($input['email'] ?? '');
            $tipo = trim($input['tipo'] ?? 'sectorial');
            $esAdmin = !empty($input['esAdmin']) ? 1 : 0;
            $operador = trim($input['operador'] ?? 'Administración');
            $operadorRol = trim($input['operadorRol'] ?? 'Administrador');

            if (empty($id) || empty($nombre) || empty($zona)) {
                jsonResponse(['success' => false, 'error' => 'Datos incompletos.'], 400);
            }

            $stmt = $db->prepare("UPDATE coordinadores SET nombre = ?, zona = ?, cedula = ?, telefono = ?, email = ?, tipo = ?, es_admin = ? WHERE id = ?");
            $stmt->execute([$nombre, $zona, $cedula, $telefono, $email, $tipo, $esAdmin, $id]);

            $rolLabel = ($tipo === 'sectorial') ? ($esAdmin ? 'Coordinador Sectorial (Admin)' : 'Coordinador Sectorial') : 'Coordinador';
            $cedulaDigits = preg_replace('/[^0-9]/', '', $cedula);
            $aliases = json_encode(array_values(array_unique(array_filter([
                strtolower($nombre), strtolower($zona), strtolower($cedula), $cedulaDigits, strtolower($email), $id
            ]))), JSON_UNESCAPED_UNICODE);
            $stmtUser = $db->prepare("UPDATE usuarios SET username = ?, aliases = ?, nombre_completo = ?, cedula = ?, telefono = ?, email = ?, rol_label = ? WHERE rol = ? OR id = ?");
            $stmtUser->execute([$nombre, $aliases, "$nombre ($rolLabel $zona)", $cedula, $telefono, $email, $rolLabel, $id, 'u_' . $id]);

            registrarBitacora($db, $operador, $operadorRol, "Actualizó datos de $rolLabel: $nombre");

            jsonResponse(['success' => true, 'message' => 'Coordinador actualizado correctamente.']);
        }

        // 4. ELIMINAR COORDINADOR
        if ($action === 'delete') {
            $id = trim($input['id'] ?? '');
            $operador = trim($input['operador'] ?? 'Administración');
            $operadorRol = trim($input['operadorRol'] ?? 'Administrador');

            if (empty($id)) {
                jsonResponse(['success' => false, 'error' => 'ID inválido.'], 400);
            }

            $stmtGet = $db->prepare("SELECT nombre, tipo FROM coordinadores WHERE id = ?");
            $stmtGet->execute([$id]);
            $row = $stmtGet->fetch();
            $nombre = $row['nombre'] ?? $id;

            $stmtOther = $db->prepare("SELECT id FROM coordinadores WHERE id != ? AND activo = 1 LIMIT 1");
            $stmtOther->execute([$id]);
            $otherCoord = $stmtOther->fetchColumn();

            if ($otherCoord) {
                $updAff = $db->prepare("UPDATE afiliados SET coord_id = ? WHERE coord_id = ?");
                $updAff->execute([$otherCoord, $id]);
            } else {
                $delAff = $db->prepare("DELETE FROM afiliados WHERE coord_id = ?");
                $delAff->execute([$id]);
            }

            $delUser = $db->prepare("DELETE FROM usuarios WHERE rol = ? OR id = ?");
            $delUser->execute([$id, 'u_' . $id]);

            $delCoord = $db->prepare("DELETE FROM coordinadores WHERE id = ?");
            $delCoord->execute([$id]);

            registrarBitacora($db, $operador, $operadorRol, "Eliminó coordinador: $nombre");

            jsonResponse(['success' => true, 'message' => "Coordinador $nombre eliminado correctamente."]);
        }
    } catch (Exception $e) {
        jsonResponse(['success' => false, 'error' => 'Error al procesar coordinador: ' . $e->getMessage()], 500);
    }
}

jsonResponse(['success' => false, 'error' => 'Método no soportado.'], 405);
