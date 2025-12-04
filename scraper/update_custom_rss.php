<?php
/**
 * Update Custom RSS for Episode
 * Updates the custom_rss field for a Castopod episode
 * Usage: php update_custom_rss.php <episode_id> <custom_rss_content>
 */

// Check arguments
if ($argc < 3) {
    die("Usage: php update_custom_rss.php <episode_id> <custom_rss_content>\n" .
        "Example: php update_custom_rss.php 9 '<transcription-failures>2</transcription-failures>'\n");
}

$episodeId = $argv[1];
$customRssContent = $argv[2];

// Configuration
$podcastId = 2; // The podcast ID (from the URL structure)
$cookieFile = __DIR__ . '/cookies.txt';
$outputFile = __DIR__ . '/current_output.html';
$editUrl = "https://indypod.brets.app/cp-admin/podcasts/{$podcastId}/episodes/{$episodeId}/edit";

// Validate episode ID
if (!is_numeric($episodeId) || $episodeId <= 0) {
    die("Error: Invalid episode ID: {$episodeId}\n");
}

// Check if cookie file exists
if (!file_exists($cookieFile)) {
    die("Error: Cookie file not found at {$cookieFile}\n" .
        "Please run authenticate.php first to login and generate cookies.\n");
}

echo "Updating custom RSS for episode {$episodeId}...\n";
echo "Custom RSS content: {$customRssContent}\n";
echo "Edit URL: {$editUrl}\n\n";

// Step 1: Fetch the edit page to get CSRF token and current form data
echo "Step 1: Fetching edit page to get CSRF token...\n";

$ch = curl_init();

curl_setopt_array($ch, [
    CURLOPT_URL => $editUrl,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_COOKIEFILE => $cookieFile,
    CURLOPT_COOKIEJAR => $cookieFile,
    CURLOPT_USERAGENT => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36',
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
]);

$editPageHtml = curl_exec($ch);

if (curl_errno($ch)) {
    curl_close($ch);
    die("Error fetching edit page: " . curl_error($ch) . "\n");
}

$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
if ($httpCode !== 200) {
    curl_close($ch);
    die("Error: Received HTTP {$httpCode} when fetching edit page\n");
}

// Extract CSRF token
$csrfToken = null;
if (preg_match('/<input[^>]+name=["\']csrf_test_name["\'][^>]+value=["\']([^"\']+)["\']/', $editPageHtml, $matches)) {
    $csrfToken = $matches[1];
} elseif (preg_match('/<input[^>]+value=["\']([^"\']+)["\'][^>]+name=["\']csrf_test_name["\']/', $editPageHtml, $matches)) {
    $csrfToken = $matches[1];
}

if (!$csrfToken) {
    curl_close($ch);
    die("Error: Could not find CSRF token in edit page\n");
}

echo "✓ Found CSRF token: " . substr($csrfToken, 0, 20) . "...\n";

// Extract current form values that we need to preserve
$formData = [
    'csrf_test_name' => $csrfToken,
];

// Extract title (required field)
if (preg_match('/<input[^>]+name=["\']title["\'][^>]+value=["\']([^"\']+)["\']/', $editPageHtml, $matches)) {
    $formData['title'] = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    echo "✓ Preserved episode title: {$formData['title']}\n";
}

// Extract slug (required field)
if (preg_match('/<input[^>]+name=["\']slug["\'][^>]+value=["\']([^"\']+)["\']/', $editPageHtml, $matches)) {
    $formData['slug'] = $matches[1];
    echo "✓ Preserved slug: {$formData['slug']}\n";
}

// Extract description (required field)
if (preg_match('/<textarea[^>]+name=["\']description["\'][^>]*>([^<]*)<\/textarea>/', $editPageHtml, $matches)) {
    $formData['description'] = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    echo "✓ Preserved description\n";
}

// Extract episode number if present
if (preg_match('/<input[^>]+name=["\']episode_number["\'][^>]+value=["\']([^"\']+)["\']/', $editPageHtml, $matches)) {
    if (!empty($matches[1])) {
        $formData['episode_number'] = $matches[1];
        echo "✓ Preserved episode number: {$formData['episode_number']}\n";
    }
}

// Extract type (full/trailer/bonus)
if (preg_match('/<input[^>]+type=["\']radio["\'][^>]+name=["\']type["\'][^>]+value=["\']([^"\']+)["\'][^>]*checked/', $editPageHtml, $matches)) {
    $formData['type'] = $matches[1];
    echo "✓ Preserved episode type: {$formData['type']}\n";
}

// Extract parental advisory
if (preg_match('/<input[^>]+type=["\']radio["\'][^>]+name=["\']parental_advisory["\'][^>]+value=["\']([^"\']+)["\'][^>]*checked/', $editPageHtml, $matches)) {
    $formData['parental_advisory'] = $matches[1];
    echo "✓ Preserved parental advisory: {$formData['parental_advisory']}\n";
}

// Extract current transcript choice and remote URL if present
$transcriptChoice = 'remote-url'; // Default
$transcriptRemoteUrl = '';
if (preg_match('/<input[^>]+type=["\']radio["\'][^>]+name=["\']transcript-choice["\'][^>]+value=["\']([^"\']+)["\'][^>]*checked/', $editPageHtml, $matches)) {
    $transcriptChoice = $matches[1];
    echo "✓ Preserved transcript choice: {$transcriptChoice}\n";
}
if (preg_match('/<input[^>]+name=["\']transcript_remote_url["\'][^>]+value=["\']([^"\']*)["\']/', $editPageHtml, $matches)) {
    $transcriptRemoteUrl = $matches[1];
    if (!empty($transcriptRemoteUrl)) {
        echo "✓ Preserved transcript remote URL\n";
    }
}

