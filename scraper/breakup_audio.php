<?php

// Usage: php split_mp3.php input.mp3 max_bytes [output_dir]
// max bytes for whisper api is 26214400

$inputFile = $argv[1] ?? null;
$maxBytes  = isset($argv[2]) ? (int)$argv[2] : 26214400;
$outputDir = __DIR__ . '/segments';

$ffmpegPath  = 'ffmpeg';
$ffprobePath = 'ffprobe';

if (!$inputFile || !$maxBytes || !file_exists($inputFile)) {
    fwrite(STDERR, "Usage: php split_mp3.php input.mp3 max_bytes [output_dir]\n");
    exit(1);
}

// Remove existing output directory and all its contents
if (is_dir($outputDir)) {
    $files = glob($outputDir . '/*');
    foreach ($files as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    rmdir($outputDir);
}

// If file is already small enough, do nothing.
$fileSize = filesize($inputFile);
if ($fileSize <= $maxBytes) {
    echo "File is already small enough, skipping...\n";
    exit(0);
}

// Create fresh output directory
if (!is_dir($outputDir)) {
    mkdir($outputDir, 0777, true);
}

function runCommand(string $cmd): string {
    $out = [];
    $ret = 0;
    exec($cmd, $out, $ret);
    if ($ret !== 0) {
        throw new RuntimeException("Command failed: $cmd");
    }
    return implode("\n", $out);
}

// Get duration (seconds) and average bitrate (bits/s).
function getMediaInfo(string $ffprobePath, string $file): array {
    $cmd = sprintf(
        '%s -v quiet -print_format json -show_format -show_streams %s',
        escapeshellcmd($ffprobePath),
        escapeshellarg($file)
    );
    $json = runCommand($cmd);
    $data = json_decode($json, true);

    if (!isset($data['format']['duration'])) {
        throw new RuntimeException('Unable to get duration from ffprobe.');
    }

    $duration = (float)$data['format']['duration'];

    // Prefer audio stream bitrate if present.
    $bitrate = null;
    if (!empty($data['streams'])) {
        foreach ($data['streams'] as $stream) {
            if (($stream['codec_type'] ?? '') === 'audio' && !empty($stream['bit_rate'])) {
                $bitrate = (float)$stream['bit_rate'];
                break;
            }
        }
    }
    if ($bitrate === null && !empty($data['format']['bit_rate'])) {
        $bitrate = (float)$data['format']['bit_rate'];
    }
    if ($bitrate === null || $bitrate <= 0) {
        // Fallback to average from file size.
        $bitrate = (filesize($file) * 8) / max($duration, 0.001);
    }

    return [$duration, $bitrate];
}

// Detect silences using ffmpeg silencedetect; returns array of silence start times (floats).
function detectSilences(string $ffmpegPath, string $file): array {
    // Adjust n (noise threshold) and d (min silence duration) as needed.
    $cmd = sprintf(
        '%s -i %s -af silencedetect=n=-30dB:d=0.25 -f null - 2>&1',
        escapeshellcmd($ffmpegPath),
        escapeshellarg($file)
    );
    $output = runCommand($cmd);
    $lines = explode("\n", $output);
    $silenceStarts = [];

    foreach ($lines as $line) {
        if (strpos($line, 'silence_start:') !== false) {
            if (preg_match('/silence_start:\s*([0-9.]+)/', $line, $m)) {
                $silenceStarts[] = (float)$m[1];
            }
        }
    }

    sort($silenceStarts);
    return $silenceStarts;
}

// Plan segments using target durations, trying to cut near silence points.
function planSegments(float $duration, int $maxBytes, float $bitrateBits, array $silenceStarts): array {
    $bytesPerSecond = $bitrateBits / 8.0;
    
    // Apply a safety margin to account for container overhead, metadata, and imprecise cuts
    // Use 90% of maxBytes as target to provide buffer for overhead
    $safetyMargin = 0.90;
    $targetBytes = $maxBytes * $safetyMargin;
    $targetDuration = $targetBytes / max($bytesPerSecond, 1); // seconds per segment

    // Safety bounds on segment length.
    $minSegmentDuration = max(5.0, $targetDuration * 0.5);
    $maxSegmentDuration = $targetDuration * 1.5;

    $segments = [];
    $start = 0.0;

    while ($start < $duration - 0.1) {
        $desiredEnd = min($start + $targetDuration, $duration);

        // Try to find a silence near desiredEnd.
        $bestEnd = $desiredEnd;
        $bestDiff = PHP_FLOAT_MAX;

        foreach ($silenceStarts as $s) {
            if ($s <= $start + 0.25) {
                continue;
            }
            if ($s >= $duration) {
                break;
            }

            $segmentLen = $s - $start;
            if ($segmentLen < $minSegmentDuration || $segmentLen > $maxSegmentDuration) {
                continue;
            }

            $diff = abs($s - $desiredEnd);
            if ($diff < $bestDiff) {
                $bestDiff = $diff;
                $bestEnd = $s;
            }
        }

        // Ensure we don't create a zero-length or tiny last segment.
        if ($duration - $start <= $minSegmentDuration) {
            $bestEnd = $duration;
        }

        $bestEnd = min($bestEnd, $duration);
        if ($bestEnd <= $start + 0.1) {
            // Fallback to forced cut if something went wrong.
            $bestEnd = min($start + $targetDuration, $duration);
        }

        $segments[] = [$start, $bestEnd];
        $start = $bestEnd;
    }

    return $segments;
}

// Create segments with ffmpeg, enforcing max size via -fs (bytes).
function createSegments(
    string $ffmpegPath,
    string $inputFile,
    string $outputDir,
    array $segments,
    int $maxBytes
): void {
    $baseName = pathinfo($inputFile, PATHINFO_FILENAME);

    foreach ($segments as $index => [$start, $end]) {
        $outFile = sprintf('%s/%s_part_%03d.mp3', rtrim($outputDir, '/'), $baseName, $index + 1);

        // First try with stream copy (faster)
        $cmd = sprintf(
            '%s -y -ss %s -to %s -i %s -c copy -fs %d %s',
            escapeshellcmd($ffmpegPath),
            escapeshellarg(sprintf('%.3f', $start)),
            escapeshellarg(sprintf('%.3f', $end)),
            escapeshellarg($inputFile),
            $maxBytes,
            escapeshellarg($outFile)
        );

        runCommand($cmd);

        // Double-check the size; if too big, re-encode with lower bitrate
        $fileSize = filesize($outFile);
        if (file_exists($outFile) && $fileSize > $maxBytes) {
            echo "Segment too large with stream copy ($fileSize > $maxBytes), re-encoding...\n";
            unlink($outFile);
            
            // Re-encode with a controlled bitrate to ensure size compliance
            // Calculate target bitrate that will fit within maxBytes
            $segmentDuration = $end - $start;
            $targetBitrateBits = (int)(($maxBytes * 8 * 0.95) / max($segmentDuration, 1)); // 95% of theoretical max
            $targetBitrateKbps = max(64, min(320, (int)($targetBitrateBits / 1000))); // Clamp between 64-320 kbps
            
            $cmd = sprintf(
                '%s -y -ss %s -to %s -i %s -c:a libmp3lame -b:a %dk -fs %d %s',
                escapeshellcmd($ffmpegPath),
                escapeshellarg(sprintf('%.3f', $start)),
                escapeshellarg(sprintf('%.3f', $end)),
                escapeshellarg($inputFile),
                $targetBitrateKbps,
                $maxBytes,
                escapeshellarg($outFile)
            );
            
            runCommand($cmd);
            
            // Final check
            $fileSize = filesize($outFile);
            if (file_exists($outFile) && $fileSize > $maxBytes) {
                unlink($outFile);
                throw new RuntimeException("Output segment still exceeds maxBytes after re-encoding ($fileSize > $maxBytes): $outFile");
            }
        }
    }
}

try {
    [$duration, $bitrateBits] = getMediaInfo($ffprobePath, $inputFile);
    $silences = detectSilences($ffmpegPath, $inputFile);
    $segments = planSegments($duration, $maxBytes, $bitrateBits, $silences);
    createSegments($ffmpegPath, $inputFile, $outputDir, $segments, $maxBytes);
} catch (Throwable $e) {
    fwrite(STDERR, "Error: " . $e->getMessage() . "\n");
    exit(1);
}

exit(0);
