<?php

class PidmsService
{
    private $pdo;
    private $tokenProveedor;

    public function __construct($pdo, $tokenProveedor)
    {
        $this->pdo = $pdo;
        $this->tokenProveedor = $tokenProveedor;
        $this->ensureTableExists();
    }

    private function ensureTableExists()
    {
        try {
            $sql = "
            CREATE TABLE IF NOT EXISTS pidms_api_log (
                id INT AUTO_INCREMENT PRIMARY KEY,
                token VARCHAR(255) NOT NULL,
                ip_addr VARCHAR(45) NOT NULL,
                product_key VARCHAR(50) NOT NULL,
                status_result VARCHAR(20) NOT NULL,
                error_code VARCHAR(50) DEFAULT NULL,
                product_name VARCHAR(255) DEFAULT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_token_created (token, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            ";
            $this->pdo->exec($sql);
        } catch (Throwable $e) {
            // Silencioso si no se tienen permisos de DDL o la tabla ya existe
        }
    }

    public function procesarSolicitud($tokenCliente, $key)
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        if (empty($tokenCliente) || empty($key)) {
            http_response_code(400);
            return [
                "success" => false,
                "error" => "Faltan parámetros: token o key"
            ];
        }

        // Sanitización y formateo de la clave (25 caracteres alfanuméricos)
        $cleanKey = strtoupper(preg_replace('/[^A-Z0-9]/i', '', trim($key)));
        if (strlen($cleanKey) !== 25) {
            http_response_code(400);
            return [
                "success" => false,
                "error" => "Formato de clave inválido (debe contener 25 caracteres alfanuméricos)"
            ];
        }
        $formattedKey = implode('-', str_split($cleanKey, 5));

        // Verificar token del cliente en la base de datos
        $stmt = $this->pdo->prepare("SELECT tempcode, attempts, status_api FROM membresias WHERE token = :token");
        $stmt->execute([':token' => $tokenCliente]);
        $cliente = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$cliente) {
            http_response_code(401);
            return [
                "success" => false,
                "error" => "Token no válido"
            ];
        }

        if ((int)$cliente['status_api'] !== 1) {
            http_response_code(403);
            return [
                "success" => false,
                "error" => "El token no está disponible para el servicio API"
            ];
        }

        // Control de tasa de solicitudes (Rate limit: máximo 18 peticiones por minuto)
        try {
            $stmt = $this->pdo->prepare("
                SELECT COUNT(*) FROM pidms_api_log 
                WHERE token = :token AND created_at >= (NOW() - INTERVAL 1 MINUTE)
            ");
            $stmt->execute([':token' => $tokenCliente]);
            $intentos = (int)$stmt->fetchColumn();

            if ($intentos >= 18) {
                try {
                    $bloqueadoHasta = (new DateTime())->modify('+15 minutes')->format('Y-m-d H:i:s');
                    $stmt = $this->pdo->prepare("UPDATE membresias SET bloqueado_hasta = :bloqueado WHERE token = :token");
                    $stmt->execute([
                        ':bloqueado' => $bloqueadoHasta,
                        ':token' => $tokenCliente
                    ]);
                } catch (Throwable $e) {
                    // Si el campo bloqueado_hasta no existe en el esquema de la DB, ignorar
                }

                http_response_code(429);
                return [
                    "success" => false,
                    "error" => "Has realizado demasiadas solicitudes (máximo 18 por minuto). El acceso está bloqueado por unos minutos"
                ];
            }
        } catch (Throwable $e) {
            // Si la tabla pidms_api_log no se pudo consultar, continuar sin bloquear
        }

        // Consulta a la API externa de PIDMS usando el TOKEN_PROVEEDOR
        $url = "https://bs.getcid.xyz/webapi/pidms/?key=" . urlencode($formattedKey) . 
               "&timezone=" . urlencode("America/Guatemala") . 
               "&show_provider=0&format=legacy&token=" . urlencode($this->tokenProveedor);

        $response = false;
        $curlErr = "";
        $httpCode = 0;

        if (function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_HTTPHEADER => [
                    'User-Agent: SystemsGT-PIDMS-API/1.0',
                    'Accept: application/json'
                ]
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);
        }

        if ($response === false || empty($response)) {
            // Fallback con stream_context si cURL no devuelve respuesta
            $opts = [
                "http" => [
                    "method" => "GET",
                    "timeout" => 20,
                    "header" => "User-Agent: SystemsGT-PIDMS-API/1.0\r\nAccept: application/json\r\n"
                ],
                "ssl" => [
                    "verify_peer" => false,
                    "verify_peer_name" => false
                ]
            ];
            $context = stream_context_create($opts);
            $response = @file_get_contents($url, false, $context);
            if ($response !== false) {
                $httpCode = 200;
                $curlErr = "";
            }
        }

        if ($response === false || empty($response) || ($httpCode >= 400 && $httpCode !== 0)) {
            http_response_code(502);
            return [
                "success" => false,
                "error" => "No se pudo contactar a la API externa de PIDMS" . (!empty($curlErr) ? ": $curlErr" : "")
            ];
        }

        // Analizar respuesta externa
        $analysis = $this->parsePIDResponse($response);

        // Registrar consulta en log (PIDMS NO descuenta créditos en membresias)
        try {
            $stmt = $this->pdo->prepare("
                INSERT INTO pidms_api_log (token, ip_addr, product_key, status_result, error_code, product_name, created_at)
                VALUES (:token, :ip_addr, :product_key, :status_result, :error_code, :product_name, NOW())
            ");
            $stmt->execute([
                ':token'         => $tokenCliente,
                ':ip_addr'       => $ip,
                ':product_key'   => $formattedKey,
                ':status_result' => $analysis['status_result'],
                ':error_code'    => $analysis['details']['error_code'] ?? null,
                ':product_name'  => $analysis['details']['product_name'] ?? null
            ]);
        } catch (Throwable $e) {
            // Silencioso si falla la inserción en log
        }

        http_response_code(200);
        return [
            "success"       => true,
            "status_result" => $analysis['status_result'],
            "key"           => $formattedKey,
            "details"       => $analysis['details'],
            "raw"           => $response
        ];
    }

    /**
     * Analiza la respuesta devuelta por la API externa PIDMS
     */
    private function parsePIDResponse(string $rawResponse): array
    {
        $details = [
            'product_type'    => 'Otros',
            'product_name'    => '',
            'version'         => '',
            'edition'         => '',
            'sub_type'        => '',
            'error_code'      => '',
            'remaining_count' => 0,
            'is_online_key'   => false
        ];

        $data = json_decode($rawResponse, true);
        $detailText = !empty($data['detail']) ? $data['detail'] : $rawResponse;

        if (stripos($rawResponse, 'Online Key') !== false || stripos($detailText, 'Online Key') !== false || stripos($rawResponse, 'Online key') !== false) {
            $details['is_online_key'] = true;
        }

        $lines = explode("\n", $detailText);
        foreach ($lines as $line) {
            $line = trim($line);
            if (empty($line)) continue;

            if (stripos($line, 'Description:') === 0) {
                $details['product_name'] = trim(substr($line, 12));
            } elseif (stripos($line, 'Edition:') === 0) {
                $details['edition'] = trim(substr($line, 8));
            } elseif (stripos($line, 'Sub Type:') === 0) {
                $details['sub_type'] = trim(substr($line, 9));
            } elseif (stripos($line, 'Remaining Count:') === 0) {
                $details['remaining_count'] = (int) filter_var($line, FILTER_SANITIZE_NUMBER_INT);
            } elseif (stripos($line, 'Error:') === 0) {
                $errText = trim(substr($line, 6));
                if (preg_match('/0x[0-9A-Fa-f]{8}/', $errText, $m)) {
                    $details['error_code'] = strtoupper($m[0]);
                } else {
                    $details['error_code'] = $errText;
                }
            }
        }

        $code = strtoupper($details['error_code']);
        $statusResult = 'review'; // Por defecto revisión manual

        // 1. CLAVES ACTIVAS / VÁLIDAS:
        if ($code === '0XC004C008' || $details['is_online_key'] || $details['remaining_count'] > 0) {
            $statusResult = 'active';
        }
        // 2. CLAVES INACTIVAS:
        elseif (in_array($code, ['0XC004C004', '0XC004C003', '0XC004C060', '0XC004C017']) || stripos($rawResponse, 'Invalid Key') !== false) {
            $statusResult = 'inactive';
            if (empty($details['error_code'])) {
                $details['error_code'] = 'Invalid Key';
            }
            if (empty($details['product_name'])) {
                $details['product_name'] = 'Clave Inválida';
            }
        }

        // Categorización automática de Producto y Versión
        $descUpper = strtoupper($details['product_name']);

        if (strpos($descUpper, 'WIN') !== false || strpos($descUpper, 'WINDOWS') !== false || strpos($descUpper, 'SERVER') !== false) {
            $details['product_type'] = 'Windows';

            if (strpos($descUpper, 'SERVER 2025') !== false) $details['version'] = 'Windows Server 2025';
            elseif (strpos($descUpper, 'SERVER 2022') !== false) $details['version'] = 'Windows Server 2022';
            elseif (strpos($descUpper, 'SERVER 2019') !== false) $details['version'] = 'Windows Server 2019';
            elseif (strpos($descUpper, 'SERVER 2016') !== false) $details['version'] = 'Windows Server 2016';
            elseif (strpos($descUpper, 'SERVER 2012') !== false) $details['version'] = 'Windows Server 2012';
            elseif (strpos($descUpper, 'SERVER') !== false) $details['version'] = 'Windows Server';
            elseif (strpos($descUpper, '11') !== false) $details['version'] = 'Windows 11';
            elseif (strpos($descUpper, '10') !== false) $details['version'] = 'Windows 10';
            elseif (strpos($descUpper, '8.1') !== false) $details['version'] = 'Windows 8.1';
            elseif (strpos($descUpper, '7') !== false) $details['version'] = 'Windows 7';
            else $details['version'] = 'Windows';

        } elseif (
            strpos($descUpper, 'OFFICE') !== false || 
            strpos($descUpper, 'VISIO') !== false || 
            strpos($descUpper, 'PROJECT') !== false || 
            strpos($descUpper, 'ACCESS') !== false
        ) {
            $details['product_type'] = 'Office';

            if (strpos($descUpper, '2024') !== false || strpos($descUpper, 'OFFICE24') !== false) $details['version'] = 'Office 2024';
            elseif (strpos($descUpper, '2021') !== false || strpos($descUpper, 'OFFICE21') !== false) $details['version'] = 'Office 2021';
            elseif (strpos($descUpper, '2019') !== false || strpos($descUpper, 'OFFICE19') !== false) $details['version'] = 'Office 2019';
            elseif (strpos($descUpper, '2016') !== false || strpos($descUpper, 'OFFICE16') !== false) $details['version'] = 'Office 2016';
            elseif (strpos($descUpper, '2013') !== false || strpos($descUpper, 'OFFICE15') !== false) $details['version'] = 'Office 2013';
            elseif (strpos($descUpper, '2010') !== false || strpos($descUpper, 'OFFICE14') !== false) $details['version'] = 'Office 2010';
            elseif (strpos($descUpper, '365') !== false) $details['version'] = 'Office 365';
            elseif (strpos($descUpper, 'VISIO') !== false) $details['version'] = 'Visio';
            elseif (strpos($descUpper, 'PROJECT') !== false) $details['version'] = 'Project';
            else $details['version'] = 'Office';
        } else {
            $details['product_type'] = 'Otros';
            $details['version'] = 'Otros';
        }

        return [
            'status_result' => $statusResult,
            'details'       => $details
        ];
    }
}
