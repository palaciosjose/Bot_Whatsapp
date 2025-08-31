<?php
echo "hola";
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Constantes configurables
define('TIMEOUT_MINUTES', 20);
define('LOG_FILE', 'error_log.txt');
define('ULTRAMSG_INSTANCE', 'instance123479');
define('ULTRAMSG_TOKEN', 'zpz4vhrembzjh4k4');

// Conexión a la base de datos
$dsn = 'mysql:host=localhost;dbname=wwgrup_bot_codigos';
$username = 'wwgrup_bot_codigos';
$password = '25855801Aa*';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
$db = new PDO($dsn, $username, $password, $options);

// Función para registrar logs de errores
function logError($message) {
    file_put_contents(LOG_FILE, date('[Y-m-d H:i:s]') . " $message\n", FILE_APPEND);
}

// Función para registrar interacciones
function logInteraction($sender, $message, $direction) {
    global $db;
    $stmt = $db->prepare("INSERT INTO conversation_logs (sender, message, direction, timestamp) VALUES (:sender, :message, :direction, NOW())");
    $stmt->execute([
        ':sender' => $sender, 
        ':message' => $message, 
        ':direction' => $direction
    ]);
}

// Función para enviar mensajes (adaptada para UltraMsg)
function sendMessage($receiver, $message) {
    try {
        $params = array(
            'token' => ULTRAMSG_TOKEN,
            'to' => $receiver,
            'body' => $message
        );
        
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => "https://api.ultramsg.com/" . ULTRAMSG_INSTANCE . "/messages/chat",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => "",
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_SSL_VERIFYPEER => 0,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => "POST",
            CURLOPT_POSTFIELDS => http_build_query($params),
            CURLOPT_HTTPHEADER => array(
                "content-type: application/x-www-form-urlencoded"
            ),
        ));
        
        $response = curl_exec($curl);
        $err = curl_error($curl);
        curl_close($curl);

        if ($err) {
            logError("Error enviando mensaje a $receiver: " . $err);
            return false;
        } else {
            logInteraction($receiver, $message, 'outgoing');
            return $response;
        }
    } catch (Exception $e) {
        logError("Error enviando mensaje a $receiver: " . $e->getMessage());
        return false;
    }
}

// Función para procesar el número de teléfono
function processPhoneNumber($phone) {
    // Eliminar espacios, guiones, paréntesis y otros símbolos
    $phone = preg_replace('/\D+/', '', $phone);

    // Eliminar prefijo internacional (00 o +) y país (52)
    if (preg_match('/^(521|52)/', $phone)) {
        $phone = preg_replace('/^521?/', '', $phone);
        // Retornar número en formato nacional
        return '+52' . $phone;
    }
    
    if (preg_match('/^1\d{10}$/', $phone)) {
        // Retornar numero en formato E.U
        return '+1' . substr($phone, 1);
    }
}


// Función para consultar consult.php
function consultAccess($email, $phone, $platform) {
    $url = "https://bot-codigos.elgamermexicano.com/consult.php?email=" . urlencode($email) . "&telefono=" . urlencode($phone) . "&platform=" . urlencode($platform);
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $response = curl_exec($ch);
    curl_close($ch);
    return $response;
}

// Función para extraer el remitente del mensaje
function extractSender($data) {
    if (isset($data['data']['from'])) {
        return $data['data']['from']; // Ejemplo: "5212215175541@c.us"
    }
    return null;
}

// Función para extraer el contenido del mensaje
function extractMessage($data) {
    if (isset($data['data']['body'])) {
        return trim($data['data']['body']);
    }
    return "";
}

