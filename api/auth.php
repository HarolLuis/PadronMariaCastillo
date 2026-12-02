<?php
/**
 * API de Autenticación, Control de Accesos y Seguridad
 */

require_once __DIR__ . '/db.php';

$db = getDB();
try {
    $db->exec("ALTER TABLE usuarios ADD COLUMN telefono VARCHAR(30) DEFAULT ''");
} catch (\Throwable $e) {}
try {
    $db->exec("ALTER TABLE usuarios ADD COLUMN email VARCHAR(150) DEFAULT ''");
} catch (\Throwable $e) {}
try {
    $db->exec("ALTER TABLE coordinadores ADD COLUMN email VARCHAR(150) DEFAULT ''");
} catch (\Throwable $e) {}

function enviarEmailCodigo($email, $codigo, $nombre) {
    $host = preg_replace('/[^a-zA-Z0-9\.\-]/', '', $_SERVER['HTTP_HOST'] ?? 'padronmc.com') ?: 'padronmc.com';
    $asunto = "=?UTF-8?B?" . base64_encode("Código de recuperación ($codigo) - Padrón María Castillo") . "?=";
    $cuerpo = "Hola $nombre,\r\n\r\nSu código de seguridad de 4 dígitos para restablecer su contraseña en el Sistema de Padrón María Castillo es:\r\n\r\n    $codigo\r\n\r\nEste código es válido por 10 minutos.\r\nSi usted no solicitó este cambio, puede ignorar este correo.\r\n";
    $headers = "From: Padron Maria Castillo <no-reply@{$host}>\r\n" .
               "Reply-To: no-reply@{$host}\r\n" .
               "MIME-Version: 1.0\r\n" .
               "Content-Type: text/plain; charset=UTF-8\r\n";
    return @mail($email, $asunto, $cuerpo, $headers);
}

