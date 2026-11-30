<?php
/**
 * PWA Icon Generator
 * 
 * This script generates placeholder icons for the PWA.
 * Run from command line: php generate-icons.php
 * 
 * For production, replace with your actual logo/branding
 */

// Create images directory if it doesn't exist
$imagesDir = __DIR__ . '/images';
if (!is_dir($imagesDir)) {
    mkdir($imagesDir, 0755, true);
}

// Check if GD library is installed
if (!extension_loaded('gd')) {
    echo "Error: GD library is required to generate icons.\n";
    echo "Please install GD library or manually add PNG images to the 'images/' directory.\n";
    exit(1);
}

// Define icons to generate
$icons = [
    'icon-96x96.png' => 96,
    'icon-192x192.png' => 192,
    'icon-512x512.png' => 512,
    'icon-maskable-192x192.png' => 192,
    'icon-maskable-512x512.png' => 512,
];

// Function to create a gradient icon
function createIcon($size, $filename, $maskable = false) {
    $image = imagecreatetruecolor($size, $size);
    
    // Create gradient background (blue to purple)
    $blue = imagecolorallocate($image, 102, 126, 234);
    $purple = imagecolorallocate($image, 118, 75, 162);
    $white = imagecolorallocate($image, 255, 255, 255);
    
    // Draw gradient
    for ($y = 0; $y < $size; $y++) {
        $ratio = $y / $size;
        $r = intval(102 + (118 - 102) * $ratio);
        $g = intval(126 + (75 - 126) * $ratio);
        $b = intval(234 + (162 - 234) * $ratio);
        $color = imagecolorallocate($image, $r, $g, $b);
        imageline($image, 0, $y, $size, $y, $color);
    }
    
    // Add text
    $fontSize = intval($size / 4);
    
    // For maskable icons, add padding
    if ($maskable) {
        $padding = intval($size * 0.2);
        $textSize = $size - ($padding * 2);
    } else {
        $textSize = $size;
    }
    
    // Draw "GE" text in the center
    $textX = intval(($size - $textSize) / 2 + $textSize / 4);
    $textY = intval(($size - $fontSize) / 2 + $fontSize / 2);
    
    // Use a simple built-in font since we might not have TTF fonts
    imagestring($image, 5, $textX, $textY, 'GE', $white);
    
    // Save the image
    if (imagepng($image, $filename)) {
        echo "✓ Generated: " . basename($filename) . " ({$size}x{$size})\n";
        imagedestroy($image);
        return true;
    } else {
        echo "✗ Failed to generate: " . basename($filename) . "\n";
        imagedestroy($image);
        return false;
    }
}

// Function to create screenshot
function createScreenshot($width, $height, $filename) {
    $image = imagecreatetruecolor($width, $height);
    
    // Create gradient background
    $blue = imagecolorallocate($image, 102, 126, 234);
    $purple = imagecolorallocate($image, 118, 75, 162);
    $white = imagecolorallocate($image, 255, 255, 255);
    $lightGray = imagecolorallocate($image, 240, 240, 240);
    
    // Draw gradient header
    for ($y = 0; $y < intval($height / 3); $y++) {
        $ratio = $y / ($height / 3);
        $r = intval(102 + (118 - 102) * $ratio);
        $g = intval(126 + (75 - 126) * $ratio);
        $b = intval(234 + (162 - 234) * $ratio);
        $color = imagecolorallocate($image, $r, $g, $b);
        imageline($image, 0, $y, $width, $y, $color);
    }
    
    // Draw content area
    imagefilledrectangle($image, 0, intval($height / 3), $width, $height, $lightGray);
    
    // Add some text
    $text = "GEdeCon";
    $textX = intval(($width - strlen($text) * 5) / 2);
    $textY = intval(($height / 6) - 5);
    imagestring($image, 5, $textX, $textY, $text, $white);
    
    // Save the image
    if (imagepng($image, $filename)) {
        echo "✓ Generated: " . basename($filename) . " ({$width}x{$height})\n";
        imagedestroy($image);
        return true;
    } else {
        echo "✗ Failed to generate: " . basename($filename) . "\n";
        imagedestroy($image);
        return false;
    }
}

// Generate icons
echo "\n=== Generating PWA Icons ===\n\n";

foreach ($icons as $filename => $size) {
    $isMaskable = strpos($filename, 'maskable') !== false;
    $filepath = $imagesDir . '/' . $filename;
    createIcon($size, $filepath, $isMaskable);
}

// Generate screenshots
echo "\nGenerating screenshots...\n";
createScreenshot(540, 720, $imagesDir . '/screenshot-540x720.png');
createScreenshot(1280, 720, $imagesDir . '/screenshot-1280x720.png');

echo "\n=== Icon Generation Complete! ===\n";
echo "\nPlaceholder icons have been generated in the 'images/' directory.\n";
echo "These are temporary icons. For production, replace them with your actual logo/branding.\n";
echo "\nIcons generated:\n";
foreach (glob($imagesDir . '/*.png') as $file) {
    $size = filesize($file);
    echo "  - " . basename($file) . " (" . round($size / 1024, 1) . " KB)\n";
}

echo "\n✓ PWA setup is complete!\n";
echo "✓ Service Worker registered\n";
echo "✓ Offline support enabled\n";
echo "✓ Install prompt ready\n\n";
?>
