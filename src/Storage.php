<?php
declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- The full vendor/product namespace AY\Passkeys is specific to this plugin and is retained for existing PHP SDK integrations.
namespace AY\Passkeys;

/** Internal storage only. No HTTP endpoint or authentication decision. */
final class Storage
{
    public const VERSION = 1;
    private string $challenges;
    private string $credentials;

    public function __construct(private \wpdb $db)
    {
        $this->challenges = $db->prefix . 'aypk_challenges';
        $this->credentials = $db->prefix . 'aypk_credentials';
    }

    public function install(): bool
    {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collation = $this->db->get_charset_collate();
        dbDelta("CREATE TABLE {$this->challenges} (
            token_hash char(64) NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            binding_hash char(64) NOT NULL,
            purpose varchar(16) NOT NULL,
            options_json longtext NOT NULL,
            expires_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (token_hash),
            KEY expires_at (expires_at),
            KEY user_id (user_id)
        ) ENGINE=InnoDB $collation;");
        dbDelta("CREATE TABLE {$this->credentials} (
            credential_hash char(64) NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            credential_id text NOT NULL,
            rp_id varchar(253) NOT NULL,
            record_json longtext NOT NULL,
            label varchar(100) NOT NULL,
            created_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (credential_hash),
            KEY user_id (user_id)
        ) ENGINE=InnoDB $collation;");
        return $this->hasPrimaryKey($this->challenges, 'token_hash')
            && $this->hasPrimaryKey($this->credentials, 'credential_hash');
    }

    private function hasPrimaryKey(string $table, string $column): bool
    {
        $rows = $this->db->get_results($this->db->prepare('SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'PRIMARY'), ARRAY_A);
        return is_array($rows) && count($rows) === 1
            && ($rows[0]['Column_name'] ?? '') === $column
            && (int) ($rows[0]['Non_unique'] ?? 1) === 0;
    }

    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** $options must be generated on the server; binding is a high-entropy session/flow secret. */
    public function issue(int $user, string $binding, string $purpose, array $options): array
    {
        $this->checkContext($user, $binding, $purpose);
        $token = self::encode(random_bytes(32));
        $options['challenge'] = self::encode(random_bytes(32));
        $json = json_encode($options, JSON_THROW_ON_ERROR);
        if (strlen($json) > 65536) {
            throw new \InvalidArgumentException('Options too large');
        }
        $result = $this->db->insert($this->challenges, [
            'token_hash' => hash('sha256', $token), 'user_id' => $user,
            'binding_hash' => hash('sha256', $binding), 'purpose' => $purpose,
            'options_json' => $json, 'expires_at' => time() + 300,
        ], ['%s', '%d', '%s', '%s', '%s', '%d']);
        if ($result !== 1) {
            throw new \RuntimeException('Could not persist challenge');
        }
        return ['token' => $token, 'options' => $options];
    }

    /** Only the request that deletes exactly one matching, unexpired row may proceed. */
    public function consume(int $user, string $binding, string $purpose, string $token): ?array
    {
        $this->checkContext($user, $binding, $purpose);
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $token)) {
            return null;
        }
        $args = [$this->challenges, hash('sha256', $token), $user, hash('sha256', $binding), $purpose, time()];
        $where = ' WHERE token_hash = %s AND user_id = %d AND binding_hash = %s AND purpose = %s AND expires_at > %d';
        $json = $this->db->get_var($this->db->prepare('SELECT options_json FROM %i' . $where, ...$args));
        if (!is_string($json)) {
            return null;
        }
        $args[5] = time();
        if ($this->db->query($this->db->prepare('DELETE FROM %i' . $where, ...$args)) !== 1) {
            return null;
        }
        $options = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        return is_array($options) ? $options : null;
    }

    private function checkContext(int $user, string $binding, string $purpose): void
    {
        if ($user < 1 || strlen($binding) < 32 || strlen($binding) > 512
            || !in_array($purpose, ['register', 'authenticate', 'stepup'], true)) {
            throw new \InvalidArgumentException('Invalid challenge context');
        }
    }

    public function revokeChallenges(int $user): int|false
    {
        return $this->db->delete($this->challenges, ['user_id'=>$user], ['%d']);
    }

    public function purgeExpired(): int|false
    {
        return $this->db->query($this->db->prepare('DELETE FROM %i WHERE expires_at <= %d LIMIT 1000', $this->challenges, time()));
    }

