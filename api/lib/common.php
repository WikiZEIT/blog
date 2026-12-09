<?php

define('WIKIZEIT_URL', 'https://wikizeit.edu.pl/');
define('WIKIZEIT_PATH', '/');

// Load Composer autoloader (vendor is at site root, copied from project root by Eleventy)
require_once __DIR__ . '/../../vendor/autoload.php';

// Initialize Mustache
$mustache = new Mustache_Engine([
    'loader' => new Mustache_Loader_FilesystemLoader(__DIR__ . '/../templates', [
        'extension' => '.mustache'
    ]),
]);

// Database initialization
$db = new SQLite3(__DIR__ . '/../subscribers.db');
$db->exec('CREATE TABLE IF NOT EXISTS subscribers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    email TEXT UNIQUE NOT NULL,
    token TEXT NOT NULL,
    verified INTEGER DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
)');

// Generate random token
function generateToken() {
    return bin2hex(random_bytes(32));
}

// Email domains blocked across all forms (spam/bot sources)
define('BLOCKED_EMAIL_DOMAINS', [
    'agent.qq.com',
]);

// Check if an email's domain is on the blocked list
function isBlockedEmailDomain($email) {
    $domain = strtolower(substr(strrchr($email, '@'), 1));
    return in_array($domain, BLOCKED_EMAIL_DOMAINS, true);
}

// Check if mail() can actually send
function isMailAvailable() {
    if (!function_exists('mail')) {
        return false;
    }
    $sendmailPath = ini_get('sendmail_path');
    if (empty($sendmailPath)) {
        return false;
    }
    $binary = explode(' ', $sendmailPath)[0];
    // open_basedir may block file_exists — trust the config in that case
    return @file_exists($binary) || ini_get('open_basedir');
}

// Mock mail: save email to api/mail/index.html for local testing
function mockMail($to, $subject, $message, $extraHeaders = '') {
    $mailDir = __DIR__ . '/../mail';
    if (!is_dir($mailDir)) {
        mkdir($mailDir, 0777, true);
    }
    $bodyContent = (strpos($extraHeaders, 'text/plain') !== false)
        ? '<pre>' . htmlspecialchars($message) . '</pre>'
        : $message;
    $wrapper = '<!DOCTYPE html><html><head><meta charset="utf-8">'
        . '<title>' . htmlspecialchars($subject) . '</title>'
        . '<style>body{font-family:sans-serif;margin:2rem;background:#f5f5f5}'
        . '.meta{background:#fff;padding:1rem;border:1px solid #ddd;margin-bottom:1rem;border-radius:4px}'
        . '.meta strong{display:inline-block;width:80px}'
        . '.email-body{background:#fff;padding:1rem;border:1px solid #ddd;border-radius:4px}'
        . '</style></head><body>'
        . '<div class="meta">'
        . '<p><strong>To:</strong> ' . htmlspecialchars($to) . '</p>'
        . '<p><strong>Subject:</strong> ' . htmlspecialchars($subject) . '</p>'
        . '<p><strong>Date:</strong> ' . date('Y-m-d H:i:s') . '</p>'
        . '<p><strong>Headers:</strong> ' . htmlspecialchars($extraHeaders) . '</p>'
        . '</div>'
        . '<div class="email-body">' . $bodyContent . '</div>'
        . '</body></html>';
    file_put_contents($mailDir . '/index.html', $wrapper);
    return true;
}

// Send HTML email – falls back to file mock when mail is unavailable
function sendEmail($to, $subject, $message) {
    $headers = "MIME-Version: 1.0\r\n";
    $headers .= "Content-type: text/html; charset=utf-8\r\n";
    $headers .= "From: WikiZEIT <jakub@wikizeit.edu.pl>\r\n";
    if (!isMailAvailable()) {
        return mockMail($to, $subject, $message, $headers);
    }
    return mail($to, $subject, $message, $headers);
}

// Send plain text email with Reply-To – for contact form
function sendPlainEmail($to, $subject, $message, $replyTo = '') {
    $headers = "From: WikiZEIT <jakub@wikizeit.edu.pl>\r\n";
    if (!empty($replyTo)) {
        $headers .= "Reply-To: " . $replyTo . "\r\n";
    }
    $headers .= "Content-Type: text/plain; charset=UTF-8\r\n";
    if (!isMailAvailable()) {
        return mockMail($to, $subject, $message, $headers);
    }
    return mail($to, $subject, $message, $headers);
}

// Log bot attempt to file
function logBotAttempt($form, $data = []) {
    $logFile = __DIR__ . '/../logs/bot.log';
    $logDir = dirname($logFile);
    if (!is_dir($logDir)) {
        mkdir($logDir, 0777, true);
    }
    $entry = date('Y-m-d H:i:s')
        . ' [' . $form . ']'
        . ' IP=' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown')
        . ' UA=' . ($_SERVER['HTTP_USER_AGENT'] ?? 'unknown');
    foreach ($data as $key => $value) {
        $entry .= ' ' . $key . '=' . json_encode($value, JSON_UNESCAPED_UNICODE);
    }
    file_put_contents($logFile, $entry . "\n", FILE_APPEND | LOCK_EX);
}

// Sanitize string for use in email headers/subject (strip CR/LF to prevent header injection)
function sanitizeHeader($value) {
    return str_replace(["\r", "\n"], '', trim($value));
}

// Validate redirect URL – must be a relative path under WIKIZEIT_PATH to prevent open redirect
function sanitizeRedirectUrl($url) {
    if (empty($url)) {
        return WIKIZEIT_PATH;
    }
    // Decode URL-encoded characters to catch %2e%2e etc.
    $decoded = rawurldecode($url);
    // Strip any protocol/host – only allow paths starting with our prefix
    $parsed = parse_url($decoded);
    if (isset($parsed['scheme']) || isset($parsed['host'])) {
        return WIKIZEIT_PATH;
    }
    if (preg_match('#(^|/)\.\.?(/|$)#', $decoded)) {
        return WIKIZEIT_PATH;
    }
    $path = $parsed['path'] ?? '';
    // Ensure trailing slash
    if (substr($path, -1) !== '/') {
        $path .= '/';
    }
    if (strpos($path, WIKIZEIT_PATH) !== 0) {
        return WIKIZEIT_PATH;
    }
    return $path;
}

// Build redirect URL with message parameter
function buildRedirectUrl($redirectUrl, $msg, $anchor = 'subscribe') {
    $redirectUrl = sanitizeRedirectUrl($redirectUrl);

    // Add query parameter
    $separator = (strpos($redirectUrl, '?') !== false) ? '&' : '?';
    return $redirectUrl . $separator . 'msg=' . urlencode($msg) . (empty($anchor) ? '' : '#' . $anchor);
}
