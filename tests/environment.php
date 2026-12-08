<?php
declare(strict_types=1);

// Standalone fixture for the WordPress URL adapter; real WordPress is covered by integration tests.
function wp_parse_url(string $url,int $component=-1): mixed { return parse_url($url,$component); }
require __DIR__ . '/../src/Environment.php';
use AY\Passkeys\Environment;
$cases = [
    ['https://example.org/wp', 'https://example.org'],
    ['HTTPS://Admin.Example.org:443/wp', 'https://admin.example.org'],
    ['https://example.org:8443/wp', 'https://example.org:8443'],
    ['http://example.org', null],
    ['https://user:pass@example.org', null],
    ['https://example.org?x=y', null],
    ['https://example.org/#fragment', null],
    ['https://127.0.0.1', null],
    ['https://[::1]', null],
    ['https://localhost', null],
    ['https://bad_host.example.org', null],
    ['https://example.org.', null],
    ['https://example.org:0', null],
    ['https://example.org:99999', null],
    ['not a URL', null],
    ["https://example.org/\n", null],
    ['https://example.org\\@other.org', null],
];
foreach ($cases as [$url, $expected]) {
    $actual = Environment::origin($url);
    if ($actual !== $expected) {
        fwrite(STDERR, 'FAIL: ' . json_encode($url) . ' got ' . var_export($actual,true) . PHP_EOL);
        exit(1);
    }
}
echo count($cases) . ' environment checks passed.' . PHP_EOL;
