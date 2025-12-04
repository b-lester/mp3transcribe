<?php
/**
 * Main Scraper Script
 * Orchestrates the process of finding and processing episodes missing transcripts
 * 
 * Usage: 
 *   php scraper.php                    - Process first episode missing transcript
 *   php scraper.php "Episode Title"    - Process specific episode by title
 */

// Get the directory of this script
$scriptDir = __DIR__;

// Check if an episode title was provided as argument
$targetEpisodeTitle = $argc > 1 ? $argv[1] : null;

$firstEpisodeTitle = null;
$firstEpisodeUrl = null;
$transcriptionFailures = 0; // Track transcription failure count

if ($targetEpisodeTitle !== null) {
    // User provided a specific episode title - fetch from RSS feed
    echo "Looking for specific episode: {$targetEpisodeTitle}\n";
    
    $feedUrl = 'https://indypod.brets.app/@lonedev/feed.xml';
    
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
        die("Error: Failed to fetch RSS feed: {$error}\n");
    }
    
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($httpCode !== 200) {
        die("Error: RSS feed returned HTTP {$httpCode}\n");
    }
    
    if (empty($xmlContent)) {
        die("Error: RSS feed is empty\n");
    }
    
    echo "✓ RSS feed fetched successfully\n";
    
    // Parse the XML
    libxml_use_internal_errors(true);
    $xml = simplexml_load_string($xmlContent);
    
    if ($xml === false) {
        $errors = libxml_get_errors();
        $errorMessages = array_map(function($error) {
            return $error->message;
        }, $errors);
        libxml_clear_errors();
        die("Error: Failed to parse RSS XML: " . implode(", ", $errorMessages) . "\n");
    }
    
    // Register namespaces
    $namespaces = $xml->getNamespaces(true);
    
    echo "Searching for episode in RSS feed...\n";
    
    // Search through all items
    $found = false;
    foreach ($xml->channel->item as $item) {
        $itemTitle = (string)$item->title;
        
        // Check if this is the episode we're looking for (case-insensitive match)
        if (strcasecmp($itemTitle, $targetEpisodeTitle) === 0) {
            $firstEpisodeTitle = $itemTitle;
            
            // Get the audio URL from enclosure
            if (isset($item->enclosure)) {
                $firstEpisodeUrl = (string)$item->enclosure['url'];
            }
            
            // Get current transcription failures count
            if (isset($item->{'transcription-failures'})) {
                $transcriptionFailures = (int)$item->{'transcription-failures'};
                echo "  Current transcription failures: {$transcriptionFailures}\n";
            }
            
            if ($firstEpisodeUrl) {
                echo "✓ Found matching episode in RSS feed\n";
                echo "  Title: {$firstEpisodeTitle}\n";
                echo "  Audio URL: {$firstEpisodeUrl}\n";
                $found = true;
                break;
            }
        }
    }
    
    if (!$found) {
        die("Error: Could not find episode with title: {$targetEpisodeTitle}\n");
    }
    
} else {
    // No specific title provided - find first episode missing transcript
    echo "Checking for episodes missing transcripts...\n";
    
    $findScriptPath = $scriptDir . '/find_missing_transcripts.php';
    
    // Execute the script and capture output
    $output = shell_exec("php " . escapeshellarg($findScriptPath) . " 2>&1");
    
    if ($output === null) {
        echo "Error: Failed to execute find_missing_transcripts.php\n";
        exit(1);
    }
    
    // Extract JSON from output (skip any echo statements before the JSON)
    // Find the last occurrence of '[' which should be the start of our JSON array
    $jsonStart = strrpos($output, '[');
    if ($jsonStart === false) {
        echo "Error: No JSON array found in output\n";
        echo "Output was:\n{$output}\n";
        exit(1);
    }
    
    $jsonOutput = substr($output, $jsonStart);
    
    // Decode the JSON
    $episodes = json_decode($jsonOutput, true);
    
    // Check if JSON decoding was successful
    if (json_last_error() !== JSON_ERROR_NONE) {
        echo "Error: Failed to parse JSON from find_missing_transcripts.php\n";
        echo "JSON Error: " . json_last_error_msg() . "\n";
        echo "Output was:\n{$output}\n";
        exit(1);
    }
    
    // Check if we got an array
    if (!is_array($episodes)) {
        echo "Error: Expected JSON array but got " . gettype($episodes) . "\n";
        exit(1);
    }
    
    // Process the results
    if (count($episodes) > 0) {
        echo "✓ Found " . count($episodes) . " episode(s) missing transcripts\n";
        
        // Find the first episode with fewer than 3 transcription failures
        $selectedEpisode = null;
        $skippedCount = 0;
        
        foreach ($episodes as $episode) {
            $failures = $episode['transcription_failures'] ?? 0;
            
            if ($failures >= 3) {
                $skippedCount++;
                echo "  Skipping '{$episode['title']}' - too many failures ({$failures})\n";
                continue;
            }
            
            // Found an episode with < 3 failures
            $selectedEpisode = $episode;
            break;
        }
        
        if ($selectedEpisode === null) {
            echo "\n⚠ All episodes missing transcripts have 3+ transcription failures.\n";
            echo "Skipped {$skippedCount} episode(s).\n";
            echo "To process a specific episode despite failures, run:\n";
            echo "  php scraper.php \"Episode Title\"\n";
            exit(0);
        }
        
        // Store the selected episode's details
        $firstEpisodeTitle = $selectedEpisode['title'] ?? null;
        $firstEpisodeUrl = $selectedEpisode['audio_url'] ?? null;
        $transcriptionFailures = $selectedEpisode['transcription_failures'] ?? 0;
        
        if ($firstEpisodeTitle && $firstEpisodeUrl) {
            if ($skippedCount > 0) {
                echo "  Skipped {$skippedCount} episode(s) with 3+ failures\n";
            }
            echo "\nSelected episode to process:\n";
            echo "  Title: {$firstEpisodeTitle}\n";
            echo "  Audio URL: {$firstEpisodeUrl}\n";
            echo "  Transcription failures: {$transcriptionFailures}\n";
        } else {
            echo "Warning: Selected episode missing title or audio_url\n";
            exit(1);
        }
    } else {
        echo "✓ All episodes have transcripts! Nothing to do.\n";
        exit();
    }
}

