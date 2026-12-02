<?php
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('403 Forbidden: Hanya dapat dijalankan melalui CLI.');
}
require_once 'config.php';

try {
    // Add columns
    $sql1 = "ALTER TABLE jalur_wisata ADD COLUMN harga_wni_weekend DECIMAL(10, 2) DEFAULT 0 AFTER harga_wni";
    $conn->exec($sql1);
    echo "Added harga_wni_weekend.<br>";
} catch (PDOException $e) {
    echo "harga_wni_weekend might already exist or error: " . $e->getMessage() . "<br>";
}

try {
    $sql2 = "ALTER TABLE jalur_wisata ADD COLUMN harga_wna_weekend DECIMAL(10, 2) DEFAULT 0 AFTER harga_wna";
    $conn->exec($sql2);
    echo "Added harga_wna_weekend.<br>";
} catch (PDOException $e) {
    echo "harga_wna_weekend might already exist or error: " . $e->getMessage() . "<br>";
}
?>
