<?php
declare(strict_types=1);

// Standalone fixture for the WordPress URL adapter; real WordPress is covered by integration tests.
function wp_parse_url(string $url,int $component=-1): mixed { return parse_url($url,$component); }

// Contract tests using an in-memory wpdb double. No actual SQL engine.
class wpdb
{
    public string $prefix = 'wp_test_';
    public array $rows = [];
    public bool $loseDelete = false;
    public bool $failInsert = false;
    public function insert($table, $row, $formats): int|false
    {
        $key = $row['token_hash'] ?? $row['credential_hash'];
        if ($this->failInsert || isset($this->rows[$table][$key])) {
            return false;
        }
        $this->rows[$table][$key] = $row;
        return 1;
    }
    public function prepare($query, ...$args): array { return [$query, $args]; }
    private function challenge(array $args): ?array
    {
        [$table, $key, $user, $binding, $purpose, $now] = $args;
        $row = $this->rows[$table][$key] ?? null;
        return $row && $row['user_id'] === $user && $row['binding_hash'] === $binding
            && $row['purpose'] === $purpose && $row['expires_at'] > $now ? $row : null;
    }
    public function get_var(array $prepared): ?string
    {
        [$sql, $args] = $prepared;
        if (str_starts_with($sql, 'SELECT options_json')) {
            return $this->challenge($args)['options_json'] ?? null;
        }
        [$table, $key, $user, $id, $rp] = $args;
        $row = $this->rows[$table][$key] ?? null;
        return $row && $row['user_id'] === $user && $row['credential_id'] === $id
            && $row['rp_id'] === $rp ? $row['record_json'] : null;
    }
    public function query(array $prepared): int|false
    {
        [$sql, $args] = $prepared;
        if (str_contains($sql, 'LIMIT 1000')) {
            [$table, $now] = $args;
            $count = 0;
            foreach ($this->rows[$table] ?? [] as $key => $row) {
                if ($row['expires_at'] <= $now && $count < 1000) {
                    unset($this->rows[$table][$key]);
                    ++$count;
                }
            }
            return $count;
        }
        if (!$this->challenge($args)) { return 0; }
        unset($this->rows[$args[0]][$args[1]]);
        return $this->loseDelete ? 0 : 1;
    }
}
require __DIR__ . '/../src/Environment.php';
require __DIR__ . '/../src/Storage.php';
use AY\Passkeys\Storage;

$n = 0;
function check(bool $ok, string $name): void {
    global $n;
    if (!$ok) { throw new RuntimeException($name); }
    ++$n;
}
function rejects(callable $fn, string $name): void {
    try { $fn(); } catch (InvalidArgumentException|RuntimeException|JsonException $e) { check(true, $name); return; }
    check(false, $name);
}
$db = new wpdb();
$store = new Storage($db);
$session = str_repeat('s', 40);
$other = str_repeat('x', 40);
$table = 'wp_test_aypk_challenges';
$issued = $store->issue(7, $session, 'register', ['challenge' => 'injected', 'rp' => ['id' => 'example.org']]);
$token = $issued['token'];
$key = hash('sha256', $token);
check(strlen($token) === 43 && strlen($issued['options']['challenge']) === 43, '32-byte token and challenge');
check($token !== $issued['options']['challenge'] && $issued['options']['challenge'] !== 'injected', 'independent generated values');
check(isset($db->rows[$table][$key]) && !isset($db->rows[$table][$token]), 'hashed token');
check($db->rows[$table][$key]['binding_hash'] === hash('sha256', $session), 'hashed session');
check($store->consume(8, $session, 'register', $token) === null, 'wrong user');
check($store->consume(7, $other, 'register', $token) === null, 'wrong session');
check($store->consume(7, $session, 'authenticate', $token) === null, 'wrong purpose');
check($store->consume(7, $session, 'register', 'invalid') === null, 'invalid token');
check($store->consume(7, $session, 'register', $token) === $issued['options'], 'exact options returned');
check($store->consume(7, $session, 'register', $token) === null, 'replay');
$issued = $store->issue(7, $session, 'register', []);
$db->rows[$table][hash('sha256', $issued['token'])]['expires_at'] = time();
check($store->consume(7, $session, 'register', $issued['token']) === null, 'expiry');
check($store->purgeExpired() === 1, 'cleanup');
$issued = $store->issue(7, $session, 'register', []);
$db->loseDelete = true;
check($store->consume(7, $session, 'register', $issued['token']) === null, 'simulated competing consumer');
$db->failInsert = true;
rejects(fn() => $store->issue(7, $session, 'register', []), 'failed write');
$db->failInsert = false;
rejects(fn() => $store->issue(7, 'short', 'register', []), 'short binding');
rejects(fn() => $store->issue(0, $session, 'register', []), 'invalid user');
rejects(fn() => $store->issue(7, $session, 'other', []), 'invalid purpose');
rejects(fn() => $store->issue(7, $session, 'register', ['x' => str_repeat('x', 65536)]), 'oversize options');
$id = random_bytes(32);
$record = '{"example":"not a verified WebAuthn record"}';
$store->insertVerified(7, $id, 'example.org', $record, 'test');
check($store->find(7, $id, 'example.org') === $record, 'credential retrieval');
check($store->find(8, $id, 'example.org') === null, 'credential wrong user');
check($store->find(7, $id, 'other.org') === null, 'credential wrong RP');
rejects(fn() => $store->insertVerified(8, $id, 'example.org', $record, 'test'), 'duplicate rejected');
rejects(fn() => $store->insertVerified(7, random_bytes(32), 'example.org:8443', $record, 'test'), 'RP cannot contain port');
rejects(fn() => $store->insertVerified(7, '', 'example.org', $record, 'test'), 'empty credential');
rejects(fn() => $store->insertVerified(7, $id, 'example.org', '[]', 'test'), 'invalid record');
echo "$n storage contract checks passed (mock wpdb).\n";
