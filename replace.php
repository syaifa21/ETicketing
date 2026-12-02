<?php
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('403 Forbidden: Hanya dapat dijalankan melalui CLI.');
}
$dir = new RecursiveDirectoryIterator('.');
$iterator = new RecursiveIteratorIterator($dir);
foreach ($iterator as $file) {
    if ($file->isFile() && in_array($file->getExtension(), ['php', 'sql']) && $file->getFilename() !== 'replace.php') {
        $c = file_get_contents($file->getPathname());
        // match whole word peserta
        if (preg_match('/\bpeserta\b/', $c)) {
            $c = preg_replace('/\bpeserta\b/', 'booking_peserta', $c);
            file_put_contents($file->getPathname(), $c);
            echo "Replaced in: " . $file->getPathname() . "\n";
        }
    }
}
echo "Done.\n";