// now proceed to authenticate
echo "\n--- Authentication Phase ---\n";

$cookieFile = $scriptDir . '/cookies.txt';

// Delete existing cookies.txt if it exists
if (file_exists($cookieFile)) {
    echo "Deleting existing cookies.txt...\n";
    if (!unlink($cookieFile)) {
        echo "Error: Failed to delete cookies.txt\n";
        exit(1);
    }
    echo "✓ Deleted old cookies.txt\n";
}

// Call authenticate.php
echo "Running authentication...\n";

$authenticateScriptPath = $scriptDir . '/authenticate.php';
$authOutput = shell_exec("php " . escapeshellarg($authenticateScriptPath) . " 2>&1");

if ($authOutput === null) {
    echo "Error: Failed to execute authenticate.php\n";
    exit(1);
}

echo $authOutput;

// Check if authentication succeeded by verifying cookies.txt was created
if (!file_exists($cookieFile)) {
    echo "Error: Authentication failed - cookies.txt not found\n";
    echo "Authentication must have failed.\n";
    exit(1);
}

echo "✓ Authentication successful - cookies.txt created\n";

// now that we are authenticated, lets get the episodes list:
echo "\n--- Fetching Episodes List ---\n";

$episodesUrl = 'https://indypod.brets.app/cp-admin/podcasts/2/episodes';
$authenticatedBrowseScriptPath = $scriptDir . '/authenticated_browse.php';

echo "Fetching episodes from: {$episodesUrl}\n";

