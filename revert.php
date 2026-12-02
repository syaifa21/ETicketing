<?php
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('403 Forbidden: Hanya dapat dijalankan melalui CLI.');
}
$dir = new RecursiveDirectoryIterator('.');
$iterator = new RecursiveIteratorIterator($dir);
foreach ($iterator as $file) {
    if ($file->isFile() && in_array($file->getExtension(), ['php', 'sql']) && $file->getFilename() !== 'replace.php' && $file->getFilename() !== 'revert.php') {
        $c = file_get_contents($file->getPathname());
        // match whole word booking_peserta
        if (preg_match('/\bbooking_peserta\b/', $c)) {
            $c = preg_replace('/\bbooking_peserta\b/', 'peserta', $c);
            file_put_contents($file->getPathname(), $c);
            echo "Reverted in: " . $file->getPathname() . "\n";
        }
    }
}
echo "Done.\n";
