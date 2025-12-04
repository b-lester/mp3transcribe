<?php
/**
 * Download audio file from URL and save to local directory
 * Usage: php download_audio.php <url>
 */

if ($argc < 2) {
    die("Usage: php download_audio.php <url>\n");
}

$url = $argv[1];

// Validate URL
if (!filter_var($url, FILTER_VALIDATE_URL)) {
    die("Error: Invalid URL provided\n");
}

// Extract filename from URL or generate one
$urlPath = parse_url($url, PHP_URL_PATH);
$filename = basename($urlPath);

// If no filename in URL, generate one based on timestamp
if (empty($filename) || strpos($filename, '.') === false) {
    $filename = 'audio_' . date('Ymd_His') . '.mp3';
}

// Ensure the filename is safe
$filename = preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename);

// Set the full path (current directory)
$filepath = __DIR__ . '/' . $filename;

echo "Downloading from: $url\n";
echo "Saving to: $filepath\n";

// Download the file using cURL
$ch = curl_init($url);
$fp = fopen($filepath, 'wb');

if ($fp === false) {
    die("Error: Could not open file for writing: $filepath\n");
}

curl_setopt($ch, CURLOPT_FILE, $fp);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 600); // 10 minutes timeout
curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36');

// Execute the download
$success = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$error = curl_error($ch);

curl_close($ch);
fclose($fp);

if (!$success || $httpCode !== 200) {
    unlink($filepath); // Remove incomplete file
    die("Error downloading file. HTTP Code: $httpCode, Error: $error\n");
}

$filesize = filesize($filepath);
echo "Download complete!\n";
echo "File size: " . number_format($filesize) . " bytes\n";
echo "$filepath\n";

// Return the filepath as the last line for easy parsing
return $filepath;