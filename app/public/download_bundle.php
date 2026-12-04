<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use RunnerDeck\Security\Auth;
use RunnerDeck\Security\Csrf;
use RunnerDeck\Backup\BundleCrypto;
use RunnerDeck\Backup\HostBundle;

Auth::rejectPlainIfProtected();

$includeSecrets = false;
$passphrase = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!Csrf::verifyRequest()) {
        http_response_code(403);
        header('Content-Type: text/plain');
        echo 'invalid csrf token';
        exit;
    }
    $includeSecrets = ($_POST['include_secrets'] ?? '') === '1';
    $passphrase = (string) ($_POST['passphrase'] ?? '');
    if ($passphrase !== '') {
        $problem = BundleCrypto::available()
            ? BundleCrypto::checkPassphrase($passphrase, (string) ($_POST['passphrase_confirm'] ?? ''))
            : BundleCrypto::unavailableMessage();
        if ($problem !== null) {
            http_response_code(400);
            header('Content-Type: text/plain; charset=utf-8');
            // $problem is one of BundleCrypto's fixed messages, not request input, and
            // this is text/plain. htmlentities() would only turn the apostrophe in
            // "PHP's" into &#039;.
            // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
            echo $problem . "\nGo back and try again; nothing was downloaded.";
            exit;
        }
    }
} elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit;
}

try {
    $payload = HostBundle::exportJson($includeSecrets, $passphrase);
} catch (\RuntimeException $e) {
    http_response_code(500);
    header('Content-Type: text/plain');
    echo $e->getMessage();
    exit;
}

$filename = $passphrase === '' ? 'runnerdeck-host-bundle.json' : 'runnerdeck-host-bundle.encrypted.json';
header('Content-Type: application/json; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . (string) strlen($payload));
// JSON attachment from json_encode of host state, or its encrypted envelope.
// htmlentities() would corrupt the file. include_secrets only chooses whether
// the webhook URL is in that JSON; it is never echoed as HTML.
// nosemgrep: php.lang.security.injection.echoed-request.echoed-request
echo $payload;