$browseOutput = shell_exec("php " . escapeshellarg($authenticatedBrowseScriptPath) . " " . escapeshellarg($episodesUrl) . " 2>&1");

if ($browseOutput === null) {
    echo "Error: Failed to execute authenticated_browse.php\n";
    exit(1);
}

echo $browseOutput;

// Check if current_output.html was created/updated
$outputFile = $scriptDir . '/current_output.html';
if (!file_exists($outputFile)) {
    echo "Error: Episodes list not saved - current_output.html not found\n";
    exit(1);
}

echo "✓ Episodes list retrieved successfully\n";

// now lets find the matching internal id to the episode title
echo "\n--- Extracting Episode IDs ---\n";

$extractEpisodesScriptPath = $scriptDir . '/extract_episodes.php';

echo "Parsing episodes from HTML...\n";

$extractOutput = shell_exec("php " . escapeshellarg($extractEpisodesScriptPath) . " 2>&1");

if ($extractOutput === null) {
    echo "Error: Failed to execute extract_episodes.php\n";
    exit(1);
}

// Extract JSON from output (skip any stderr messages)
$jsonStart = strrpos($extractOutput, '[');
if ($jsonStart === false) {
    echo "Error: No JSON array found in extract_episodes.php output\n";
    echo "Output was:\n{$extractOutput}\n";
    exit(1);
}

$extractJsonOutput = substr($extractOutput, $jsonStart);
$allEpisodes = json_decode($extractJsonOutput, true);

// Check if JSON decoding was successful
if (json_last_error() !== JSON_ERROR_NONE) {
    echo "Error: Failed to parse JSON from extract_episodes.php\n";
    echo "JSON Error: " . json_last_error_msg() . "\n";
    exit(1);
}

if (!is_array($allEpisodes)) {
    echo "Error: Expected JSON array but got " . gettype($allEpisodes) . "\n";
    exit(1);
}

echo "✓ Extracted " . count($allEpisodes) . " episodes from HTML\n";

// Find the episode ID matching our first episode title
$matchedEpisodeId = null;

foreach ($allEpisodes as $episode) {
    if (isset($episode['title']) && $episode['title'] === $firstEpisodeTitle) {
        $matchedEpisodeId = $episode['id'];
        echo "✓ Found matching episode ID: {$matchedEpisodeId}\n";
        echo "  Title: {$episode['title']}\n";
        break;
    }
}

if ($matchedEpisodeId === null) {
    echo "Error: Could not find episode ID for title: {$firstEpisodeTitle}\n";
    echo "This episode may not exist in the Castopod admin panel.\n";
    exit(1);
}

// now we need to download the audio file, break it up if needed, transcribe, and upload
echo "\n--- Audio Processing Phase ---\n";

// Step 1: Download the MP3 file
echo "Step 1: Downloading audio file...\n";
echo "  URL: {$firstEpisodeUrl}\n";

$downloadScriptPath = $scriptDir . '/download_audio.php';
$downloadOutput = shell_exec("php " . escapeshellarg($downloadScriptPath) . " " . escapeshellarg($firstEpisodeUrl) . " 2>&1");

if ($downloadOutput === null) {
    echo "Error: Failed to execute download_audio.php\n";
    exit(1);
}

echo $downloadOutput;

// Extract the filepath from the last line of output
$outputLines = explode("\n", trim($downloadOutput));
$mp3FilePath = null;
foreach (array_reverse($outputLines) as $line) {
    if (file_exists($line)) {
        $mp3FilePath = $line;
        break;
    }
}

if ($mp3FilePath === null || !file_exists($mp3FilePath)) {
    echo "Error: Could not find downloaded MP3 file ($mp3FilePath)\n";
    exit(1);
}

echo "✓ Downloaded to: {$mp3FilePath}\n";

// Step 2: Break up the audio file if needed
echo "\nStep 2: Checking if audio needs to be split...\n";

$breakupScriptPath = $scriptDir . '/breakup_audio.php';
$maxBytes = 10000000;//26214400; // Whisper API limit

