<?php
header("Content-Type: application/json");

try {
    require_once __DIR__ . '/config.php';
    require_once __DIR__ . '/config/database.php';
    require_once __DIR__ . '/src/PidmsService.php';

    $tokenCliente = $_GET['token'] ?? $_POST['token'] ?? '';
    $key = $_GET['key'] ?? $_POST['key'] ?? '';

    $servicio = new PidmsService($pdo, TOKEN_PROVEEDOR);
    $resultado = $servicio->procesarSolicitud($tokenCliente, $key);
    echo json_encode($resultado);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "error" => "Error interno del servidor: " . $e->getMessage()
    ]);
}

