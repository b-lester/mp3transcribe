<?php
/**
 * Extract Episode Information
 * Parses episode list HTML to extract episode IDs and titles
 * Returns JSON array of episode objects
 */

// Configuration
$inputFile = $argv[1] ?? __DIR__ . '/current_output.html';

// Check if input file exists
if (!file_exists($inputFile)) {
    die(json_encode([
        'error' => 'Input file not found',
        'file' => $inputFile,
        'message' => 'Please run authenticated_browse.php first to fetch the episodes page'
    ], JSON_PRETTY_PRINT) . "\n");
}

// Read the HTML content
$html = file_get_contents($inputFile);

if ($html === false) {
    die(json_encode([
        'error' => 'Could not read input file',
        'file' => $inputFile
    ], JSON_PRETTY_PRINT) . "\n");
}

// Array to store episodes
$episodes = [];

// Regex pattern to extract episode information
// Looking for: href="/cp-admin/podcasts/2/episodes/{ID}" followed by the title
// Pattern captures the episode ID and the full title (including HTML entities)
$pattern = '/<a[^>]+href="\/cp-admin\/podcasts\/\d+\/episodes\/(\d+)"[^>]*>.*?<span[^>]+class="[^"]*truncate[^"]*group-hover:underline[^"]*">([^<]+)<\/span>/s';

if (preg_match_all($pattern, $html, $matches, PREG_SET_ORDER)) {
    foreach ($matches as $match) {
        $id = (int)$match[1];
        $title = html_entity_decode(trim($match[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        
        // Add to episodes array (avoid duplicates by using ID as key)
        if (!isset($episodes[$id])) {
            $episodes[$id] = [
                'id' => $id,
                'title' => $title
            ];
        }
    }
    
    // Convert associative array to indexed array and sort by ID descending (newest first)
    $episodes = array_values($episodes);
    usort($episodes, function($a, $b) {
        return $b['id'] - $a['id'];
    });
    
    // Output as JSON
    echo json_encode($episodes, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
    
    // Also log summary to stderr
    //fwrite(STDERR, "✓ Extracted " . count($episodes) . " episodes\n");
} else {
    // No matches found
    echo json_encode([
        'error' => 'No episodes found',
        'message' => 'Could not extract episode information from HTML',
        'episodes' => []
    ], JSON_PRETTY_PRINT) . "\n";
    
    fwrite(STDERR, "✗ No episodes found in HTML\n");
}
