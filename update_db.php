<?php
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('403 Forbidden: Hanya dapat dijalankan melalui CLI.');
}
require_once 'config.php';

try {
    $conn->exec("ALTER TABLE jalur_wisata ADD COLUMN min_pengunjung INT DEFAULT 4 AFTER kuota_harian");
    echo "Column min_pengunjung added successfully.\n";
} catch (PDOException $e) {
    echo "Notice: " . $e->getMessage() . "\n";
}

try {
    $conn->exec("ALTER TABLE users ADD COLUMN jalur_id INT NULL AFTER role_id");
    $conn->exec("ALTER TABLE users ADD CONSTRAINT fk_user_jalur FOREIGN KEY (jalur_id) REFERENCES jalur_wisata(id) ON DELETE SET NULL");
    echo "Column jalur_id added successfully to users.\n";
} catch (PDOException $e) {
    echo "Notice: " . $e->getMessage() . "\n";
}
?>
