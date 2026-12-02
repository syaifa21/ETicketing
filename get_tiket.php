<?php
session_start();
require_once 'config.php';

header('Content-Type: application/json');

$jalur_id = $_GET['jalur_id'] ?? null;

if (!$jalur_id) {
    echo json_encode([]);
    exit;
}

try {
    $stmt = $conn->prepare("SELECT * FROM tiket_custom WHERE jalur_id = ?");
    $stmt->execute([$jalur_id]);
    $tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode($tickets);
} catch (Exception $e) {
    echo json_encode([]);
}
