<?php
/**
 * MP3 Transcription Script using OpenAI Whisper API
 * 
 * Usage:
 *   CLI: php transurl.php <mp3_file_path_or_url>
 *   Web: Upload via form or provide URL
 */

// Load local configuration
require_once __DIR__ . '/localconfig.php';

// Configuration
define('OPENAI_API_ENDPOINT', 'https://api.openai.com/v1/audio/transcriptions');
define('WHISPER_MODEL', 'whisper-1');
define('TEMP_DIR', sys_get_temp_dir());

/**
 * Check if a string is a valid URL
 * 
 * @param string $string String to check
 * @return bool True if valid URL
 */
function isUrl($string) {
    return filter_var($string, FILTER_VALIDATE_URL) !== false && 
           (strpos($string, 'http://') === 0 || strpos($string, 'https://') === 0);
}

/**
 * Download a file from URL to temporary location
 * 
 * @param string $url URL to download from
 * @return array ['success' => bool, 'filepath' => string, 'filename' => string, 'error' => string]
 */
function downloadFile($url) {
    // Generate temporary filename
    $urlParts = parse_url($url);
    $pathParts = pathinfo($urlParts['path'] ?? '');
    $extension = $pathParts['extension'] ?? 'mp3';
    $filename = ($pathParts['filename'] ?? 'audio_' . time()) . '.' . $extension;
    $tempFile = TEMP_DIR . '/' . uniqid('audio_') . '_' . $filename;
    
    // Download using cURL
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => 300, // 5 minutes
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; AudioTranscriber/1.0)'
    ]);
    
    $data = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    
    if ($curlError) {
        return ['success' => false, 'error' => 'Download error: ' . $curlError];
    }
    
    if ($httpCode !== 200) {
        return ['success' => false, 'error' => 'Download failed with HTTP code: ' . $httpCode];
    }
    
    if (empty($data)) {
        return ['success' => false, 'error' => 'Downloaded file is empty'];
    }
    
    // Save to temp file
    $result = file_put_contents($tempFile, $data);
    if ($result === false) {
        return ['success' => false, 'error' => 'Failed to save downloaded file'];
    }
    
    return ['success' => true, 'filepath' => $tempFile, 'filename' => $filename];
}

/**
 * Transcribe an audio file using OpenAI Whisper API
 * 
 * @param string $filePath Path to the audio file
 * @param string $fileName Original filename
 * @return array ['success' => bool, 'transcript' => string, 'error' => string]
 */
function transcribeAudioFile($filePath, $fileName) {
    // Validate file exists
    if (!file_exists($filePath)) {
        return ['success' => false, 'error' => 'File not found: ' . $filePath];
    }
    
    // Validate API key
    if (OPENAI_API_KEY === 'YOUR_OPENAI_API_KEY_HERE') {
        return ['success' => false, 'error' => 'Please set your OpenAI API key in the OPENAI_API_KEY environment variable or in the script'];
    }
    
    // Determine mime type
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = finfo_file($finfo, $filePath);
    finfo_close($finfo);
    
    // Initialize cURL
    $ch = curl_init();
    
    // Prepare the file for upload
    $cfile = new CURLFile($filePath, $mimeType, $fileName);
    
    // Set POST fields
    $postData = [
        'file' => $cfile,
        'model' => WHISPER_MODEL,
        'response_format' => 'vtt'
    ];
    
    // Set cURL options
    curl_setopt_array($ch, [
        CURLOPT_URL => OPENAI_API_ENDPOINT,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $postData,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . OPENAI_API_KEY
        ]
    ]);
    
    // Execute request
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    
    curl_close($ch);
    
    // Check for errors
    if ($curlError) {
        return ['success' => false, 'error' => 'cURL error: ' . $curlError];
    }
    
    if ($httpCode !== 200) {
        return ['success' => false, 'error' => 'API error (HTTP ' . $httpCode . '): ' . $response];
    }
    
    return ['success' => true, 'transcript' => $response];
}

/**
 * Save transcript to a text file
 * 
 * @param string $transcript The transcript text
 * @param string $baseFileName Base name for the output file
 * @return array ['success' => bool, 'filepath' => string, 'error' => string]
 */
function saveTranscript($transcript, $baseFileName) {
    // Generate output filename
    $outputFile = pathinfo($baseFileName, PATHINFO_FILENAME) . '_transcript_' . date('Ymd_His') . '.vtt';
    
    // Save to file
    $result = file_put_contents($outputFile, $transcript);
    
    if ($result === false) {
        return ['success' => false, 'error' => 'Failed to write transcript to file'];
    }
    
    return ['success' => true, 'filepath' => $outputFile];
}