$breakupOutput = shell_exec("php " . escapeshellarg($breakupScriptPath) . " " . escapeshellarg($mp3FilePath) . " " . $maxBytes . " 2>&1");

if ($breakupOutput === null) {
    echo "Error: Failed to execute breakup_audio.php\n";
    exit(1);
}

echo $breakupOutput;

$segmentsDir = $scriptDir . '/segments';
$needsSegmentation = is_dir($segmentsDir);

// Step 3: Transcribe each segment or the original file
echo "\nStep 3: Transcribing audio...\n";

$transcriptFiles = [];
$transScriptPath = dirname($scriptDir) . '/transurl.php';
$transcriptionSucceeded = true; // Track if transcription succeeded

if ($needsSegmentation) {
    echo "Processing multiple segments...\n";
    
    // Get all segment files
    $segmentFiles = glob($segmentsDir . '/*.mp3');
    sort($segmentFiles); // Ensure correct order
    
    echo "Found " . count($segmentFiles) . " segment(s)\n";
    
    foreach ($segmentFiles as $index => $segmentFile) {
        echo "\n  Transcribing segment " . ($index + 1) . "/" . count($segmentFiles) . "...\n";
        echo "  File: " . basename($segmentFile) . "\n";
        
        $transcriptOutput = shell_exec("php " . escapeshellarg($transScriptPath) . " " . escapeshellarg($segmentFile) . " 2>&1");
        
        if ($transcriptOutput === null) {
            echo "  Error: Failed to transcribe segment\n";
            $transcriptionSucceeded = false;
            break;
        }
        
        // Extract the VTT filepath from the output
        if (preg_match('/Transcript saved to: (.+\.vtt)/', $transcriptOutput, $matches)) {
            $vttFile = trim($matches[1]);
            if (file_exists($vttFile)) {
                $transcriptFiles[] = $vttFile;
                echo "  ✓ Segment transcribed: {$vttFile}\n";
            } else {
                echo "  Error: VTT file not found: {$vttFile}\n";
                $transcriptionSucceeded = false;
                break;
            }
        } else {
            echo "  Error: Could not find VTT filepath in transcription output\n";
            echo "  Output:\n{$transcriptOutput}\n";
            $transcriptionSucceeded = false;
            break;
        }
    }
} else {
    echo "File is small enough, transcribing as single file...\n";
    
    $transcriptOutput = shell_exec("php " . escapeshellarg($transScriptPath) . " " . escapeshellarg($mp3FilePath) . " 2>&1");
    
    if ($transcriptOutput === null) {
        echo "Error: Failed to transcribe audio file\n";
        $transcriptionSucceeded = false;
    } else {
        // Extract the VTT filepath from the output
        if (preg_match('/Transcript saved to: (.+\.vtt)/', $transcriptOutput, $matches)) {
            $vttFile = trim($matches[1]);
            if (file_exists($vttFile)) {
                $transcriptFiles[] = $vttFile;
                echo "✓ Audio transcribed: {$vttFile}\n";
            } else {
                echo "Error: VTT file not found: {$vttFile}\n";
                $transcriptionSucceeded = false;
            }
        } else {
            echo "Error: Could not find VTT filepath in transcription output\n";
            echo "Output:\n{$transcriptOutput}\n";
            $transcriptionSucceeded = false;
        }
    }
}

// Check if transcription failed
if (!$transcriptionSucceeded) {
    echo "\n⚠ Transcription failed!\n";
    
    // Increment transcription failures count
    $transcriptionFailures++;
    echo "Updating transcription failures count to: {$transcriptionFailures}\n";
    
    // Update custom RSS field with the new failure count
    $customRssContent = "<transcription-failures>{$transcriptionFailures}</transcription-failures>";
    $updateCustomRssScriptPath = $scriptDir . '/update_custom_rss.php';
    
    $updateOutput = shell_exec("php " . escapeshellarg($updateCustomRssScriptPath) . " " . escapeshellarg($matchedEpisodeId) . " " . escapeshellarg($customRssContent) . " 2>&1");
    
    if ($updateOutput !== null) {
        echo $updateOutput;
        echo "\n✓ Custom RSS field updated with failure count\n";
    } else {
        echo "⚠ Warning: Failed to update custom RSS field\n";
    }
    
    echo "\nScraper stopped due to transcription failure.\n";
    exit(1);
}

