<?php
/**
 * Find Missing Transcripts
 * Fetches RSS feed and identifies episodes without transcripts
 * Usage: php find_missing_transcripts.php
 * Returns: JSON array of episode titles missing transcripts
 */

// Configuration
$feedUrl = 'https://indypod.brets.app/@lonedev/feed.xml';

// Fetch the RSS feed
echo "Fetching RSS feed from: {$feedUrl}\n";

$ch = curl_init();

curl_setopt_array($ch, [
    CURLOPT_URL => $feedUrl,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_USERAGENT => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36',
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_TIMEOUT => 30,
]);

$xmlContent = curl_exec($ch);

if (curl_errno($ch)) {
    $error = curl_error($ch);
    curl_close($ch);
    die(json_encode([
        'error' => 'Failed to fetch RSS feed',
        'message' => $error
    ], JSON_PRETTY_PRINT) . "\n");
}

$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($httpCode !== 200) {
    die(json_encode([
        'error' => 'HTTP error',
        'status_code' => $httpCode,
        'message' => "Received HTTP {$httpCode} when fetching RSS feed"
    ], JSON_PRETTY_PRINT) . "\n");
}

if (empty($xmlContent)) {
    die(json_encode([
        'error' => 'Empty response',
        'message' => 'RSS feed returned no content'
    ], JSON_PRETTY_PRINT) . "\n");
}

echo "✓ RSS feed fetched successfully\n";

// Suppress XML parsing errors and handle them manually
libxml_use_internal_errors(true);

// Parse the XML
$xml = simplexml_load_string($xmlContent);

if ($xml === false) {
    $errors = libxml_get_errors();
    $errorMessages = array_map(function($error) {
        return trim($error->message);
    }, $errors);
    libxml_clear_errors();
    
    die(json_encode([
        'error' => 'XML parsing failed',
        'message' => 'Could not parse RSS feed as valid XML',
        'xml_errors' => $errorMessages
    ], JSON_PRETTY_PRINT) . "\n");
}

// Register podcast namespace if present
$namespaces = $xml->getNamespaces(true);
if (isset($namespaces['podcast'])) {
    $xml->registerXPathNamespace('podcast', $namespaces['podcast']);
}

// Array to store episodes without transcripts
$missingTranscripts = [];

// Counter for total episodes
$totalEpisodes = 0;
$episodesWithTranscripts = 0;

// Iterate through all items in the RSS feed
if (isset($xml->channel->item)) {
    foreach ($xml->channel->item as $item) {
        $totalEpisodes++;
        
        // Get episode title
        $title = (string)$item->title;
        
        // Get audio file URL from enclosure tag
        $audioUrl = null;
        if (isset($item->enclosure['url'])) {
            $audioUrl = (string)$item->enclosure['url'];
        }
        
        // Get transcription failures count
        $transcriptionFailures = null;
        if (isset($item->{'transcription-failures'})) {
            $transcriptionFailures = (int)$item->{'transcription-failures'};
        }
        
        // Check for transcript element
        // Podcasting 2.0 uses <podcast:transcript> tag
        $hasTranscript = false;
        
        // Check for podcast:transcript element
        if (isset($namespaces['podcast'])) {
            $transcripts = $item->children($namespaces['podcast'])->transcript;
            if ($transcripts && count($transcripts) > 0) {
                $hasTranscript = true;
                $episodesWithTranscripts++;
            }
        }
        
        // If no transcript found, add to missing list
        if (!$hasTranscript) {
            $missingTranscripts[] = [
                'title' => $title,
                'audio_url' => $audioUrl,
                'transcription_failures' => $transcriptionFailures
            ];
        }
    }
}

// Output results
echo "✓ Analyzed {$totalEpisodes} episodes\n";
echo "✓ Found {$episodesWithTranscripts} episodes with transcripts\n";
echo "✓ Found " . count($missingTranscripts) . " episodes missing transcripts\n\n";

// Output as JSON array
echo json_encode($missingTranscripts, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