// Check if running from CLI or web
if (php_sapi_name() === 'cli') {
    // CLI Mode
    if ($argc < 2) {
        echo "Usage: php transurl.php <mp3_file_path_or_url>\n";
        echo "Examples:\n";
        echo "  php transurl.php audio.mp3\n";
        echo "  php transurl.php https://example.com/audio.mp3\n";
        exit(1);
    }
    
    $input = $argv[1];
    $tempFile = null;
    $fileName = null;
    $filePath = null;
    
    // Check if input is URL or local file
    if (isUrl($input)) {
        echo "Downloading from URL: $input\n";
        echo "Please wait...\n";
        
        $downloadResult = downloadFile($input);
        if (!$downloadResult['success']) {
            echo "Error: " . $downloadResult['error'] . "\n";
            exit(1);
        }
        
        $tempFile = $downloadResult['filepath'];
        $filePath = $tempFile;
        $fileName = $downloadResult['filename'];
        echo "Downloaded: " . $fileName . "\n\n";
    } else {
        $filePath = $input;
        $fileName = basename($input);
    }
    
    echo "Transcribing: $fileName\n";
    echo "Please wait...\n\n";
    
    // Transcribe
    $result = transcribeAudioFile($filePath, $fileName);
    
    // Clean up temp file if downloaded
    if ($tempFile && file_exists($tempFile)) {
        unlink($tempFile);
    }
    
    if (!$result['success']) {
        echo "Error: " . $result['error'] . "\n";
        exit(1);
    }
    
    // Save transcript
    $saveResult = saveTranscript($result['transcript'], $fileName);
    
    if (!$saveResult['success']) {
        echo "Error: " . $saveResult['error'] . "\n";
        exit(1);
    }
    
    echo "Transcription completed successfully!\n";
    echo "Transcript saved to: " . $saveResult['filepath'] . "\n\n";
    echo "Transcript:\n";
    echo str_repeat("-", 80) . "\n";
    echo $result['transcript'] . "\n";
    echo str_repeat("-", 80) . "\n";
    
} else {
    // Web Mode
    header('Content-Type: text/html; charset=utf-8');
    
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $tempFile = null;
        $filePath = null;
        $fileName = null;
        
        // Check if URL was provided
        if (isset($_POST['audio_url']) && !empty(trim($_POST['audio_url']))) {
            $url = trim($_POST['audio_url']);
            
            if (!isUrl($url)) {
                echo '<p style="color: red;">Invalid URL provided.</p>';
            } else {
                echo '<h2>Processing...</h2>';
                echo '<p>Downloading from: ' . htmlspecialchars($url) . '</p>';
                
                $downloadResult = downloadFile($url);
                if (!$downloadResult['success']) {
                    echo '<p style="color: red;">Error: ' . htmlspecialchars($downloadResult['error']) . '</p>';
                } else {
                    $tempFile = $downloadResult['filepath'];
                    $filePath = $tempFile;
                    $fileName = $downloadResult['filename'];
                    
                    echo '<p>Downloaded: ' . htmlspecialchars($fileName) . '</p>';
                    echo '<p>Transcribing...</p>';
                    
                    // Transcribe
                    $result = transcribeAudioFile($filePath, $fileName);
                    
                    // Clean up temp file
                    if ($tempFile && file_exists($tempFile)) {
                        unlink($tempFile);
                    }
                    
                    if (!$result['success']) {
                        echo '<p style="color: red;">Error: ' . htmlspecialchars($result['error']) . '</p>';
                    } else {
                        // Save transcript
                        $saveResult = saveTranscript($result['transcript'], $fileName);
                        
                        if (!$saveResult['success']) {
                            echo '<p style="color: red;">Error: ' . htmlspecialchars($saveResult['error']) . '</p>';
                        } else {
                            echo '<p style="color: green;">✓ Transcription completed successfully!</p>';
                            echo '<p>Transcript saved to: <strong>' . htmlspecialchars($saveResult['filepath']) . '</strong></p>';
                            echo '<h3>Transcript:</h3>';
                            echo '<pre style="background: #f5f5f5; padding: 15px; border: 1px solid #ddd; border-radius: 5px; white-space: pre-wrap; word-wrap: break-word;">';
                            echo htmlspecialchars($result['transcript']);
                            echo '</pre>';
                        }
                    }
                }
            }
            
            echo '<hr>';
            echo '<p><a href="' . $_SERVER['PHP_SELF'] . '">Process another file</a></p>';
            
        } elseif (isset($_FILES['audio_file'])) {
            // File upload handling
            $file = $_FILES['audio_file'];
            
            // Check for upload errors
            if ($file['error'] !== UPLOAD_ERR_OK) {
                echo '<p style="color: red;">Upload error: ' . $file['error'] . '</p>';
            } else {
                // Validate file type
                $allowedExtensions = ['mp3', 'mp4', 'mpeg', 'mpga', 'm4a', 'wav', 'webm'];
                $fileExtension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                
                if (!in_array($fileExtension, $allowedExtensions)) {
                    echo '<p style="color: red;">Invalid file type. Allowed types: ' . implode(', ', $allowedExtensions) . '</p>';
                } else {
                    echo '<h2>Processing...</h2>';
                    echo '<p>Transcribing: ' . htmlspecialchars($file['name']) . '</p>';
                    
                    // Transcribe
                    $result = transcribeAudioFile($file['tmp_name'], $file['name']);
                    
                    if (!$result['success']) {
                        echo '<p style="color: red;">Error: ' . htmlspecialchars($result['error']) . '</p>';
                    } else {
                        // Save transcript
                        $saveResult = saveTranscript($result['transcript'], $file['name']);
                        
                        if (!$saveResult['success']) {
                            echo '<p style="color: red;">Error: ' . htmlspecialchars($saveResult['error']) . '</p>';
                        } else {
                            echo '<p style="color: green;">✓ Transcription completed successfully!</p>';
                            echo '<p>Transcript saved to: <strong>' . htmlspecialchars($saveResult['filepath']) . '</strong></p>';
                            echo '<h3>Transcript:</h3>';
                            echo '<pre style="background: #f5f5f5; padding: 15px; border: 1px solid #ddd; border-radius: 5px; white-space: pre-wrap; word-wrap: break-word;">';
                            echo htmlspecialchars($result['transcript']);
                            echo '</pre>';
                        }
                    }
                }
            }
            
            echo '<hr>';
            echo '<p><a href="' . $_SERVER['PHP_SELF'] . '">Process another file</a></p>';
        } else {
            echo '<p style="color: red;">No file or URL provided.</p>';
            echo '<p><a href="' . $_SERVER['PHP_SELF'] . '">Go back</a></p>';
        }
        
    } else {
        // Display upload form
        ?>
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>MP3 Transcription - OpenAI Whisper</title>
            <style>
                body {
                    font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, Ubuntu, Cantarell, sans-serif;
                    max-width: 800px;
                    margin: 50px auto;
                    padding: 20px;
                    background: #f9f9f9;
                }
                .container {
                    background: white;
                    padding: 30px;
                    border-radius: 10px;
                    box-shadow: 0 2px 10px rgba(0,0,0,0.1);
                }
                h1 {
                    color: #333;
                    margin-top: 0;
                }
                .form-group {
                    margin: 20px 0;
                }
                label {
                    display: block;
                    margin-bottom: 8px;
                    font-weight: 500;
                    color: #555;
                }
                input[type="file"],
                input[type="text"],
                input[type="url"] {
                    display: block;
                    padding: 10px;
                    border: 2px solid #ddd;
                    border-radius: 5px;
                    width: 100%;
                    box-sizing: border-box;
                    font-size: 14px;
                }
                input[type="file"] {
                    border-style: dashed;
                    cursor: pointer;
                }
                input[type="submit"] {
                    background: #10a37f;
                    color: white;
                    border: none;
                    padding: 12px 30px;
                    border-radius: 5px;
                    font-size: 16px;
                    cursor: pointer;
                    transition: background 0.3s;
                }
                input[type="submit"]:hover {
                    background: #0d8c6d;
                }
                .divider {
                    text-align: center;
                    margin: 20px 0;
                    position: relative;
                }
                .divider::before {
                    content: '';
                    position: absolute;
                    left: 0;
                    right: 0;
                    top: 50%;
                    height: 1px;
                    background: #ddd;
                }
                .divider span {
                    background: white;
                    padding: 0 15px;
                    position: relative;
                    color: #999;
                    font-size: 14px;
                }
                .info {
                    background: #f0f0f0;
                    padding: 15px;
                    border-radius: 5px;
                    margin-top: 20px;
                    font-size: 14px;
                    color: #666;
                }
            </style>
        </head>
        <body>
            <div class="container">
                <h1>🎤 Audio Transcription</h1>
                <p>Transcribe audio files using OpenAI's Whisper API</p>
                
                <!-- URL Form -->
                <form action="" method="post">
                    <div class="form-group">
                        <label for="audio_url">Enter Audio URL:</label>
                        <input type="url" name="audio_url" id="audio_url" placeholder="https://example.com/audio.mp3">
                    </div>
                    <div class="form-group">
                        <input type="submit" value="Download and Transcribe">
                    </div>
                </form>
                
                <div class="divider">
                    <span>OR</span>
                </div>
                
                <!-- File Upload Form -->
                <form action="" method="post" enctype="multipart/form-data">
                    <div class="form-group">
                        <label for="audio_file">Upload Audio File:</label>
                        <input type="file" name="audio_file" id="audio_file" accept=".mp3,.mp4,.mpeg,.mpga,.m4a,.wav,.webm">
                    </div>
                    <div class="form-group">
                        <input type="submit" value="Upload and Transcribe">
                    </div>
                </form>
                
                <div class="info">
                    <strong>Supported formats:</strong> MP3, MP4, MPEG, MPGA, M4A, WAV, WEBM<br>
                    <strong>Max file size:</strong> Check your php.ini settings<br>
                    <strong>Note:</strong> Set your OpenAI API key in the OPENAI_API_KEY environment variable
                </div>
            </div>
        </body>
        </html>
        <?php
    }
}