// Step 4: Combine VTT files if there are multiple segments
echo "\nStep 4: Processing transcript file(s)...\n";

$finalVttFile = null;

if (count($transcriptFiles) > 1) {
    echo "Combining " . count($transcriptFiles) . " VTT files...\n";
    
    // Create combined VTT file
    $episodeTitleSlug = preg_replace('/[^a-z0-9]+/', '-', strtolower($firstEpisodeTitle));
    $finalVttFile = dirname($scriptDir) . '/' . $episodeTitleSlug . '_combined_' . date('Ymd_His') . '.vtt';
    
    // Get duration of each segment audio file to calculate proper offsets
    $segmentFiles = glob($segmentsDir . '/*.mp3');
    sort($segmentFiles);
    
    $segmentDurations = [];
    foreach ($segmentFiles as $segmentFile) {
        // Use ffprobe to get duration
        $cmd = sprintf(
            'ffprobe -v quiet -print_format json -show_format %s',
            escapeshellarg($segmentFile)
        );
        $json = shell_exec($cmd);
        $data = json_decode($json, true);
        
        if (isset($data['format']['duration'])) {
            $segmentDurations[] = (float)$data['format']['duration'];
        } else {
            echo "Warning: Could not get duration for " . basename($segmentFile) . ", using 0\n";
            $segmentDurations[] = 0.0;
        }
    }
    
    $combinedContent = "WEBVTT\n\n";
    $timeOffset = 0.0;
    
    foreach ($transcriptFiles as $index => $vttFile) {
        echo "  Processing: " . basename($vttFile) . " (offset: " . number_format($timeOffset, 3) . "s)\n";
        
        $content = file_get_contents($vttFile);
        if ($content === false) {
            echo "Error: Failed to read VTT file: {$vttFile}\n";
            exit(1);
        }
        
        // Remove the WEBVTT header and any blank lines at the start
        $content = preg_replace('/^WEBVTT\s*\n+/', '', $content);
        
        // Parse and adjust timestamps
        $lines = explode("\n", $content);
        $adjustedLines = [];
        
        foreach ($lines as $line) {
            // Match timestamp lines like "00:00:00.000 --> 00:00:05.000"
            if (preg_match('/^(\d{2}):(\d{2}):(\d{2})\.(\d{3})\s+-->\s+(\d{2}):(\d{2}):(\d{2})\.(\d{3})/', $line, $matches)) {
                // Convert start time to seconds
                $startHours = (int)$matches[1];
                $startMinutes = (int)$matches[2];
                $startSeconds = (int)$matches[3];
                $startMillis = (int)$matches[4];
                $startTotal = $startHours * 3600 + $startMinutes * 60 + $startSeconds + $startMillis / 1000.0;
                
                // Convert end time to seconds
                $endHours = (int)$matches[5];
                $endMinutes = (int)$matches[6];
                $endSeconds = (int)$matches[7];
                $endMillis = (int)$matches[8];
                $endTotal = $endHours * 3600 + $endMinutes * 60 + $endSeconds + $endMillis / 1000.0;
                
                // Add offset
                $newStart = $startTotal + $timeOffset;
                $newEnd = $endTotal + $timeOffset;
                
                // Format back to timestamp - fix precision issues
                $startHoursNew = (int)floor($newStart / 3600);
                $startMinutesNew = (int)floor(fmod($newStart, 3600) / 60);
                $startSecondsNew = (int)floor(fmod($newStart, 60));
                $startMillisNew = (int)round((fmod($newStart, 1)) * 1000);
                
                $endHoursNew = (int)floor($newEnd / 3600);
                $endMinutesNew = (int)floor(fmod($newEnd, 3600) / 60);
                $endSecondsNew = (int)floor(fmod($newEnd, 60));
                $endMillisNew = (int)round((fmod($newEnd, 1)) * 1000);
                
                $newStartFormatted = sprintf(
                    "%02d:%02d:%02d.%03d",
                    $startHoursNew,
                    $startMinutesNew,
                    $startSecondsNew,
                    $startMillisNew
                );
                
                $newEndFormatted = sprintf(
                    "%02d:%02d:%02d.%03d",
                    $endHoursNew,
                    $endMinutesNew,
                    $endSecondsNew,
                    $endMillisNew
                );
                
                $adjustedLines[] = "$newStartFormatted --> $newEndFormatted";
            } else {
                $adjustedLines[] = $line;
            }
        }
        
        $combinedContent .= implode("\n", $adjustedLines) . "\n\n";
        
        // Update offset for next segment using actual audio duration
        if (isset($segmentDurations[$index])) {
            $timeOffset += $segmentDurations[$index];
        }
    }
    
    // Save combined VTT file
    if (file_put_contents($finalVttFile, $combinedContent) === false) {
        echo "Error: Failed to write combined VTT file\n";
        exit(1);
    }
    
    echo "✓ Combined VTT file created: {$finalVttFile}\n";
    
} else {
    // Only one VTT file, use it directly
    $finalVttFile = $transcriptFiles[0];
    echo "✓ Using single VTT file: {$finalVttFile}\n";
}