function enviarSmsCodigo($telefono, $codigo) {
    $digits = preg_replace('/[^0-9]/', '', $telefono);
    if (strlen($digits) === 10 && in_array(substr($digits, 0, 3), ['809', '829', '849'])) {
        $e164 = '+1' . $digits;
    } elseif (strlen($digits) === 11 && $digits[0] === '1') {
        $e164 = '+' . $digits;
    } else {
        $e164 = '+' . $digits;
    }
    $mensaje = "Padron Maria Castillo: Su codigo de seguridad para restablecer su clave es: $codigo (valido por 10 min).";

    if (defined('TWILIO_ACCOUNT_SID') && TWILIO_ACCOUNT_SID !== '' && defined('TWILIO_AUTH_TOKEN') && TWILIO_AUTH_TOKEN !== '' && defined('TWILIO_FROM_NUMBER') && TWILIO_FROM_NUMBER !== '' && function_exists('curl_init')) {
        $url = 'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode(TWILIO_ACCOUNT_SID) . '/Messages.json';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_USERPWD => TWILIO_ACCOUNT_SID . ':' . TWILIO_AUTH_TOKEN,
            CURLOPT_POSTFIELDS => http_build_query(['To' => $e164, 'From' => TWILIO_FROM_NUMBER, 'Body' => $mensaje])
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($httpCode >= 200 && $httpCode < 300) return true;
    }

    if (defined('SMS_GATEWAY_URL') && SMS_GATEWAY_URL !== '' && function_exists('curl_init')) {
        $headers = ['Content-Type: application/json'];
        if (defined('SMS_GATEWAY_TOKEN') && SMS_GATEWAY_TOKEN !== '') {
            $headers[] = 'Authorization: Bearer ' . SMS_GATEWAY_TOKEN;
        }
        $ch = curl_init(SMS_GATEWAY_URL);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode(['to' => $e164, 'phone' => $e164, 'message' => $mensaje, 'code' => $codigo])
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($httpCode >= 200 && $httpCode < 300) return true;
    }

    return false;
}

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

    // Verificar si está bloqueado (el administrador accede con 12345678 y Robert con 1234)
    $esCuentaAdmin = (strtolower($targetUser['rol'] ?? '') === 'admin' || strtolower($targetUser['username'] ?? '') === 'administrador' || $targetUser['id'] === 'u_admin');
    $esCuentaRobert = ($targetUser['id'] === 'u_campana' || strtolower($targetUser['rol'] ?? '') === 'campana' || stripos($targetUser['username'] ?? '', 'robert') !== false);
    $usaClaveFijaAutorizada = ($esCuentaAdmin && $passwordInput === '12345678') || ($esCuentaRobert && $passwordInput === '1234');

    if (($targetUser['bloqueado'] || $targetUser['intentos_fallidos'] >= 3) && !$usaClaveFijaAutorizada) {
        $update = $db->prepare("UPDATE usuarios SET bloqueado = 1 WHERE id = ?");
        $update->execute([$targetUser['id']]);
        registrarBitacora($db, $targetUser['username'], $targetUser['rol_label'], 'Bloqueado: Superó los 3 intentos fallidos');
        jsonResponse([
            'success' => false,
            'title' => 'Cuenta Bloqueada por Seguridad',
            'error' => 'El usuario "' . $targetUser['username'] . '" ha superado el límite de 3 intentos fallidos. Puede restablecer su clave con código al teléfono o solicitar apoyo al Administrador.'
        ], 403);
    }

    // Validar contraseña (soporta texto plano inicial, hash, 12345678 para Admin y 1234 para Robert)
    $passMatches = ($targetUser['password'] === $passwordInput);
    if (!$passMatches && password_verify($passwordInput, $targetUser['password'])) {
        $passMatches = true;
    }
    if (!$passMatches && $usaClaveFijaAutorizada) {
        $passMatches = true;
    }

    if (!$passMatches) {
        $intentos = $targetUser['intentos_fallidos'] + 1;
        $restantes = 3 - $intentos;
        $bloquear = ($restantes <= 0);

        $upd = $db->prepare("UPDATE usuarios SET intentos_fallidos = ?, bloqueado = ? WHERE id = ?");
        $upd->execute([$intentos, $bloquear ? 1 : 0, $targetUser['id']]);

        if ($bloquear) {
            registrarBitacora($db, $targetUser['username'], $targetUser['rol_label'], 'Cuenta bloqueada tras 3er intento fallido');
            jsonResponse([
                'success' => false,
                'title' => 'Cuenta Bloqueada (3/3 intentos fallidos)',
                'error' => 'Ha agotado los 3 intentos permitidos para "' . $targetUser['username'] . '". El acceso ha sido bloqueado por seguridad.'
            ], 403);
        } else {
            registrarBitacora($db, $targetUser['username'], $targetUser['rol_label'], "Contraseña incorrecta ($intentos/3 intentos)");
            jsonResponse([
                'success' => false,
                'title' => 'Contraseña Incorrecta',
                'error' => "Las credenciales no coinciden. Le quedan $restantes intento(s) antes del bloqueo de seguridad."
            ], 401);
        }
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
            'telefono' => $targetUser['telefono'] ?? '',
            'email' => $targetUser['email'] ?? '',
            'primerLogin' => ($esCuentaRobert && $passwordInput === '1234') ? false : (bool)$targetUser['primer_login'],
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
    $email = trim($input['email'] ?? '');
    $zona = trim($input['zona'] ?? '');
    $newPass = trim($input['password'] ?? '');
    $coordId = trim($input['coordId'] ?? '');

    if (empty($userId) || empty($nombre) || empty($cedula)) {
        jsonResponse(['success' => false, 'error' => 'Nombre y cédula son obligatorios.'], 400);
    }

    $stmtGetU = $db->prepare("SELECT rol, aliases, password FROM usuarios WHERE id = ?");
    $stmtGetU->execute([$userId]);
    $rowU = $stmtGetU->fetch();
    if (!$rowU) {
        jsonResponse(['success' => false, 'error' => 'Usuario no encontrado.'], 404);
    }

    // Control de duplicidad de cédula contra otros usuarios
    $cedulaNormPerfil = strtolower(preg_replace('/[^0-9a-zA-Z]/', '', $cedula));
    $stmtDupU = $db->prepare("SELECT id, username, cedula FROM usuarios WHERE id <> ?");
    $stmtDupU->execute([$userId]);
    foreach ($stmtDupU->fetchAll() as $otro) {
        if (!empty($otro['cedula']) && strtolower(preg_replace('/[^0-9a-zA-Z]/', '', $otro['cedula'])) === $cedulaNormPerfil) {
            jsonResponse(['success' => false, 'error' => 'Esa cédula ya pertenece a otro usuario (' . $otro['username'] . ').'], 409);
        }
    }

    // Para cambiar la contraseña se exige la contraseña actual
    if (!empty($newPass)) {
        $currentPass = trim($input['currentPassword'] ?? '');
        $okActual = ($rowU['password'] === $currentPass) || password_verify($currentPass, $rowU['password']);
        if (!$okActual) {
            jsonResponse(['success' => false, 'error' => 'La contraseña actual es incorrecta.'], 403);
        }
    }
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
        $stmtU = $db->prepare("UPDATE usuarios SET username = ?, nombre_completo = ?, cedula = ?, telefono = ?, email = ?, aliases = ?, password = ?, primer_login = 0 WHERE id = ?");
        $stmtU->execute([$nombre, $nombre, $cedula, $telefono, $email, $aliasesJson, $newPass, $userId]);
    } else {
        $stmtU = $db->prepare("UPDATE usuarios SET username = ?, nombre_completo = ?, cedula = ?, telefono = ?, email = ?, aliases = ? WHERE id = ?");
        $stmtU->execute([$nombre, $nombre, $cedula, $telefono, $email, $aliasesJson, $userId]);
    }

    $targetCoord = $coordId;
    if (empty($targetCoord) && $rowU && !empty($rowU['rol']) && strpos($rowU['rol'], 'coord_') === 0) {
        $targetCoord = $rowU['rol'];
    }

    if (!empty($targetCoord)) {
        if (!empty($zona)) {
            $stmtC = $db->prepare("UPDATE coordinadores SET nombre = ?, cedula = ?, telefono = ?, email = ?, zona = ? WHERE id = ?");
            $stmtC->execute([$nombre, $cedula, $telefono, $email, $zona, $targetCoord]);
        } else {
            $stmtC = $db->prepare("UPDATE coordinadores SET nombre = ?, cedula = ?, telefono = ?, email = ? WHERE id = ?");
            $stmtC->execute([$nombre, $cedula, $telefono, $email, $targetCoord]);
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

if ($action === 'request_reset_code') {
    $usernameInput = trim(strtolower($input['username'] ?? ''));
    $metodo = trim(strtolower($input['metodo'] ?? 'telefono'));
    $contactoInput = trim($input['contacto'] ?? ($input['telefono'] ?? ''));
    $cedulaConfirm = preg_replace('/[^0-9]/', '', $input['cedulaConfirm'] ?? '');

    if (empty($usernameInput) || empty($contactoInput)) {
        jsonResponse(['success' => false, 'error' => 'Seleccione su usuario e ingrese su correo electrónico o número telefónico.'], 400);
    }

    $stmt = $db->query("SELECT * FROM usuarios");
    $users = $stmt->fetchAll();
    $targetUser = null;
    $usernameDigits = preg_replace('/[^0-9]/', '', $usernameInput);

    foreach ($users as $u) {
        if (strtolower($u['id']) === $usernameInput || strtolower($u['username']) === $usernameInput) { $targetUser = $u; break; }
        $uCed = strtolower(trim($u['cedula'] ?? ''));
        $uCedDigits = preg_replace('/[^0-9]/', '', $uCed);
        if (!empty($uCed) && ($uCed === $usernameInput || (!empty($usernameDigits) && $uCedDigits === $usernameDigits))) { $targetUser = $u; break; }
        $aliases = json_decode($u['aliases'] ?? '[]', true) ?: [];
        foreach ($aliases as $al) {
            if (strtolower(trim($al)) === $usernameInput) { $targetUser = $u; break 2; }
        }
    }

    if (!$targetUser) {
        jsonResponse(['success' => false, 'error' => 'No se encontró ningún usuario seleccionado.'], 404);
    }

    $uCedDigits = preg_replace('/[^0-9]/', '', $targetUser['cedula'] ?? '');
    $esEmail = ($metodo === 'email' || strpos($contactoInput, '@') !== false);

    if ($esEmail) {
        if (!filter_var($contactoInput, FILTER_VALIDATE_EMAIL)) {
            jsonResponse(['success' => false, 'error' => 'Ingrese una dirección de correo electrónico válida.'], 400);
        }
        $regEmail = trim($targetUser['email'] ?? '');
        if (empty($regEmail) && !empty($targetUser['rol']) && strpos($targetUser['rol'], 'coord_') === 0) {
            $stmtC = $db->prepare("SELECT email FROM coordinadores WHERE id = ?");
            $stmtC->execute([$targetUser['rol']]);
            $regEmail = trim((string)$stmtC->fetchColumn());
        }
        if (!empty($regEmail)) {
            if (strtolower($regEmail) !== strtolower($contactoInput)) {
                jsonResponse(['success' => false, 'error' => 'El correo electrónico ingresado no coincide con el correo registrado de este usuario.'], 403);
            }
        } else {
            if (empty($cedulaConfirm) || $cedulaConfirm !== $uCedDigits) {
                jsonResponse(['success' => false, 'needCedula' => true, 'error' => 'Este usuario aún no tiene correo registrado. Ingrese su número de Cédula para verificar su identidad y enviar el código a este correo.'], 403);
            }
            $db->prepare("UPDATE usuarios SET email = ? WHERE id = ?")->execute([$contactoInput, $targetUser['id']]);
        }
        $parts = explode('@', $contactoInput);
        $masked = substr($parts[0], 0, 2) . '***@' . ($parts[1] ?? 'correo.com');
    } else {
        $inputPhoneDigits = preg_replace('/[^0-9]/', '', $contactoInput);
        if (strlen($inputPhoneDigits) < 7) {
            jsonResponse(['success' => false, 'error' => 'Ingrese un número telefónico válido.'], 400);
        }
        $regPhone = trim($targetUser['telefono'] ?? '');
        if (empty($regPhone) && !empty($targetUser['rol']) && strpos($targetUser['rol'], 'coord_') === 0) {
            $stmtC = $db->prepare("SELECT telefono FROM coordinadores WHERE id = ?");
            $stmtC->execute([$targetUser['rol']]);
            $regPhone = trim((string)$stmtC->fetchColumn());
        }
        $regPhoneDigits = preg_replace('/[^0-9]/', '', $regPhone);
        if (!empty($regPhoneDigits)) {
            if (substr($regPhoneDigits, -10) !== substr($inputPhoneDigits, -10)) {
                jsonResponse(['success' => false, 'error' => 'El número telefónico ingresado no coincide con el teléfono registrado de este usuario.'], 403);
            }
        } else {
            if (empty($cedulaConfirm) || $cedulaConfirm !== $uCedDigits) {
                jsonResponse(['success' => false, 'needCedula' => true, 'error' => 'Este usuario aún no tiene teléfono registrado. Ingrese su número de Cédula para verificar su identidad y enviar el código a este teléfono.'], 403);
            }
            $db->prepare("UPDATE usuarios SET telefono = ? WHERE id = ?")->execute([$contactoInput, $targetUser['id']]);
            $regPhoneDigits = $inputPhoneDigits;
        }
        $masked = '•••-•••-' . substr($regPhoneDigits, -4);
    }

    $codigo = str_pad((string)random_int(1000, 9999), 4, '0', STR_PAD_LEFT);
    $otpData = json_encode([
        'hash' => password_hash($codigo, PASSWORD_DEFAULT),
        'exp' => time() + 600,
        'tries' => 0
    ]);
    $claveCfg = 'otp_' . substr($targetUser['id'], 0, 44);
    $stmtSave = $db->prepare("INSERT INTO configuracion (clave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)");
    $stmtSave->execute([$claveCfg, $otpData]);

    $sent = $esEmail ? enviarEmailCodigo($contactoInput, $codigo, $targetUser['username']) : enviarSmsCodigo($contactoInput, $codigo);
    $canalTxt = $esEmail ? "correo $masked" : "teléfono $masked";
    registrarBitacora($db, $targetUser['username'], $targetUser['rol_label'], "Solicitó código OTP de 4 dígitos vía $canalTxt");

    $resp = [
        'success' => true,
        'userId' => $targetUser['id'],
        'username' => $targetUser['username'],
        'canal' => $esEmail ? 'email' : 'telefono',
        'maskedContact' => $masked,
        'maskedPhone' => $masked,
        'smsSent' => $sent
    ];
    if (!$sent) {
        $resp['fallbackCode'] = $codigo;
    }
    jsonResponse($resp);
}

if ($action === 'verify_reset_code') {
    $userId = trim($input['userId'] ?? '');
    $codigo = trim($input['code'] ?? '');
    $newPass = trim($input['newPassword'] ?? '');

    if (empty($userId) || strlen($codigo) !== 4 || strlen($newPass) < 4) {
        jsonResponse(['success' => false, 'error' => 'Ingrese el código de 4 dígitos y una nueva contraseña de al menos 4 caracteres.'], 400);
    }

    $claveCfg = 'otp_' . substr($userId, 0, 44);
    $stmtCfg = $db->prepare("SELECT valor FROM configuracion WHERE clave = ?");
    $stmtCfg->execute([$claveCfg]);
    $rawOtp = $stmtCfg->fetchColumn();

    if (!$rawOtp) {
        jsonResponse(['success' => false, 'error' => 'No hay una solicitud de código activa. Solicite un nuevo código.'], 400);
    }

    $otp = json_decode($rawOtp, true) ?: [];
    if (empty($otp['exp']) || time() > (int)$otp['exp']) {
        $db->prepare("DELETE FROM configuracion WHERE clave = ?")->execute([$claveCfg]);
        jsonResponse(['success' => false, 'error' => 'El código de 4 dígitos ha expirado. Solicite uno nuevo.'], 400);
    }

    if ((int)($otp['tries'] ?? 0) >= 5) {
        $db->prepare("DELETE FROM configuracion WHERE clave = ?")->execute([$claveCfg]);
        jsonResponse(['success' => false, 'error' => 'Demasiados intentos inválidos. Solicite un nuevo código.'], 429);
    }

    if (!password_verify($codigo, $otp['hash'] ?? '')) {
        $otp['tries'] = (int)($otp['tries'] ?? 0) + 1;
        $db->prepare("UPDATE configuracion SET valor = ? WHERE clave = ?")->execute([json_encode($otp), $claveCfg]);
        jsonResponse(['success' => false, 'error' => 'El código de 4 dígitos es incorrecto. Verifique e intente de nuevo.'], 401);
    }

    $upd = $db->prepare("UPDATE usuarios SET password = ?, intentos_fallidos = 0, bloqueado = 0, primer_login = 0 WHERE id = ?");
    $upd->execute([$newPass, $userId]);
    $db->prepare("DELETE FROM configuracion WHERE clave = ?")->execute([$claveCfg]);

    $stmtU = $db->prepare("SELECT username, rol_label FROM usuarios WHERE id = ?");
    $stmtU->execute([$userId]);
    $u = $stmtU->fetch();
    if ($u) {
        registrarBitacora($db, $u['username'], $u['rol_label'], 'Restableció su contraseña mediante código de 4 dígitos al teléfono');
    }

    jsonResponse(['success' => true, 'message' => 'Contraseña restablecida exitosamente. Ya puede iniciar sesión con su nueva clave.']);
}

jsonResponse(['success' => false, 'error' => 'Acción no válida.'], 400);
