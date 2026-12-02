<?php
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('403 Forbidden: Hanya dapat dijalankan melalui CLI.');
}
require_once 'config.php';

try {
    $sql = "CREATE TABLE IF NOT EXISTS hari_libur (
        id INT AUTO_INCREMENT PRIMARY KEY,
        tanggal DATE UNIQUE NOT NULL,
        keterangan VARCHAR(255),
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )";
    $conn->exec($sql);
    echo "Table hari_libur created successfully.";
} catch (PDOException $e) {
    echo "Error: " . $e->getMessage();
}
?>