    /** Only call after successful library validation. This method does not verify a credential. */
    public function insertVerified(int $user, string $rawId, string $rpId, string $record, string $label): void
    {
        if ($user < 1 || strlen($rawId) < 1 || strlen($rawId) > 1023
            || Environment::origin('https://' . $rpId) !== 'https://' . $rpId
            || wp_parse_url('https://' . $rpId, PHP_URL_HOST) !== $rpId
            || strlen($record) > 131072 || strlen($label) > 100
            || !is_object(json_decode($record, false, 64, JSON_THROW_ON_ERROR))) {
            throw new \InvalidArgumentException('Invalid credential record');
        }
        $result = $this->db->insert($this->credentials, [
            'credential_hash' => hash('sha256', $rawId), 'user_id' => $user,
            'credential_id' => self::encode($rawId), 'rp_id' => $rpId,
            'record_json' => $record, 'label' => $label, 'created_at' => time(),
        ], ['%s', '%d', '%s', '%s', '%s', '%s', '%d']);
        if ($result !== 1) {
            throw new \RuntimeException('Could not persist credential');
        }
    }

    /** Metadata for one user's own RP only. Never expose the public-key record. */
    public function listForUser(int $user, string $rpId): array
    {
        $rows = $this->db->get_results($this->db->prepare(
            'SELECT credential_hash, credential_id, label, created_at FROM %i WHERE user_id = %d AND rp_id = %s ORDER BY created_at DESC, credential_hash ASC LIMIT 101',
            $this->credentials, $user, $rpId
        ), ARRAY_A);
        if (!is_array($rows) || $this->db->last_error !== '') {
            throw new \RuntimeException('Could not list credentials');
        }
        return $rows;
    }

    public function rename(int $user, string $rpId, string $hash, string $label): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $hash) || $label === '' || strlen($label) > 100) {
            throw new \InvalidArgumentException('Invalid credential metadata');
        }
        $where = ['credential_hash' => $hash, 'user_id' => $user, 'rp_id' => $rpId];
        $result = $this->db->update($this->credentials, ['label' => $label], $where, ['%s'], ['%s', '%d', '%s']);
        if ($result === 1) {
            return true;
        }
        // An unchanged label is an idempotent success, not an authorization bypass.
        return $result === 0 && $this->db->get_var($this->db->prepare(
            'SELECT credential_hash FROM %i WHERE credential_hash = %s AND user_id = %d AND rp_id = %s AND label = %s',
            $this->credentials, $hash, $user, $rpId, $label
        )) === $hash;
    }

    public function remove(int $user, string $rpId, string $hash): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $hash)) {
            throw new \InvalidArgumentException('Invalid credential identifier');
        }
        return $this->db->delete($this->credentials, [
            'credential_hash' => $hash, 'user_id' => $user, 'rp_id' => $rpId,
        ], ['%s', '%d', '%s']) === 1;
    }

    /** Serialize all web credential mutations for one account, including unprotected removals. */
    public function locked(int $user, callable $operation): mixed
    {
        if ($user<1) { throw new \InvalidArgumentException('Invalid lock owner'); }
        $key='aypk:'.substr(hash('sha256',DB_NAME.':'.$this->credentials.':'.$user),0,59);
        if ((string)$this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s,5)',$key))!=='1') {
            throw new \RuntimeException('Credential mutation lock unavailable');
        }
        try { return $operation(); }
        finally { $this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)',$key)); }
    }

    /** Caller holds the per-user mutation lock. Never remove the last key of a protected account. */
    public function removeKeepingLast(int $user,string $rpId,string $hash): bool
    {
        if (count($this->listForUser($user,$rpId))<=1) { return false; }
        return $this->remove($user,$rpId,$hash);
    }

    /** Compare exact old record bytes; never overwrite a concurrent counter update or removed credential. */
    public function replaceVerified(int $user, string $rawId, string $rpId, string $previous, string $updated): bool
    {
        if ($previous === $updated) {
            return $this->find($user, $rawId, $rpId) === $previous;
        }
        return $this->db->query($this->db->prepare(
            'UPDATE %i SET record_json = %s WHERE credential_hash = %s AND user_id = %d AND credential_id = %s AND rp_id = %s AND BINARY record_json = BINARY %s',
            $this->credentials, $updated, hash('sha256',$rawId), $user, self::encode($rawId), $rpId, $previous
        )) === 1;
    }

    public function find(int $user, string $rawId, string $rpId): ?string
    {
        $record = $this->db->get_var($this->db->prepare(
            'SELECT record_json FROM %i WHERE credential_hash = %s AND user_id = %d AND credential_id = %s AND rp_id = %s',
            $this->credentials, hash('sha256', $rawId), $user, self::encode($rawId), $rpId
        ));
        return is_string($record) ? $record : null;
    }
}