// Extract current chapters choice and remote URL if present
$chaptersChoice = 'remote-url'; // Default
$chaptersRemoteUrl = '';
if (preg_match('/<input[^>]+type=["\']radio["\'][^>]+name=["\']chapters-choice["\'][^>]+value=["\']([^"\']+)["\'][^>]*checked/', $editPageHtml, $matches)) {
    $chaptersChoice = $matches[1];
    echo "✓ Preserved chapters choice: {$chaptersChoice}\n";
}
if (preg_match('/<input[^>]+name=["\']chapters_remote_url["\'][^>]+value=["\']([^"\']*)["\']/', $editPageHtml, $matches)) {
    $chaptersRemoteUrl = $matches[1];
    if (!empty($chaptersRemoteUrl)) {
        echo "✓ Preserved chapters remote URL\n";
    }
}

echo "\nStep 2: Updating custom RSS field...\n";

// Step 2: Prepare multipart form data with the custom RSS content
$postFields = [];

// Add all form fields
foreach ($formData as $key => $value) {
    $postFields[$key] = $value;
}

// We need to manually build the multipart form data to exactly match the browser
$boundary = '----WebKitFormBoundary' . bin2hex(random_bytes(16));
$multipartData = '';

// Helper function to add a text field
function addTextField(&$data, $boundary, $name, $value) {
    $data .= "--$boundary\r\n";
    $data .= "Content-Disposition: form-data; name=\"$name\"\r\n\r\n";
    $data .= $value . "\r\n";
}

// Helper function to add an empty file field (filename="")
function addEmptyFileField(&$data, $boundary, $name) {
    $data .= "--$boundary\r\n";
    $data .= "Content-Disposition: form-data; name=\"$name\"; filename=\"\"\r\n";
    $data .= "Content-Type: application/octet-stream\r\n\r\n";
    $data .= "\r\n";
}

// Build the form data in the exact order as the browser
addTextField($multipartData, $boundary, 'csrf_test_name', $formData['csrf_test_name']);
addEmptyFileField($multipartData, $boundary, 'audio_file');
addEmptyFileField($multipartData, $boundary, 'cover');
addTextField($multipartData, $boundary, 'title', $formData['title']);
addTextField($multipartData, $boundary, 'slug', $formData['slug']);
addTextField($multipartData, $boundary, 'season_number', '');
addTextField($multipartData, $boundary, 'episode_number', isset($formData['episode_number']) ? $formData['episode_number'] : '');
addTextField($multipartData, $boundary, 'type', $formData['type']);
addTextField($multipartData, $boundary, 'parental_advisory', $formData['parental_advisory']);
addTextField($multipartData, $boundary, 'description', $formData['description']);
addTextField($multipartData, $boundary, 'description_footer', '');
addTextField($multipartData, $boundary, 'location_name', '');
addTextField($multipartData, $boundary, 'transcript-choice', $transcriptChoice);
addEmptyFileField($multipartData, $boundary, 'transcript_file');
addTextField($multipartData, $boundary, 'transcript_remote_url', $transcriptRemoteUrl);
addTextField($multipartData, $boundary, 'chapters-choice', $chaptersChoice);
addEmptyFileField($multipartData, $boundary, 'chapters_file');
addTextField($multipartData, $boundary, 'chapters_remote_url', $chaptersRemoteUrl);
addTextField($multipartData, $boundary, 'custom_rss', $customRssContent);

// Close the multipart boundary
$multipartData .= "--$boundary--\r\n";

echo "✓ Built multipart form data (" . strlen($multipartData) . " bytes)\n";

// Submit the form with manually-built multipart data
curl_setopt_array($ch, [
    CURLOPT_URL => $editUrl,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $multipartData,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_COOKIEJAR => $cookieFile,
    CURLOPT_COOKIEFILE => $cookieFile,
    CURLOPT_USERAGENT => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36',
    CURLOPT_REFERER => $editUrl,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_HEADER => true,
    CURLOPT_HTTPHEADER => [
        'Content-Type: multipart/form-data; boundary=' . $boundary,
    ],
]);

$response = curl_exec($ch);

if (curl_errno($ch)) {
    curl_close($ch);
    die("Error during update: " . curl_error($ch) . "\n");
}

$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$finalUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
$headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);

// Separate headers and body
$headers = substr($response, 0, $headerSize);
$body = substr($response, $headerSize);

// Save response to file
file_put_contents($outputFile, $body);
echo "✓ Response saved to: {$outputFile}\n";

curl_close($ch);

// Check results
echo "HTTP Status Code: {$httpCode}\n";
echo "Final URL: {$finalUrl}\n";

if ($httpCode == 200 || $httpCode == 302 || $httpCode == 303) {
    // Check if we were redirected away from the edit page (usually means success)
    if (strpos($finalUrl, '/edit') === false) {
        echo "✓ Custom RSS updated successfully!\n";
        echo "✓ Redirected to: {$finalUrl}\n";
    } else {
        // Still on edit page - check for error messages in response
        if (strpos($response, 'error') !== false || strpos($response, 'Error') !== false) {
            echo "⚠ Warning: Update may have failed. Still on edit page.\n";
            echo "Check the Castopod interface to verify the custom RSS was updated.\n";
        } else {
            echo "✓ Custom RSS appears to be updated successfully!\n";
        }
    }
} else {
    echo "⚠ Unexpected HTTP status code: {$httpCode}\n";
    echo "The update may have failed. Please check the Castopod interface.\n";
}

echo "\nCustom RSS update process complete.\n";
