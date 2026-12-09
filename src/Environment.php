<?php
declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- The full vendor/product namespace AY\Passkeys is specific to this plugin and is retained for existing PHP SDK integrations.
namespace AY\Passkeys;

final class Environment
{
    /** Candidate origin from configured URL. Diagnostic only, not a WebAuthn validator. */
    public static function origin(string $siteUrl): ?string
    {
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $siteUrl)) {
            return null;
        }
        $parts = wp_parse_url($siteUrl);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }
        $host = strtolower($parts['host'] ?? '');
        if ($host === '' || strlen($host) > 253 || !str_contains($host, '.')
            || filter_var($host, FILTER_VALIDATE_IP) !== false
            || preg_match('/^[0-9.]+$/D', $host)
            || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || str_ends_with($host, '.')) {
            return null;
        }
        $port = $parts['port'] ?? 443;
        if ($port < 1 || $port > 65535) {
            return null;
        }
        return 'https://' . $host . ($port === 443 ? '' : ':' . $port);
    }
}
