<?php
/**
 * Configuración de Base de Datos - Hostinger MySQL
 */

// Si existe configuración local en el servidor, tiene máxima prioridad (no es sobrescrita por Git)
if (file_exists(__DIR__ . '/config.local.php')) {
    require_once __DIR__ . '/config.local.php';
} elseif (file_exists(dirname(__DIR__) . '/config.local.php')) {
    require_once dirname(__DIR__) . '/config.local.php';
}

// Valores por defecto (solo se usan si no existe config.local.php)
if (!defined('DB_HOST'))    define('DB_HOST', 'localhost');
if (!defined('DB_NAME'))    define('DB_NAME', 'u122945382_PadronDemo');
if (!defined('DB_USER'))    define('DB_USER', 'u122945382_admin');
if (!defined('DB_PASS'))    define('DB_PASS', 'TuClaveSegura2026!');
if (!defined('DB_CHARSET')) define('DB_CHARSET', 'utf8mb4');
date_default_timezone_set('America/Santo_Domingo');
if (!defined('DEBUG_MODE')) define('DEBUG_MODE', false);

// Pasarela SMS opcional para códigos OTP de 4 dígitos (Twilio o Webhook HTTP)
if (!defined('TWILIO_ACCOUNT_SID')) define('TWILIO_ACCOUNT_SID', '');
if (!defined('TWILIO_AUTH_TOKEN'))  define('TWILIO_AUTH_TOKEN', '');
if (!defined('TWILIO_FROM_NUMBER')) define('TWILIO_FROM_NUMBER', '');
if (!defined('SMS_GATEWAY_URL'))    define('SMS_GATEWAY_URL', '');
if (!defined('SMS_GATEWAY_TOKEN'))  define('SMS_GATEWAY_TOKEN', '');
