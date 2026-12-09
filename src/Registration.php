<?php
declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- The full vendor/product namespace AY\Passkeys is specific to this plugin and is retained for existing PHP SDK integrations.
namespace AY\Passkeys;

use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

/** WebAuthn registration only. No authentication or session issuance. */
final class Registration
{
    public static function options(string $origin, string $handle, string $name, string $display, array $exclude = []): array
    {
        if (Environment::origin($origin) !== $origin || strlen($handle) !== 32) {
            throw new \InvalidArgumentException('Invalid registration context');
        }
        return [
            'rp' => ['id' => (string) wp_parse_url($origin, PHP_URL_HOST), 'name' => 'WordPress'],
            'user' => ['id' => Storage::encode($handle), 'name' => $name, 'displayName' => $display],
            'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]],
            'authenticatorSelection' => ['residentKey' => 'preferred', 'userVerification' => 'required'],
            'attestation' => 'none', 'timeout' => 120000,
            'excludeCredentials' => $exclude,
        ];
    }

    public static function decode(string $value): string
    {
        if ($value === '' || !preg_match('/^[A-Za-z0-9_-]+$/D', $value)) {
            throw new \InvalidArgumentException('Invalid base64url');
        }
        $raw = base64_decode(strtr($value, '-_', '+/'), true);
        if ($raw === false || Storage::encode($raw) !== $value) {
            throw new \InvalidArgumentException('Invalid base64url');
        }
        return $raw;
    }

    /** Options must come from a consumed server-side ceremony, never the client. */
    public static function verify(string $origin, array $options, string $json): array
    {
        if (strlen($json) > 131072 || Environment::origin($origin) !== $origin) {
            throw new \InvalidArgumentException('Invalid registration payload');
        }
        $rp = (string) wp_parse_url($origin, PHP_URL_HOST);
        if (($options['rp']['id'] ?? null) !== $rp
            || ($options['authenticatorSelection']['userVerification'] ?? null) !== 'required'
            || ($options['attestation'] ?? null) !== 'none'
            || isset($options['mediation'])) {
            throw new \InvalidArgumentException('Invalid registration policy');
        }
        $input = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($input) || ($input['type'] ?? null) !== 'public-key'
            || !is_string($input['rawId'] ?? null) || ($input['id'] ?? null) !== $input['rawId']
            || !is_string($input['response']['clientDataJSON'] ?? null)
            || !is_string($input['response']['attestationObject'] ?? null)) {
            throw new \InvalidArgumentException('Invalid credential');
        }
        $id = self::decode($input['rawId']);
        if (strlen($id) > 1023) {
            throw new \InvalidArgumentException('Invalid credential ID');
        }
        $client = json_decode(self::decode($input['response']['clientDataJSON']), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($client) || ($client['type'] ?? null) !== 'webauthn.create'
            || ($client['origin'] ?? null) !== $origin
            || (array_key_exists('crossOrigin', $client) && $client['crossOrigin'] !== false)
            || (array_key_exists('topOrigin', $client) && $client['topOrigin'] !== $origin)) {
            throw new \InvalidArgumentException('Origin or ceremony mismatch');
        }

        $support = AttestationStatementSupportManager::create();
        $support->add(NoneAttestationStatementSupport::create());
        $serializer = (new WebauthnSerializerFactory($support))->create();
        $creation = $serializer->deserialize(json_encode($options, JSON_THROW_ON_ERROR), PublicKeyCredentialCreationOptions::class, 'json');
        $credential = $serializer->deserialize($json, PublicKeyCredential::class, 'json');
        if (!$creation instanceof PublicKeyCredentialCreationOptions
            || !$credential instanceof PublicKeyCredential
            || !$credential->response instanceof AuthenticatorAttestationResponse) {
            throw new \RuntimeException('Invalid response type');
        }
        $factory = new CeremonyStepManagerFactory();
        $factory->setAllowedOrigins([$origin]);
        $factory->setAttestationStatementSupportManager($support);
        $record = AuthenticatorAttestationResponseValidator::create($factory->creationCeremony())
            ->check($credential->response, $creation, $rp);
        if (!$record instanceof CredentialRecord || !hash_equals($id, $record->publicKeyCredentialId)
            || !hash_equals($creation->user->id, $record->userHandle)
            || $record->uvInitialized !== true) {
            throw new \RuntimeException('Credential binding or verification failed');
        }
        return ['id' => $id, 'record' => $serializer->serialize($record, 'json')];
    }
}