// Función para manejar el flujo de conversación
function processWebhook($postData) {
    global $db;
    
    $sender = extractSender($postData);
    $message = extractMessage($postData);
    
    try {
        if (empty($sender) || empty($message)) {
            throw new Exception("Datos incompletos en el webhook: " . json_encode($postData));
        }
        
        // Normalizar el número de teléfono (eliminar @c.us si existe)
        $normalizedSender = preg_replace('/@c\.us$/', '', $sender);
        $normalizedSender = processPhoneNumber($normalizedSender);
        
        logInteraction($normalizedSender, $message, 'incoming');

        // Obtener flujo actual
        $stmt = $db->prepare("SELECT * FROM conversation_flow WHERE sender = :sender");
        $stmt->execute([':sender' => $normalizedSender]);
        $flow = $stmt->fetch(PDO::FETCH_ASSOC);

        // Iniciar flujo si no existe
        if (!$flow) {
            $welcomeMessage = "👋 Hola soy @BotGamerMX\n\n¡Bienvenido! 😊 Estoy aquí para ayudarte con tus códigos de acceso.\n\nPor favor selecciona una plataforma:\n1.- Netflix\n2.- Disney";
            sendMessage($normalizedSender, $welcomeMessage);
            
            $stmt = $db->prepare("INSERT INTO conversation_flow (sender, stage, last_interaction, platform) VALUES (:sender, 'awaiting_platform', NOW(), '')");
            $stmt->execute([':sender' => $normalizedSender]);
            return;
        }

        // Verificar tiempo de espera
        $datetime = new DateTime($flow['last_interaction']);
        $now = new DateTime();
        $interval = $now->diff($datetime);
        if ($interval->i >= TIMEOUT_MINUTES) {
            $stmt = $db->prepare("DELETE FROM conversation_flow WHERE sender = :sender");
            $stmt->execute([':sender' => $normalizedSender]);
            sendMessage($normalizedSender, "⏰ Tiempo de espera agotado. Por favor, envía cualquier mensaje para reiniciar.");
            return;
        }

        // Actualizar última interacción
        $stmt = $db->prepare("UPDATE conversation_flow SET last_interaction = NOW() WHERE sender = :sender");
        $stmt->execute([':sender' => $normalizedSender]);

        // Manejar etapas del flujo
        switch ($flow['stage']) {
            case 'awaiting_platform':
                $platforms = [
                    '1' => 'netflix',
                    'netflix' => 'netflix',
                    '2' => 'disney',
                    'disney' => 'disney'
                ];
                
                $messageLower = strtolower($message);
                if (!isset($platforms[$messageLower])) {
                    sendMessage($normalizedSender, "❌ Opción no válida. Por favor selecciona:\n1.- Netflix\n2.- Disney");
                    return;
                }
                
                $platform = $platforms[$messageLower];
                $stmt = $db->prepare("UPDATE conversation_flow SET stage = 'awaiting_email', platform = :platform WHERE sender = :sender");
                $stmt->execute([':platform' => $platform, ':sender' => $normalizedSender]);
                
                if ($platform === 'netflix') {
                    sendMessage($normalizedSender, "📺 Cuando veas el mensaje en Netflix 'Estoy de viaje' o 'Actualizar hogar', haz clic para solicitar el código.\n\nIntroduce el correo asociado a tu cuenta:");
                    sendMessage($normalizedSender, "📧 Ingresa tu correo para obtener el código de acceso de Netflix:");
                } else {
                    sendMessage($normalizedSender, "🎬 Has seleccionado Disney. Por favor, ingresa tu correo para obtener el código de acceso:");
                }
                break;

            case 'awaiting_email':
                if (!filter_var($message, FILTER_VALIDATE_EMAIL)) {
                    sendMessage($normalizedSender, "❌ Correo inválido. Por favor ingresa un correo válido:");
                    return;
                }
                
                sendMessage($normalizedSender, "⏳ Procesando tu solicitud...");
                
                $response = consultAccess($message, $normalizedSender, $flow['platform']);
                $data = json_decode($response, true);

                if ($flow['platform'] === 'netflix') {
                    if ($data && isset($data['link']) && $data['link'] != "no") {
                        $shortLink = file_get_contents('https://tinyurl.com/api-create.php?url=' . urlencode($data['link']));
                        sendMessage($normalizedSender, "✅ Dale click en el siguiente enlace:\n$shortLink\n\n🔔 Si te lleva solo a Netflix, vuelve a enviar el código.");
                    } else {
                        sendMessage($normalizedSender, "❌ No se encontró enlace. Intenta de nuevo más tarde.");
                    }
                } elseif ($flow['platform'] === 'disney') {
                    if ($data && isset($data['codigo'])) {
                        sendMessage($normalizedSender, "🔑 Tu código para Disney es:\n" . $data['codigo']);
                    } else {
                        sendMessage($normalizedSender, "❌ No se encontró código. Intenta de nuevo más tarde.");
                    }
                }
                
                $stmt = $db->prepare("DELETE FROM conversation_flow WHERE sender = :sender");
                $stmt->execute([':sender' => $normalizedSender]);
                break;
        }
        
    } catch (Exception $e) {
        logError("Error procesando webhook: " . $e->getMessage());
        
        if (!empty($sender)) {
            $normalizedSender = preg_replace('/@c\.us$/', '', $sender);
            $normalizedSender = processPhoneNumber($normalizedSender);
            sendMessage($normalizedSender, "⚠️ Ocurrió un error. Por favor intenta nuevamente.");
        } else {
            logError("No se pudo enviar mensaje de error: remitente desconocido. Datos recibidos: " . json_encode($postData));
        }
    }
}

// Manejar datos POST
$postData = json_decode(file_get_contents('php://input'), true);
if ($postData) {
    // Registrar datos recibidos para depuración
    file_put_contents('webhook_received.log', date('[Y-m-d H:i:s]') . " " . json_encode($postData) . "\n", FILE_APPEND);
    
    if (isset($postData['event_type']) && $postData['event_type'] === 'message_received') {
        processWebhook($postData);
    } else {
        logError("Evento no manejado recibido: " . json_encode($postData));
    }
} else {
    logError("No se recibieron datos POST válidos");
    header("HTTP/1.1 400 Bad Request");
    echo "Error: No se recibieron datos POST válidos";
}
?>