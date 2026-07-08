<?php
/**
 * CloudArcade Extractor
 */

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();

define('ZIP_FILE', 'cloudarcade.zip');
define('TMP_FOLDER', 'tmp_cloudarcade');

// Check prerequisites
function checkRequirements() {
    $errors = [];
    
    if (!file_exists(ZIP_FILE)) {
        $errors[] = '"' . ZIP_FILE . '" is missing';
    }
    
    if (!class_exists('ZipArchive')) {
        $errors[] = 'ZipArchive extension is missing or disabled';
    }
    
    if (version_compare(phpversion(), '7.0.0', '<')) {
        $errors[] = 'PHP 7+ required, currently using PHP ' . phpversion();
    }
    
    if (!function_exists('curl_init')) {
        $errors[] = 'CURL is disabled, please activate it';
    }
    
    return $errors;
}

// Test direct filesystem access
function canWriteDirectly() {
    $testFile = __DIR__ . '/.fs-test-file-' . uniqid();
    $testDir = __DIR__ . '/.fs-test-dir-' . uniqid();
    
    // Test file creation
    if (@file_put_contents($testFile, 'test') === false) {
        return false;
    }
    @unlink($testFile);
    
    // Test directory creation - THE CRITICAL CHECK
    if (!@mkdir($testDir, 0755)) {
        return false;
    }
    @rmdir($testDir);
    
    return true;
}

// Test SFTP connection
function testSFTP($host, $port, $user, $pass) {
    if (!function_exists('ssh2_connect')) {
        return ['success' => false, 'error' => 'PHP SSH2 extension not installed'];
    }
    
    $conn = @ssh2_connect($host, $port);
    if (!$conn) {
        return ['success' => false, 'error' => 'Cannot connect to host'];
    }
    
    if (!@ssh2_auth_password($conn, $user, $pass)) {
        return ['success' => false, 'error' => 'Authentication failed'];
    }
    
    $sftp = @ssh2_sftp($conn);
    if (!$sftp) {
        return ['success' => false, 'error' => 'SFTP initialization failed'];
    }
    
    $remotePath = realpath(__DIR__) . '/.fs-test-' . uniqid();
    $stream = @fopen("ssh2.sftp://{$sftp}{$remotePath}", 'w');
    
    if (!$stream) {
        return ['success' => false, 'error' => 'Cannot write to directory'];
    }
    
    fwrite($stream, 'test');
    fclose($stream);
    @ssh2_sftp_unlink($sftp, $remotePath);
    
    return ['success' => true, 'sftp' => $sftp, 'conn' => $conn];
}

// Copy files recursively
function recurse_copy($src, $dst, $sftp = null) { 
    $dir = opendir($src);
    
    if ($sftp) {
        $remotePath = realpath($dst);
        @ssh2_sftp_mkdir($sftp, $remotePath, 0755, true);
    } else {
        @mkdir($dst, 0755, true);
    }
    
    while (false !== ($file = readdir($dir))) { 
        if ($file != '.' && $file != '..') { 
            if (is_dir($src . '/' . $file)) { 
                recurse_copy($src . '/' . $file, $dst . '/' . $file, $sftp); 
            } else {
                if ($sftp) {
                    $localContent = file_get_contents($src . '/' . $file);
                    $remotePath = realpath($dst) . '/' . $file;
                    $stream = @fopen("ssh2.sftp://{$sftp}{$remotePath}", 'w');
                    if ($stream) {
                        fwrite($stream, $localContent);
                        fclose($stream);
                    }
                } else {
                    copy($src . '/' . $file, $dst . '/' . $file);
                }
            } 
        } 
    } 
    closedir($dir); 
}

// Delete files recursively
function delete_files($target, $sftp = null) {
    if (is_dir($target)) {
        $files = glob($target . '*', GLOB_MARK);
        foreach ($files as $file) {
            delete_files($file, $sftp);      
        }
        if (file_exists($target)) {
            if ($sftp) {
                $remotePath = realpath($target);
                @ssh2_sftp_rmdir($sftp, $remotePath);
            } else {
                @rmdir($target);
            }
        }
    } elseif (is_file($target)) {
        if ($sftp) {
            $remotePath = realpath($target);
            @ssh2_sftp_unlink($sftp, $remotePath);
        } else {
            @unlink($target);  
        }
    }
}

// Handle installation
function performInstall($sftp = null) {
    if (!mkdir(TMP_FOLDER, 0755)) {
		$error = error_get_last();
		return ['success' => false, 'error' => 'Cannot create temporary folder: ' . $error['message']];
	}
    
    $zip = new ZipArchive;
    if ($zip->open(ZIP_FILE) !== TRUE) {
        return ['success' => false, 'error' => 'Cannot open zip file'];
    }
    
    $zip->extractTo(TMP_FOLDER);
    $zip->close();
    
    if (file_exists('read-me.txt')) {
        @unlink('read-me.txt');
    }
    
    recurse_copy(TMP_FOLDER, __DIR__, $sftp);
    
    if (file_exists(TMP_FOLDER . '/.htaccess')) {
        @unlink(TMP_FOLDER . '/.htaccess');
    }
    
    delete_files(TMP_FOLDER, $sftp);
    
    if (file_exists(TMP_FOLDER)) {
        @rmdir(TMP_FOLDER);
    }
    
    @unlink(ZIP_FILE);
    
    return ['success' => true];
}

// Handle form submissions
$message = '';
$messageType = '';

