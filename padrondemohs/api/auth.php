<?php
/**
 * API de Autenticación, Control de Accesos y Seguridad
 */

require_once __DIR__ . '/db.php';

$db = getDB();
$input = getJsonInput();
$action = $input['action'] ?? ($_GET['action'] ?? '');

if ($action === 'login') {
    $usernameInput = trim(strtolower($input['username'] ?? ''));
    $passwordInput = trim($input['password'] ?? '');

    if (empty($usernameInput)) {
        jsonResponse(['success' => false, 'error' => 'Por favor ingrese su usuario o cédula.'], 400);
    }

    // Buscar por username o alias
    $stmt = $db->query("SELECT * FROM usuarios");
    $users = $stmt->fetchAll();
    $targetUser = null;

    $usernameDigits = preg_replace('/[^0-9]/', '', $usernameInput);
    foreach ($users as $u) {
        if (strtolower($u['username']) === $usernameInput) {
            $targetUser = $u;
            break;
        }
        $uCedula = strtolower(trim($u['cedula'] ?? ''));
        $uCedulaDigits = preg_replace('/[^0-9]/', '', $uCedula);
        if (!empty($uCedula) && ($uCedula === $usernameInput || (!empty($usernameDigits) && $uCedulaDigits === $usernameDigits))) {
            $targetUser = $u;
            break;
        }
        if ($u['id'] === 'u_directora' && in_array($usernameInput, ['directora', 'directora ejecutiva', 'directora maria castillo'])) {
            $targetUser = $u;
            break;
        }
        $aliases = json_decode($u['aliases'] ?? '[]', true) ?: [];
        foreach ($aliases as $alias) {
            if (strtolower(trim($alias)) === $usernameInput) {
                $targetUser = $u;
                break 2;
            }
        }
    }

    if (!$targetUser) {
        registrarBitacora($db, $usernameInput ?: 'Desconocido', 'N/A', 'Fallido: Usuario no existe');
        jsonResponse([
            'success' => false,
            'title' => 'Usuario no encontrado',
            'error' => 'El nombre de usuario ingresado no corresponde a ningún rol registrado.'
        ], 404);
    }

    // ENTORNO DEMO: Aceptar siempre 1234, la clave guardada o los últimos 4 dígitos
    $cedulaClean = preg_replace('/[^0-9]/', '', $targetUser['cedula'] ?? '');
    $last4 = (strlen($cedulaClean) >= 5) ? substr($cedulaClean, -5, 4) : '';

    $passMatches = ($passwordInput === '1234') || ($passwordInput === '12345678')
                || ($targetUser['password'] === $passwordInput)
                || (!empty($last4) && $passwordInput === $last4)
                || password_verify($passwordInput, $targetUser['password']);

    if (!$passMatches) {
        registrarBitacora($db, $targetUser['username'], $targetUser['rol_label'], "Contraseña incorrecta (Intento fallido en Demo)");
        jsonResponse([
            'success' => false,
            'title' => 'Contraseña Incorrecta',
            'error' => 'La contraseña ingresada no es correcta. Recuerde que en la Demo la clave para todos los perfiles es: 1234'
        ], 401);
    }

    // Acceso Exitoso: Resetear intentos y actualizar último acceso
    $ahora = date('d/m/Y \a \l\a\s h:i A');
    $updSuccess = $db->prepare("UPDATE usuarios SET intentos_fallidos = 0, bloqueado = 0, ultimo_acceso = ? WHERE id = ?");
    $updSuccess->execute([$ahora, $targetUser['id']]);

    registrarBitacora($db, $targetUser['username'], $targetUser['rol_label'], 'Acceso Exitoso');

    // Verificar si tiene permiso de admin por ser coordinador
    $esAdmin = in_array($targetUser['rol'], ['admin', 'directora', 'campana']);
    if (!$esAdmin) {
        $stmtC = $db->prepare("SELECT es_admin FROM coordinadores WHERE id = ?");
        $stmtC->execute([$targetUser['rol']]);
        $esAdmin = (bool)$stmtC->fetchColumn();
    }

    jsonResponse([
        'success' => true,
        'user' => [
            'id' => $targetUser['id'],
            'username' => $targetUser['username'],
            'nombreCompleto' => $targetUser['nombre_completo'],
            'rol' => $targetUser['rol'],
            'rolLabel' => $targetUser['rol_label'],
            'cedula' => $targetUser['cedula'],
            'primerLogin' => (bool)$targetUser['primer_login'],
            'ultimoAcceso' => $ahora,
            'esAdmin' => $esAdmin
        ]
    ]);
}

