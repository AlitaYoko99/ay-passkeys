<?php
declare(strict_types=1);

// Standalone fixture for the WordPress URL adapter; real WordPress is covered by integration tests.
function wp_parse_url(string $url,int $component=-1): mixed { return parse_url($url,$component); }

// Real library, synthetic "none" attestation fixture. Not a browser/device test.
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../src/Environment.php';
require __DIR__ . '/../src/Storage.php';
require __DIR__ . '/../src/Registration.php';

use AY\Passkeys\Registration;
use AY\Passkeys\Storage;
use Webauthn\CredentialRecord;

$origin = 'https://example.org';
$handle = random_bytes(32);
$options = Registration::options($origin, $handle, 'test-user', 'Test User');
$options['challenge'] = Storage::encode(random_bytes(32));
$id = random_bytes(32);
$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
if ($key === false) { throw new RuntimeException('Fixture key generation failed'); }
$details = openssl_pkey_get_details($key);
$x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
$y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
$cose = hex2bin('a5010203262001215820') . $x . hex2bin('225820') . $y;

function fixture(array $options, string $id, string $cose, string $origin, string $rp = 'example.org', int $flags = 0x45, array $overrides = []): string
{
    $client = json_encode(array_replace(['type' => 'webauthn.create', 'challenge' => $options['challenge'], 'origin' => $origin, 'crossOrigin' => false], $overrides), JSON_THROW_ON_ERROR);
    $auth = hash('sha256', $rp, true) . chr($flags) . pack('N', 0) . str_repeat("\0", 16) . pack('n', strlen($id)) . $id . $cose;
    // Test-only CBOR for a none-attestation object; no production cryptography.
    $att = hex2bin('a363666d74646e6f6e656761747453746d74a068617574684461746158') . chr(strlen($auth)) . $auth;
    return json_encode([
        'id' => Storage::encode($id), 'rawId' => Storage::encode($id), 'type' => 'public-key',
        'response' => ['clientDataJSON' => Storage::encode($client), 'attestationObject' => Storage::encode($att), 'transports' => ['internal']],
        'clientExtensionResults' => (object) [],
    ], JSON_THROW_ON_ERROR);
}

$valid = fixture($options, $id, $cose, $origin);
$result = Registration::verify($origin, $options, $valid);
if ($result['id'] !== $id || !is_array(json_decode($result['record'], true, 64, JSON_THROW_ON_ERROR))) {
    throw new RuntimeException('Valid fixture was not stored as a credential record');
}
$checks = 1;
function reject(callable $fn, string $name): void {
    global $checks;
    try { $fn(); } catch (Exception $e) { ++$checks; return; }
    throw new RuntimeException('Unexpected acceptance: ' . $name);
}
reject(fn() => Registration::verify($origin, $options, fixture($options, $id, $cose, 'https://sub.example.org')), 'wrong origin');
reject(fn() => Registration::verify($origin, $options, fixture($options, $id, $cose, 'https://example.org:8443')), 'wrong port');
reject(fn() => Registration::verify($origin, $options, fixture($options, $id, $cose, $origin, 'other.example.org')), 'wrong RP hash');
reject(fn() => Registration::verify($origin, $options, fixture($options, $id, $cose, $origin, 'example.org', 0x41)), 'no UV');
reject(fn() => Registration::verify($origin, $options, fixture($options, $id, $cose, $origin, 'example.org', 0x44)), 'no UP');
reject(fn() => Registration::verify($origin, $options, fixture($options, $id, $cose, $origin, overrides: ['challenge' => Storage::encode(random_bytes(32))])), 'wrong challenge');
reject(fn() => Registration::verify($origin, $options, fixture($options, $id, $cose, $origin, overrides: ['crossOrigin' => true])), 'cross origin');
reject(fn() => Registration::verify($origin, $options, fixture($options, $id, $cose, $origin, overrides: ['type' => 'webauthn.get'])), 'wrong ceremony type');
$changed = json_decode($valid, true, 64, JSON_THROW_ON_ERROR);
$changed['id'] = $changed['rawId'] = Storage::encode(random_bytes(32));
reject(fn() => Registration::verify($origin, $options, json_encode($changed, JSON_THROW_ON_ERROR)), 'wrong credential ID');
$weak = $options;
$weak['authenticatorSelection']['userVerification'] = 'preferred';
reject(fn() => Registration::verify($origin, $weak, $valid), 'weak policy');
echo "$checks real-library registration fixture checks passed.\n";
