<?php
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('403 Forbidden: Hanya dapat dijalankan melalui CLI.');
}
require 'config.php';
$stmt = $conn->query("SELECT status_kunjungan, COUNT(*) as c FROM bookings GROUP BY status_kunjungan");
print_r($stmt->fetchAll(PDO::FETCH_ASSOC));
?>