$requirements = checkRequirements();
$canWrite = canWriteDirectly();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['install_direct'])) {
        $result = performInstall();
        if ($result['success']) {
            header('Location: install.php');
            exit;
        } else {
            $message = 'Extraction failed: ' . $result['error'];
            $messageType = 'error';
        }
    }
    
    if (isset($_POST['install_sftp'])) {
        $sftpTest = testSFTP(
            $_POST['sftp_host'],
            (int)$_POST['sftp_port'],
            $_POST['sftp_user'],
            $_POST['sftp_pass']
        );
        
        if ($sftpTest['success']) {
            $result = performInstall($sftpTest['sftp']);
            if ($result['success']) {
                header('Location: install.php');
                exit;
            } else {
                $message = 'Extraction failed: ' . $result['error'];
                $messageType = 'error';
            }
        } else {
            $message = 'SFTP connection failed: ' . $sftpTest['error'];
            $messageType = 'error';
        }
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <title>CloudArcade Extractor</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { 
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; 
            padding: 40px 20px; 
            background: #f5f5f5;
            min-height: 100vh;
        }
        .container { 
            max-width: 700px; 
            margin: 0 auto; 
            background: white; 
            padding: 40px; 
            border-radius: 12px; 
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }
        h1 { 
            margin-bottom: 8px; 
            font-size: 28px; 
            color: #1a202c;
        }
        .subtitle {
            color: #718096;
            margin-bottom: 30px;
            font-size: 15px;
        }
        .status { 
            padding: 14px 16px; 
            margin: 20px 0; 
            border-radius: 6px; 
            font-size: 14px;
            border-left: 4px solid;
        }
        .success { 
            background: #f0fdf4; 
            color: #166534; 
            border-color: #22c55e; 
        }
        .error { 
            background: #fef2f2; 
            color: #991b1b; 
            border-color: #ef4444; 
        }
        .info { 
            background: #eff6ff; 
            color: #1e40af; 
            border-color: #3b82f6; 
        }
        .requirements {
            background: #f8fafc;
            padding: 20px;
            border-radius: 8px;
            margin: 20px 0;
        }
        .requirements h3 {
            font-size: 16px;
            margin-bottom: 12px;
            color: #1a202c;
        }
        .requirements ul {
            list-style: none;
            padding: 0;
        }
        .requirements li {
            padding: 8px 0;
            color: #ef4444;
            font-size: 14px;
        }
        .requirements li:before {
            content: "✗ ";
            font-weight: bold;
            margin-right: 8px;
        }
        .section { 
            margin: 30px 0; 
            padding: 24px; 
            background: #f8fafc; 
            border-radius: 8px;
            border: 1px solid #e2e8f0;
        }
        .section h2 { 
            font-size: 18px; 
            margin-bottom: 8px;
            color: #1a202c;
        }
        .section p {
            color: #64748b;
            font-size: 14px;
            margin-bottom: 16px;
        }
        label { 
            display: block; 
            margin-bottom: 6px; 
            font-weight: 500; 
            font-size: 14px;
            color: #334155;
        }
        input { 
            width: 100%; 
            padding: 10px 12px; 
            border: 1px solid #cbd5e1; 
            border-radius: 6px; 
            font-size: 14px; 
            margin-bottom: 16px;
            transition: border-color 0.2s;
        }
        input:focus {
            outline: none;
            border-color: #667eea;
        }
        button { 
            background: #667eea; 
            color: white; 
            border: none; 
            padding: 12px 24px; 
            border-radius: 6px; 
            cursor: pointer; 
            font-size: 14px;
            font-weight: 500;
            transition: background 0.2s;
        }
        button:hover { 
            background: #5568d3; 
        }
        button:disabled {
            background: #cbd5e1;
            cursor: not-allowed;
        }
        .install-btn {
            background: #3b82f6;
            font-size: 16px;
            padding: 14px 32px;
            width: 100%;
        }
        .install-btn:hover {
            background: #2964c2ff;
        }
        .grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
        }
        @media (max-width: 600px) {
            .grid {
                grid-template-columns: 1fr;
            }
            .container {
                padding: 24px;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <h1>CloudArcade Extractor</h1>
        <p class="subtitle">Extract installation files to your server</p>
        
        <?php if (!empty($requirements)): ?>
            <div class="requirements">
                <h3>Requirements Not Met</h3>
                <ul>
                    <?php foreach ($requirements as $req): ?>
                        <li><?= htmlspecialchars($req) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php else: ?>
            
            <?php if ($message): ?>
                <div class="status <?= $messageType ?>">
                    <?= htmlspecialchars($message) ?>
                </div>
            <?php endif; ?>
            
            <?php if ($canWrite): ?>
                <div class="status info">
                    Filesystem access: Available ✓
                </div>
                
                <div class="section">
                    <h2>Ready to Extract</h2>
                    <p>Your server has write permissions. Click below to extract all files.</p>
                    
                    <form method="post">
                        <button type="submit" name="install_direct" class="install-btn">
                            Start Extraction →
                        </button>
                    </form>
                </div>
            <?php else: ?>
                <div class="status error">
                    Direct filesystem access blocked. Use SFTP credentials below.
                </div>
                
                <div class="section">
                    <h2>SFTP Configuration Required</h2>
                    <p>Your hosting environment restricts direct file writes. Provide SFTP credentials to proceed.</p>
                    
                    <form method="post">
                        <div class="grid">
                            <div>
                                <label>Host</label>
                                <input type="text" name="sftp_host" placeholder="example.com" required>
                            </div>
                            <div>
                                <label>Port</label>
                                <input type="number" name="sftp_port" value="22" required>
                            </div>
                        </div>
                        
                        <label>Username</label>
                        <input type="text" name="sftp_user" required>
                        
                        <label>Password</label>
                        <input type="password" name="sftp_pass" required>
                        
                        <button type="submit" name="install_sftp" class="install-btn">
                            Extract via SFTP →
                        </button>
                    </form>
                </div>
            <?php endif; ?>
            
        <?php endif; ?>
    </div>
</body>
</html>