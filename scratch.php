<?php
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('403 Forbidden: Hanya dapat dijalankan melalui CLI.');
}
$files = glob('admin/*.php');
foreach ($files as $file) {
    $content = file_get_contents($file);
    if (strpos($content, '<meta charset="UTF-8">') !== false && strpos($content, 'viewport') === false) {
        $new_content = str_replace('<meta charset="UTF-8">', "<meta charset=\"UTF-8\">\n    <meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">", $content);
        file_put_contents($file, $new_content);
        echo "Updated: $file\n";
    }
}
echo "Done.";
?>
