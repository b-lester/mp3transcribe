<?php
/**
 * Add Transcript to Episode
 * Uploads a transcript file (.vtt or .srt) to a Castopod episode
 * Usage: php add_transcript.php <episode_id> <transcript_file_path>
 */

// Check arguments
if ($argc < 3) {
    die("Usage: php add_transcript.php <episode_id> <transcript_file_path>\n" .
        "Example: php add_transcript.php 9 /path/to/transcript.vtt\n");
}

$episodeId = $argv[1];
$transcriptFile = $argv[2];

// Configuration
$podcastId = 2; // The podcast ID (from the URL structure)
$cookieFile = __DIR__ . '/cookies.txt';
$outputFile = __DIR__ . '/current_output.html';
$editUrl = "https://indypod.brets.app/cp-admin/podcasts/{$podcastId}/episodes/{$episodeId}/edit";

// Validate episode ID
if (!is_numeric($episodeId) || $episodeId <= 0) {
    die("Error: Invalid episode ID: {$episodeId}\n");
}

// Check if transcript file exists
if (!file_exists($transcriptFile)) {
    die("Error: Transcript file not found: {$transcriptFile}\n");
}

// Validate file extension
$fileExtension = strtolower(pathinfo($transcriptFile, PATHINFO_EXTENSION));
if (!in_array($fileExtension, ['vtt', 'srt'])) {
    die("Error: Transcript file must be .vtt or .srt format. Got: .{$fileExtension}\n");
}

// Check if cookie file exists
if (!file_exists($cookieFile)) {
    die("Error: Cookie file not found at {$cookieFile}\n" .
        "Please run authenticate.php first to login and generate cookies.\n");
}

echo "Adding transcript to episode {$episodeId}...\n";
echo "Transcript file: {$transcriptFile}\n";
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
    'transcript-choice' => 'upload-file', // We're uploading a file, not using remote URL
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

echo "\nStep 2: Uploading transcript file...\n";

// Step 2: Prepare multipart form data with the transcript file
$postFields = [];

// Add all form fields
foreach ($formData as $key => $value) {
    $postFields[$key] = $value;
}

// We need to manually build the multipart form data to exactly match the browser
// This is because CURLFile doesn't properly handle empty filename="" fields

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

// Helper function to add a file with content
function addFileField(&$data, $boundary, $name, $filepath, $contentType, $filename) {
    $data .= "--$boundary\r\n";
    $data .= "Content-Disposition: form-data; name=\"$name\"; filename=\"$filename\"\r\n";
    $data .= "Content-Type: $contentType\r\n\r\n";
    $data .= file_get_contents($filepath) . "\r\n";
}

// Build the form data in the exact order as the browser (from example_edit_post_payload.txt)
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
addTextField($multipartData, $boundary, 'transcript-choice', 'upload-file');
addFileField($multipartData, $boundary, 'transcript_file', $transcriptFile, 'text/' . $fileExtension, basename($transcriptFile));
addTextField($multipartData, $boundary, 'transcript_remote_url', '');
addTextField($multipartData, $boundary, 'chapters-choice', 'upload-file');
addEmptyFileField($multipartData, $boundary, 'chapters_file');
addTextField($multipartData, $boundary, 'chapters_remote_url', '');
addTextField($multipartData, $boundary, 'custom_rss', '');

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
    die("Error during upload: " . curl_error($ch) . "\n");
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
        echo "✓ Transcript uploaded successfully!\n";
        echo "✓ Redirected to: {$finalUrl}\n";
    } else {
        // Still on edit page - check for error messages in response
        if (strpos($response, 'error') !== false || strpos($response, 'Error') !== false) {
            echo "⚠ Warning: Upload may have failed. Still on edit page.\n";
            echo "Check the Castopod interface to verify the transcript was added.\n";
        } else {
            echo "✓ Transcript appears to be uploaded successfully!\n";
        }
    }
} else {
    echo "⚠ Unexpected HTTP status code: {$httpCode}\n";
    echo "The upload may have failed. Please check the Castopod interface.\n";
}

echo "\nTranscript upload process complete.\n";
