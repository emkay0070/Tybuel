<?php
$f = fopen(__DIR__ . '/storage/logs/laravel.log', 'r');
fseek($f, -200000, SEEK_END);
$content = fread($f, 200000);
fclose($f);

if (preg_match('/SQLSTATE\[42501\].*?specialists.*?\n(#\d+.*?\n)+/s', $content, $m)) {
    echo "Found stack trace:\n" . $m[0] . "\n";
} else {
    echo "Not found with first regex, searching for 'specialists' and '42501'...\n";
    $lines = explode("\n", $content);
    $recording = false;
    $count = 0;
    foreach ($lines as $line) {
        if (str_contains($line, 'specialists') && str_contains($line, '42501')) {
            $recording = true;
        }
        if ($recording) {
            echo $line . "\n";
            $count++;
            if ($count > 30) break;
        }
    }
}