// Step 5: Upload the transcript using add_transcript.php
echo "\nStep 5: Uploading transcript to Castopod...\n";
echo "  Episode ID: {$matchedEpisodeId}\n";
echo "  VTT File: {$finalVttFile}\n";

$addTranscriptScriptPath = $scriptDir . '/add_transcript.php';
$uploadOutput = shell_exec("php " . escapeshellarg($addTranscriptScriptPath) . " " . escapeshellarg($matchedEpisodeId) . " " . escapeshellarg($finalVttFile) . " 2>&1");

if ($uploadOutput === null) {
    echo "Error: Failed to execute add_transcript.php\n";
    exit(1);
}

echo $uploadOutput;

// Check if upload was successful
if (strpos($uploadOutput, 'successfully') !== false || strpos($uploadOutput, '✓') !== false) {
    echo "\n✓ Transcript uploaded successfully!\n";
    
    // Reset transcription failures count to 0 on success
    if ($transcriptionFailures > 0) {
        echo "Resetting transcription failures count to 0...\n";
        
        $customRssContent = "<transcription-failures>0</transcription-failures>";
        $updateCustomRssScriptPath = $scriptDir . '/update_custom_rss.php';
        
        $updateOutput = shell_exec("php " . escapeshellarg($updateCustomRssScriptPath) . " " . escapeshellarg($matchedEpisodeId) . " " . escapeshellarg($customRssContent) . " 2>&1");
        
        if ($updateOutput !== null) {
            echo "✓ Custom RSS field updated - failures reset to 0\n";
        } else {
            echo "⚠ Warning: Failed to reset custom RSS field\n";
        }
    }
    
    echo "\n=== SCRAPER COMPLETED SUCCESSFULLY ===\n";
    echo "Episode '{$firstEpisodeTitle}' now has a transcript!\n";
    echo "\nFiles preserved for review:\n";
    echo "  MP3: {$mp3FilePath}\n";
    if (is_dir($segmentsDir)) {
        echo "  Segments: {$segmentsDir}/\n";
    }
    echo "  VTT: {$finalVttFile}\n";
} else {
    echo "\n⚠ Warning: Transcript upload may have failed.\n";
    echo "Please check the output above and verify in Castopod.\n";
    exit(1);
}
