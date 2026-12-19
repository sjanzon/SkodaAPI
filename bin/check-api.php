<?php

declare(strict_types=1);

/*
 * Compares the OpenAPI specification published by Škoda with the copy in docs/api/ and reports
 * differences. Needs no API key and does not count against the rate limit.
 *
 *   php bin/check-api.php            report changes
 *   php bin/check-api.php --update   report changes and replace the stored copy
 *
 * Exit codes: 0 = no changes, 1 = changes found, 2 = error
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../src/bootstrap.php';

const SPEC_PATH = '/docs/myskoda-public-api.yaml';
const SPEC_FILE = __DIR__ . '/../docs/api/myskoda-public-api.yaml';
const VEHICLE_PATH = '/api/v1/vehicles/{vin}';

$options = getopt('', ['update', 'help']);

if (isset($options['help'])) {
    echo "Usage: php bin/check-api.php [--update]\n";
    exit(0);
}

function fail(string $message): never
{
    fwrite(STDERR, 'ERROR ' . $message . PHP_EOL);
    exit(2);
}

function normalize(string $spec): string
{
    return rtrim(str_replace("\r\n", "\n", $spec)) . "\n";
}

function download(string $url): string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 30]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($body === false || $status !== 200) {
        fail(t('Abruf der Spezifikation fehlgeschlagen: {reason}', ['reason' => curl_error($ch) ?: 'HTTP ' . $status]));
    }
    return normalize($body);
}

/**
 * Reads version and operations line by line, as PHP has no YAML parser by default. This relies on the
 * two-space indentation of the published file.
 *
 * @return array{version: string, operations: array<string,string>} operations: operationId => "METHOD /path"
 */
function parseSpec(string $spec): array
{
    $version = preg_match('/^  version: (.+)$/m', $spec, $m) ? trim($m[1], " '\"") : '';
    $operations = [];
    $path = $method = '';
    foreach (explode("\n", $spec) as $line) {
        if (preg_match('/^  (\/\S*):$/', $line, $m)) {
            $path = $m[1];
        } elseif (preg_match('/^    (get|put|post|patch|delete):$/', $line, $m)) {
            $method = strtoupper($m[1]);
        } elseif (preg_match('/^      operationId: (\S+)$/', $line, $m)) {
            $operations[$m[1]] = $method . ' ' . $path;
        }
    }
    ksort($operations);
    return ['version' => $version, 'operations' => $operations];
}

/**
 * Prints operations that are new (+), missing (-) or changed (~) in $new.
 *
 * @param array<string,string> $old
 * @param array<string,string> $new
 */
function printOperationChanges(array $old, array $new): void
{
    foreach (array_diff_key($new, $old) as $id => $endpoint) {
        echo "  + $id: $endpoint\n";
    }
    foreach (array_diff_key($old, $new) as $id => $endpoint) {
        echo "  - $id: $endpoint\n";
    }
    foreach (array_intersect_key($new, $old) as $id => $endpoint) {
        if ($old[$id] !== $endpoint) {
            echo "  ~ $id: {$old[$id]} → $endpoint\n";
        }
    }
}

/** Prints a unified diff using the system's `diff` command */
function printDiff(string $new): void
{
    $process = @proc_open(
        ['diff', '-u', '--label', 'docs/api', '--label', 'skoda', SPEC_FILE, '-'],
        [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR],
        $pipes
    );
    if ($process === false) {
        echo t('Der Befehl „diff“ fehlt. Mit --update und „git diff“ werden die Änderungen sichtbar.') . "\n";
        return;
    }
    fwrite($pipes[0], $new);
    fclose($pipes[0]);
    proc_close($process);
}

$new = download($config['base_url'] . SPEC_PATH);
$newSpec = parseSpec($new);
if ($newSpec['version'] === '' || $newSpec['operations'] === []) {
    // E.g. an HTML error page or a different layout – never overwrite the stored copy with it
    fail(t('Die Antwort ist keine lesbare Spezifikation.'));
}

// Operations the client implements, in the same form as in the specification
$implemented = ['getVehicle' => 'GET ' . VEHICLE_PATH];
foreach (SkodaClient::COMMANDS as $id => [$method, $suffix]) {
    $implemented[$id] = $method . ' ' . VEHICLE_PATH . $suffix;
}
ksort($implemented);
$clientDiffers = $implemented !== $newSpec['operations'];
if ($clientDiffers) {
    echo t('SkodaClient.php weicht von der Spezifikation ab:') . "\n";
    printOperationChanges($implemented, $newSpec['operations']);
}

$stored = is_file(SPEC_FILE) ? file_get_contents(SPEC_FILE) : '';
if ($stored === false) {
    fail(t('Die gespeicherte Spezifikation ist nicht lesbar.'));
}
$old = $stored === '' ? '' : normalize($stored);

if ($old === $new) {
    echo t('Keine Änderungen an der Spezifikation (Version {version}).', ['version' => $newSpec['version']]) . "\n";
    exit($clientDiffers ? 1 : 0);
}

if ($old === '') {
    echo t('Es ist noch keine Spezifikation gespeichert (aktuell: Version {version}).', ['version' => $newSpec['version']]) . "\n";
} else {
    $oldSpec = parseSpec($old);
    echo $oldSpec['version'] === $newSpec['version']
        ? t('Die Spezifikation wurde ohne neue Versionsnummer geändert (Version {version}).', ['version' => $newSpec['version']]) . "\n"
        : t('Neue API-Version: {old} → {new}', ['old' => $oldSpec['version'], 'new' => $newSpec['version']]) . "\n";
    printOperationChanges($oldSpec['operations'], $newSpec['operations']);
    echo "\n";
    printDiff($new);
}

if (isset($options['update'])) {
    if (@file_put_contents(SPEC_FILE, $new, LOCK_EX) === false) {
        fail(t('Die Spezifikation konnte nicht gespeichert werden.'));
    }
    echo t('Gespeicherte Spezifikation aktualisiert.') . "\n";
}
exit(1);
