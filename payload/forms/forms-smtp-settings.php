<?php
declare(strict_types=1);

/**
 * RP Forms SMTP Settings helper.
 * Local/admin CLI only. Never deploy this into the public site.
 *
 * Commands:
 *   read <projectRoot>
 *   save <projectRoot> <jsonFile>
 *   test <projectRoot>
 */

function fail(string $message, int $code = 1): never {
    fwrite(STDERR, $message . PHP_EOL);
    exit($code);
}

function projectConfig(string $root): string {
    $root = rtrim($root, "\\/");
    $file = $root . DIRECTORY_SEPARATOR . 'forms.php';
    if (!is_file($file)) fail("forms.php not found: " . $file);
    return $file;
}

function loadConfig(string $root): array {
    $file = projectConfig($root);
    $cfg = require $file;
    if (!is_array($cfg)) fail("forms.php did not return an array.");
    return $cfg;
}

function exportPhp(array $cfg): string {
    $body = var_export($cfg, true);
    return "<?php\n" .
           "declare(strict_types=1);\n\n" .
           "// RP project forms configuration. Keep this file private; it may contain SMTP credentials.\n" .
           "return " . $body . ";\n";
}

function saveConfig(string $root, array $input): void {
    $file = projectConfig($root);
    $cfg = loadConfig($root);

    $transport = strtolower(trim((string)($input['transport'] ?? 'smtp')));
    if (!in_array($transport, ['smtp','mail','none'], true)) fail("Invalid transport.");

    $mail = is_array($cfg['mail'] ?? null) ? $cfg['mail'] : [];
    $mail['transport'] = $transport;

    if ($transport === 'smtp') {
        $host = trim((string)($input['host'] ?? ''));
        $port = (int)($input['port'] ?? 587);
        $security = strtolower(trim((string)($input['security'] ?? 'starttls')));
        $username = trim((string)($input['username'] ?? ''));
        $password = (string)($input['password'] ?? '');
        if ($password === '') $password = (string)($mail['password'] ?? '');
        $fromName = trim((string)($input['from_name'] ?? ''));

        if ($host === '') fail("SMTP host is required.");
        if ($port < 1 || $port > 65535) fail("SMTP port must be 1-65535.");
        if (!in_array($security, ['starttls','tls','ssl','none'], true)) fail("Invalid SMTP security mode.");
        if ($username === '') fail("SMTP username is required.");
        if ($password === '') fail("SMTP password is required.");

        $mail['host'] = $host;
        $mail['port'] = $port;
        $mail['security'] = $security;
        $mail['username'] = $username;
        $mail['password'] = $password;
        $mail['timeout'] = max(5, min(60, (int)($input['timeout'] ?? 20)));
        if ($fromName !== '') $mail['from_name'] = $fromName;
        else unset($mail['from_name']);
    }

    $recipient = trim((string)($input['recipient'] ?? ($cfg['recipient'] ?? '')));
    $from = trim((string)($input['from'] ?? ($cfg['from'] ?? '')));
    $subject = trim((string)($input['subject'] ?? ($cfg['subject'] ?? '')));

    if ($recipient !== '' && !filter_var($recipient, FILTER_VALIDATE_EMAIL)) fail("Invalid recipient email.");
    if ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) fail("Invalid From email.");

    $cfg['recipient'] = $recipient;
    $cfg['from'] = $from;
    if ($subject !== '') $cfg['subject'] = $subject;
    else unset($cfg['subject']);
    $cfg['mail'] = $mail;

    $backup = $file . '.backup-smtp-' . date('Ymd-His');
    if (!copy($file, $backup)) fail("Could not create forms.php backup.");
    @chmod($backup, 0600);

    $tmp = $file . '.smtp-tmp-' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, exportPhp($cfg), LOCK_EX) === false) fail("Could not write temporary config.");
    @chmod($tmp, 0600);

    // Syntax check before replacing the live configuration.
    $php = PHP_BINARY;
    $cmd = escapeshellarg($php) . ' -l ' . escapeshellarg($tmp);
    exec($cmd, $out, $status);
    if ($status !== 0) {
        @unlink($tmp);
        fail("Generated forms.php failed PHP syntax validation.");
    }

    if (!rename($tmp, $file)) {
        @unlink($tmp);
        fail("Could not replace forms.php.");
    }
    @chmod($file, 0600);

    echo json_encode([
        'ok' => true,
        'backup' => $backup,
        'config' => $file,
    ], JSON_UNESCAPED_SLASHES), PHP_EOL;
}

function testWithFormsCore(string $root): void {
    $cfg = loadConfig($root);

    $core = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'forms' . DIRECTORY_SEPARATOR . 'FormsCore.php';
    if (!is_file($core)) fail("FormsCore.php not found: " . $core);
    require_once $core;

    if (!class_exists('BwpFormsCore')) fail("BwpFormsCore class could not be loaded.");

    $result = BwpFormsCore::testNotification($cfg);
    if (!is_array($result)) fail("Unexpected FormsCore test result.");

    echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL;
    if (empty($result['ok'])) exit(2);
}

if ($argc < 3) fail("Usage: forms-smtp-settings.php <read|save|test> <projectRoot> [jsonFile]");
$command = strtolower((string)$argv[1]);
$root = (string)$argv[2];

if ($command === 'read') {
    $cfg = loadConfig($root);
    $mail = is_array($cfg['mail'] ?? null) ? $cfg['mail'] : [];
    echo json_encode([
        'transport' => (string)($mail['transport'] ?? 'mail'),
        'host' => (string)($mail['host'] ?? ''),
        'port' => (int)($mail['port'] ?? 587),
        'security' => (string)($mail['security'] ?? 'starttls'),
        'username' => (string)($mail['username'] ?? ''),
        'password_present' => ((string)($mail['password'] ?? '') !== ''),
        'from_name' => (string)($mail['from_name'] ?? ''),
        'from' => (string)($cfg['from'] ?? ''),
        'recipient' => (string)($cfg['recipient'] ?? ''),
        'subject' => (string)($cfg['subject'] ?? ''),
        'timeout' => (int)($mail['timeout'] ?? 20),
    ], JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit;
}

if ($command === 'save') {
    if ($argc < 4 || !is_file((string)$argv[3])) fail("JSON settings file missing.");
    $input = json_decode((string)file_get_contents((string)$argv[3]), true);
    if (!is_array($input)) fail("Invalid settings JSON.");
    saveConfig($root, $input);
    exit;
}

if ($command === 'test') {
    testWithFormsCore($root);
    exit;
}

fail("Unknown command: " . $command);
