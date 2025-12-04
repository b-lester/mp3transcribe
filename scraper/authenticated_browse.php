<?php
/**
 * Authenticated Browser for Castopod
 * Makes authenticated requests using stored cookies
 * Usage: php authenticated_browse.php <url>
 */

// Check if URL argument is provided
if ($argc < 2) {
    die("Usage: php authenticated_browse.php <url>\n");
}

$url = $argv[1];
$cookieFile = __DIR__ . '/cookies.txt';
$outputFile = __DIR__ . '/current_output.html';

// Validate URL
if (!filter_var($url, FILTER_VALIDATE_URL)) {
    die("Error: Invalid URL provided: $url\n");
}

// Check if cookie file exists
if (!file_exists($cookieFile)) {
    die("Error: Cookie file not found at $cookieFile\n" .
        "Please run authenticate.php first to login and generate cookies.\n");
}

echo "Making authenticated request to: $url\n";
echo "Using cookies from: $cookieFile\n";

// Initialize cURL session
$ch = curl_init();

curl_setopt_array($ch, [
    CURLOPT_URL => $url,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_COOKIEFILE => $cookieFile,  // Read cookies from file
    CURLOPT_COOKIEJAR => $cookieFile,   // Save any new cookies
    CURLOPT_USERAGENT => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36',
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_HEADER => true,
    CURLOPT_TIMEOUT => 30,
]);

// Execute request
$response = curl_exec($ch);

if (curl_errno($ch)) {
    die("Error during request: " . curl_error($ch) . "\n");
}

// Get response info
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$finalUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
$headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
$contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);

// Separate headers and body
$headers = substr($response, 0, $headerSize);
$body = substr($response, $headerSize);

// Display response info
echo "HTTP Status Code: $httpCode\n";
echo "Content-Type: $contentType\n";
echo "Final URL: $finalUrl\n";
echo "Response size: " . strlen($body) . " bytes\n";

// Check if we were redirected to login page (session expired)
if (strpos($finalUrl, '/login') !== false || strpos($body, 'Email Address') !== false) {
    echo "\n⚠ Warning: You appear to be redirected to login page.\n";
    echo "Your session may have expired. Please run authenticate.php again.\n";
}

// Save the output
if (file_put_contents($outputFile, $body) !== false) {
    echo "✓ Output saved to: $outputFile\n";
} else {
    echo "✗ Error: Could not save output to $outputFile\n";
}

// Clean up
curl_close($ch);

echo "\nRequest complete.\n";