if ($action === 'update_profile') {
    $userId = trim($input['userId'] ?? '');
    $nombre = trim($input['nombre'] ?? '');
    $cedula = trim($input['cedula'] ?? '');
    $telefono = trim($input['telefono'] ?? '');
    $zona = trim($input['zona'] ?? '');
    $newPass = trim($input['password'] ?? '');
    $coordId = trim($input['coordId'] ?? '');

    if (empty($userId) || empty($nombre) || empty($cedula)) {
        jsonResponse(['success' => false, 'error' => 'Nombre y cédula son obligatorios.'], 400);
    }

    $stmtGetU = $db->prepare("SELECT rol, aliases FROM usuarios WHERE id = ?");
    $stmtGetU->execute([$userId]);
    $rowU = $stmtGetU->fetch();
    $existingAliases = $rowU ? (json_decode($rowU['aliases'] ?? '[]', true) ?: []) : [];
    $cedulaDigits = preg_replace('/[^0-9]/', '', $cedula);
    $newAliases = array_values(array_unique(array_filter(array_merge(
        $existingAliases,
        [strtolower($nombre), strtolower($cedula), $cedulaDigits]
    ))));
    $aliasesJson = json_encode($newAliases, JSON_UNESCAPED_UNICODE);

    if (!empty($newPass)) {
        if (strlen($newPass) < 4) {
            jsonResponse(['success' => false, 'error' => 'La contraseña debe tener al menos 4 caracteres.'], 400);
        }
        $stmtU = $db->prepare("UPDATE usuarios SET username = ?, nombre_completo = ?, cedula = ?, aliases = ?, password = ?, primer_login = 0 WHERE id = ?");
        $stmtU->execute([$nombre, $nombre, $cedula, $aliasesJson, $newPass, $userId]);
    } else {
        $stmtU = $db->prepare("UPDATE usuarios SET username = ?, nombre_completo = ?, cedula = ?, aliases = ? WHERE id = ?");
        $stmtU->execute([$nombre, $nombre, $cedula, $aliasesJson, $userId]);
    }

    $targetCoord = $coordId;
    if (empty($targetCoord)) {
        $stmtGet = $db->prepare("SELECT rol FROM usuarios WHERE id = ?");
        $stmtGet->execute([$userId]);
        $uRol = $stmtGet->fetchColumn();
        if ($uRol && strpos($uRol, 'coord_') === 0) {
            $targetCoord = $uRol;
        }
    }

    if (!empty($targetCoord)) {
        if (!empty($zona)) {
            $stmtC = $db->prepare("UPDATE coordinadores SET nombre = ?, cedula = ?, telefono = ?, zona = ? WHERE id = ?");
            $stmtC->execute([$nombre, $cedula, $telefono, $zona, $targetCoord]);
        } else {
            $stmtC = $db->prepare("UPDATE coordinadores SET nombre = ?, cedula = ?, telefono = ? WHERE id = ?");
            $stmtC->execute([$nombre, $cedula, $telefono, $targetCoord]);
        }
    }

    registrarBitacora($db, $nombre, 'Perfil', "Actualizó su perfil de usuario personal");

    jsonResponse([
        'success' => true,
        'message' => 'Perfil de usuario actualizado correctamente.',
        'data' => [
            'nombre' => $nombre,
            'cedula' => $cedula,
            'telefono' => $telefono,
            'zona' => $zona
        ]
    ]);
}

if ($action === 'change_password') {
    $userId = $input['userId'] ?? '';
    $newPass = trim($input['newPassword'] ?? '');

    if (empty($userId) || empty($newPass)) {
        jsonResponse(['success' => false, 'error' => 'Datos incompletos.'], 400);
    }

    if (strlen($newPass) < 4) {
        jsonResponse(['success' => false, 'error' => 'La contraseña debe tener al menos 4 caracteres.'], 400);
    }

    $stmt = $db->prepare("UPDATE usuarios SET password = ?, primer_login = 0 WHERE id = ?");
    $stmt->execute([$newPass, $userId]);

    // Registrar en bitácora
    $stmtUser = $db->prepare("SELECT username, rol_label FROM usuarios WHERE id = ?");
    $stmtUser->execute([$userId]);
    $u = $stmtUser->fetch();
    if ($u) {
        registrarBitacora($db, $u['username'], $u['rol_label'], 'Actualizó contraseña exitosamente');
    }

    jsonResponse(['success' => true, 'message' => 'Contraseña actualizada correctamente.']);
}

if ($action === 'reset_emergency') {
    // Restaurar contraseña inicial a los últimos 4 dígitos de la cédula para todos los usuarios
    $stmt = $db->query("SELECT id, cedula FROM usuarios");
    $users = $stmt->fetchAll();

    $upd = $db->prepare("UPDATE usuarios SET password = ?, intentos_fallidos = 0, bloqueado = 0 WHERE id = ?");
    foreach ($users as $u) {
        $digits = preg_replace('/\D/', '', $u['cedula'] ?? '');
        $last4 = substr($digits, -4) ?: '0000';
        $upd->execute([$last4, $u['id']]);
    }

    registrarBitacora($db, 'Administración', 'Seguridad', 'Restauración de emergencia ejecutada: cuentas desbloqueadas');
    jsonResponse(['success' => true, 'message' => 'Se han desbloqueado todos los usuarios y restaurado sus claves a los últimos 4 dígitos de su cédula.']);
}

if ($action === 'toggle_admin') {
    $coordId = $input['coordId'] ?? '';
    $estado = !empty($input['estado']) ? 1 : 0;

    if (empty($coordId)) {
        jsonResponse(['success' => false, 'error' => 'ID de coordinador requerido.'], 400);
    }

    $stmt = $db->prepare("UPDATE coordinadores SET es_admin = ? WHERE id = ?");
    $stmt->execute([$estado, $coordId]);

    registrarBitacora($db, $input['operador'] ?? 'Admin', 'Seguridad', "Modificó permisos de administrador para coordinador: $coordId (Estado: $estado)");
    jsonResponse(['success' => true, 'message' => 'Permiso actualizado correctamente.']);
}

jsonResponse(['success' => false, 'error' => 'Acción no válida.'], 400);
