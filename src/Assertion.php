<?php
declare(strict_types=1);
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- The full vendor/product namespace AY\Passkeys is specific to this plugin and is retained for existing PHP SDK integrations.
namespace AY\Passkeys;

use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

final class Assertion
{
    public static function options(string $origin, array $rows): array
    {
        if (Environment::origin($origin) !== $origin || !$rows || count($rows) > 100) {
            throw new \InvalidArgumentException('Invalid authentication context');
        }
        return [
            'rpId' => (string) wp_parse_url($origin, PHP_URL_HOST),
            'allowCredentials' => array_map(static fn(array $row): array => ['type'=>'public-key','id'=>$row['credential_id']], $rows),
            'userVerification'=>'required', 'timeout'=>120000,
        ];
    }

    public static function id(string $json): string
    {
        if (strlen($json) > 131072) { throw new \InvalidArgumentException('Oversize assertion'); }
        $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data['type'] ?? null) !== 'public-key'
            || !is_string($data['rawId'] ?? null) || ($data['id'] ?? null) !== $data['rawId']) {
            throw new \InvalidArgumentException('Invalid credential');
        }
        $id = Registration::decode($data['rawId']);
        if (strlen($id) > 1023) { throw new \InvalidArgumentException('Invalid ID'); }
        return $id;
    }

    /** Only server-issued options and a record looked up for the selected user/RP are accepted. */
    public static function verify(string $origin, array $options, string $handle, string $stored, string $json): string
    {
        $id = self::id($json);
        $rp = (string) wp_parse_url($origin, PHP_URL_HOST);
        if (Environment::origin($origin) !== $origin || strlen($handle) !== 32
            || ($options['rpId'] ?? null) !== $rp || ($options['userVerification'] ?? null) !== 'required'
            || !in_array(Storage::encode($id), array_column($options['allowCredentials'] ?? [], 'id'), true)) {
            throw new \InvalidArgumentException('Invalid assertion policy');
        }
        $input = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        foreach (['clientDataJSON','authenticatorData','signature'] as $field) {
            if (!is_string($input['response'][$field] ?? null)) { throw new \InvalidArgumentException('Invalid assertion response'); }
            Registration::decode($input['response'][$field]);
        }
        $userHandle = $input['response']['userHandle'] ?? null;
        if ($userHandle !== null && (!is_string($userHandle) || !hash_equals($handle, Registration::decode($userHandle)))) {
            throw new \InvalidArgumentException('User handle mismatch');
        }
        $client = json_decode(Registration::decode($input['response']['clientDataJSON']), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($client) || ($client['type'] ?? null) !== 'webauthn.get' || ($client['origin'] ?? null) !== $origin
            || (array_key_exists('crossOrigin', $client) && $client['crossOrigin'] !== false)
            || (array_key_exists('topOrigin', $client) && $client['topOrigin'] !== $origin)) {
            throw new \InvalidArgumentException('Origin or ceremony mismatch');
        }
        $support = AttestationStatementSupportManager::create();
        $support->add(NoneAttestationStatementSupport::create());
        $serializer = (new WebauthnSerializerFactory($support))->create();
        $record = $serializer->deserialize($stored, CredentialRecord::class, 'json');
        $request = $serializer->deserialize(json_encode($options, JSON_THROW_ON_ERROR), PublicKeyCredentialRequestOptions::class, 'json');
        $credential = $serializer->deserialize($json, PublicKeyCredential::class, 'json');
        if (!$record instanceof CredentialRecord || !$request instanceof PublicKeyCredentialRequestOptions
            || !$credential instanceof PublicKeyCredential || !$credential->response instanceof AuthenticatorAssertionResponse
            || !hash_equals($id, $record->publicKeyCredentialId) || !hash_equals($handle, $record->userHandle)
            || !$credential->response->authenticatorData->isUserVerified()) {
            throw new \RuntimeException('Credential binding or UV failed');
        }
        $factory = new CeremonyStepManagerFactory();
        $factory->setAllowedOrigins([$origin]);
        $updated = AuthenticatorAssertionResponseValidator::create($factory->requestCeremony())
            ->check($record, $credential->response, $request, $rp, $handle);
        return $serializer->serialize($updated, 'json');
    }
}
