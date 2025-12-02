<?php
/**
 * Backup Script for Pre-Deployment Cleanup
 * Creates a timestamped backup of the entire system before cleanup operations
 * 
 * Usage: php scripts/create_backup.php
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "Forbidden: CLI only";
    exit(1);
}

$rootDir = dirname(__DIR__);
$backupDir = $rootDir . DIRECTORY_SEPARATOR . 'backup_pre_deployment_' . date('Y-m-d_His');

// Directories to exclude from backup
$excludeDirs = [
    'backup_',
    'node_modules',
    '.git',
    '.svn',
    'vendor',
    'cache',
    'logs'
];

// Files to exclude from backup
$excludeFiles = [
    '.gitignore',
    '.gitattributes',
    '.DS_Store',
    'Thumbs.db'
];

function shouldExclude($path, $excludeDirs, $excludeFiles) {
    $basename = basename($path);
    
    // Check if directory should be excluded
    foreach ($excludeDirs as $pattern) {
        if (strpos($basename, $pattern) === 0) {
            return true;
        }
    }
    
    // Check if file should be excluded
    foreach ($excludeFiles as $file) {
        if ($basename === $file) {
            return true;
        }
    }
    
    return false;
}

function copyDirectory($src, $dst, $excludeDirs, $excludeFiles) {
    if (!is_dir($src)) {
        return false;
    }
    
    if (!is_dir($dst)) {
        mkdir($dst, 0755, true);
    }
    
    $files = scandir($src);
    foreach ($files as $file) {
        if ($file === '.' || $file === '..') {
            continue;
        }
        
        $srcPath = $src . DIRECTORY_SEPARATOR . $file;
        $dstPath = $dst . DIRECTORY_SEPARATOR . $file;
        
        if (shouldExclude($srcPath, $excludeDirs, $excludeFiles)) {
            echo "Skipping: $srcPath\n";
            continue;
        }
        
        if (is_dir($srcPath)) {
            copyDirectory($srcPath, $dstPath, $excludeDirs, $excludeFiles);
        } else {
            copy($srcPath, $dstPath);
        }
    }
    
    return true;
}

echo "Creating backup of system...\n";
echo "Source: $rootDir\n";
echo "Destination: $backupDir\n\n";

try {
    if (!is_dir($backupDir)) {
        mkdir($backupDir, 0755, true);
    }
    
    // Copy main directories
    $dirsToBackup = [
        'admin',
        'api',
        'assets',
        'auth',
        'config',
        'cron',
        'database',
        'docs',
        'includes',
        'js',
        'lib',
        'models',
        'scripts',
        'staff',
        'supplier',
        'uploads',
    ];
    
    foreach ($dirsToBackup as $dir) {
        $srcPath = $rootDir . DIRECTORY_SEPARATOR . $dir;
        $dstPath = $backupDir . DIRECTORY_SEPARATOR . $dir;
        
        if (is_dir($srcPath)) {
            echo "Backing up: $dir\n";
            copyDirectory($srcPath, $dstPath, $excludeDirs, $excludeFiles);
        }
    }
    
    // Copy root level PHP files
    $rootFiles = glob($rootDir . DIRECTORY_SEPARATOR . '*.php');
    foreach ($rootFiles as $file) {
        if (shouldExclude($file, $excludeDirs, $excludeFiles)) {
            continue;
        }
        $basename = basename($file);
        copy($file, $backupDir . DIRECTORY_SEPARATOR . $basename);
        echo "Backing up: $basename\n";
    }
    
    // Copy root level HTML files
    $rootHtml = glob($rootDir . DIRECTORY_SEPARATOR . '*.html');
    foreach ($rootHtml as $file) {
        if (shouldExclude($file, $excludeDirs, $excludeFiles)) {
            continue;
        }
        $basename = basename($file);
        copy($file, $backupDir . DIRECTORY_SEPARATOR . $basename);
        echo "Backing up: $basename\n";
    }
    
    // Create backup manifest
    $manifest = [
        'backup_date' => date('Y-m-d H:i:s'),
        'source_directory' => $rootDir,
        'backup_directory' => $backupDir,
        'excluded_directories' => $excludeDirs,
        'excluded_files' => $excludeFiles,
        'purpose' => 'Pre-deployment cleanup backup'
    ];
    
    file_put_contents(
        $backupDir . DIRECTORY_SEPARATOR . 'backup_manifest.json',
        json_encode($manifest, JSON_PRETTY_PRINT)
    );
    
    echo "\nBackup completed successfully!\n";
    echo "Backup location: $backupDir\n";
    echo "Manifest: $backupDir/backup_manifest.json\n";
    
} catch (Exception $e) {
    echo "ERROR: Backup failed - " . $e->getMessage() . "\n";
    exit(1);
}

