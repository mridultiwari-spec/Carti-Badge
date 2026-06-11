<?php
http_response_code(200);
$rawData = file_get_contents('php://input');
$data = json_decode($rawData, true);

if ($data && isset($data['shop_id'])) {
    error_log("App uninstalled for shop: " . ($data['shop_domain'] ?? 'unknown'));
}
http_response_code(200);
echo json_encode(['success' => true]);
?>