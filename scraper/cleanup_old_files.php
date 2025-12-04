<?php
/**
 * Cleanup Script
 * Deletes VTT, TXT, and MP3 files older than 24 hours from the scraper directory
 */

// Set the directory to clean (current directory)
$directory = __DIR__;

// Set the age threshold (24 hours in seconds)
$age_threshold = 24 * 60 * 60;

// File extensions to target
$extensions = ['vtt', 'txt', 'mp3'];

// Get current time
$current_time = time();

// Counter for deleted files
$deleted_count = 0;
$total_size_freed = 0;

echo "=== File Cleanup Script ===\n";
echo "Directory: $directory\n";
echo "Deleting files older than 24 hours...\n\n";

// Scan the directory
$files = scandir($directory);

foreach ($files as $file) {
    // Skip . and ..
    if ($file === '.' || $file === '..') {
        continue;
    }
    
    $file_path = $directory . '/' . $file;
    
    // Skip directories
    if (is_dir($file_path)) {
        continue;
    }
    
    // Get file extension
    $file_extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    
    // Check if file extension matches our target extensions
    if (!in_array($file_extension, $extensions)) {
        continue;
    }
    
    // Get file modification time
    $file_mtime = filemtime($file_path);
    $file_age = $current_time - $file_mtime;
    
    // Check if file is older than 24 hours
    if ($file_age > $age_threshold) {
        // Get file size before deletion
        $file_size = filesize($file_path);
        
        // Attempt to delete the file
        if (unlink($file_path)) {
            $deleted_count++;
            $total_size_freed += $file_size;
            
            $age_hours = round($file_age / 3600, 1);
            $size_mb = round($file_size / (1024 * 1024), 2);
            
            echo "✓ Deleted: $file (Age: {$age_hours}h, Size: {$size_mb}MB)\n";
        } else {
            echo "✗ Failed to delete: $file\n";
        }
    }
}

echo "\n=== Cleanup Summary ===\n";
echo "Files deleted: $deleted_count\n";
echo "Space freed: " . round($total_size_freed / (1024 * 1024), 2) . " MB\n";

if ($deleted_count === 0) {
    echo "No files older than 24 hours found.\n";
}

echo "\nCleanup completed.\n";

