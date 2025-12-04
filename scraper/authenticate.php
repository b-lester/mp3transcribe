<?php
/**
 * Castopod Login Scraper
 * Authenticates to https://indypod.brets.app/cp-auth/login
 * Stores cookies for subsequent requests and saves page output
 */

// Configuration
$loginUrl = 'https://indypod.brets.app/cp-auth/login';
$username = 'bret@bretlester.com'; // Replace with actual email
$password = '.8X`@5OUxH=Xbl6Pn&q%';           // Replace with actual password
$cookieFile = __DIR__ . '/cookies.txt';
$outputFile = __DIR__ . '/current_output.html';

// Initialize cURL session
$ch = curl_init();

// Step 1: Get the login page to retrieve any CSRF tokens or session cookies
curl_setopt_array($ch, [
    CURLOPT_URL => $loginUrl,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_COOKIEJAR => $cookieFile,
    CURLOPT_COOKIEFILE => $cookieFile,
    CURLOPT_USERAGENT => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36',
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
]);

echo "Fetching login page...\n";
$loginPageHtml = curl_exec($ch);

if (curl_errno($ch)) {
    die("Error fetching login page: " . curl_error($ch) . "\n");
}

// Parse the login page to find CSRF tokens if present
$csrfToken = null;
$csrfTestName = null;

// Look for csrf_token
if (preg_match('/<input[^>]+name=["\']csrf_token["\'][^>]+value=["\']([^"\']+)["\']/', $loginPageHtml, $matches)) {
    $csrfToken = $matches[1];
    echo "Found csrf_token: $csrfToken\n";
} elseif (preg_match('/<input[^>]+value=["\']([^"\']+)["\'][^>]+name=["\']csrf_token["\']/', $loginPageHtml, $matches)) {
    $csrfToken = $matches[1];
    echo "Found csrf_token: $csrfToken\n";
}

// Look for csrf_test_name
if (preg_match('/<input[^>]+name=["\']csrf_test_name["\'][^>]+value=["\']([^"\']+)["\']/', $loginPageHtml, $matches)) {
    $csrfTestName = $matches[1];
    echo "Found csrf_test_name: $csrfTestName\n";
} elseif (preg_match('/<input[^>]+value=["\']([^"\']+)["\'][^>]+name=["\']csrf_test_name["\']/', $loginPageHtml, $matches)) {
    $csrfTestName = $matches[1];
    echo "Found csrf_test_name: $csrfTestName\n";
}

// Step 2: Prepare POST data for login
$postData = [
    'email' => $username,
    'password' => $password,
    'remember' => '1', // For "Remember me" checkbox
];

// Add CSRF tokens if found
if ($csrfToken) {
    $postData['csrf_token'] = $csrfToken;
}
if ($csrfTestName) {
    $postData['csrf_test_name'] = $csrfTestName;
}

// Step 3: Submit login form
curl_setopt_array($ch, [
    CURLOPT_URL => $loginUrl,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query($postData),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_COOKIEJAR => $cookieFile,
    CURLOPT_COOKIEFILE => $cookieFile,
    CURLOPT_USERAGENT => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36',
    CURLOPT_REFERER => $loginUrl,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_HEADER => true,
]);

echo "Submitting login credentials...\n";
$response = curl_exec($ch);

if (curl_errno($ch)) {
    die("Error during login: " . curl_error($ch) . "\n");
}

// Get response info
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$finalUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
$headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);

// Separate headers and body
$headers = substr($response, 0, $headerSize);
$body = substr($response, $headerSize);

// Step 4: Check if login was successful
echo "HTTP Status Code: $httpCode\n";
echo "Final URL: $finalUrl\n";

if ($httpCode == 200 || $httpCode == 302 || $httpCode == 303) {
    // Save the output to file
    file_put_contents($outputFile, $body);
    echo "Login response saved to: $outputFile\n";
    
    // Check if cookies were saved
    if (file_exists($cookieFile)) {
        $cookieContents = file_get_contents($cookieFile);
        echo "Cookies saved to: $cookieFile\n";
        echo "Cookie file size: " . strlen($cookieContents) . " bytes\n";
        
        // Check for session cookies
        if (strpos($cookieContents, 'session') !== false || 
            strpos($cookieContents, 'PHPSESSID') !== false ||
            strpos($cookieContents, 'castopod') !== false) {
            echo "✓ Session cookies detected\n";
        }
    }
    
    // Verify login by checking if we're redirected away from login page
    if ($finalUrl !== $loginUrl) {
        echo "✓ Login appears successful (redirected to: $finalUrl)\n";
    } elseif (strpos($body, 'Login') !== false && strpos($body, 'Email Address') !== false) {
        echo "⚠ Warning: Still on login page - login may have failed\n";
        echo "Check credentials and verify the form field names\n";
        exit(1);
    } else {
        echo "✓ Login appears successful\n";
    }
} else {
    echo "⚠ Unexpected HTTP status code: $httpCode\n";
    file_put_contents($outputFile, $body);
    echo "Response saved to: $outputFile for debugging\n";
    exit(1);
}

// Clean up
curl_close($ch);

echo "\nAuthentication process complete.\n";
echo "Cookie file: $cookieFile\n";
echo "Output file: $outputFile\n";
echo "\nTo use these cookies in subsequent requests, use:\n";
echo "  CURLOPT_COOKIEFILE => '$cookieFile'\n";
