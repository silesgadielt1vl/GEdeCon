<?php
// Simple endpoint to check if server is online
header('Content-Type: application/json');
echo json_encode(['status' => 'online', 'timestamp' => time()]);
?>
