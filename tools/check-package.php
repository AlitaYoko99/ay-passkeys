<?php
declare(strict_types=1);
$root=$argv[1]??'';
$foreign=$argv[2]??'';
require $foreign;
$unscoped=new ReflectionClass(Webauthn\CredentialRecord::class);
require $root.'/vendor/scoper-autoload.php';
$scoped=new ReflectionClass(AYPKVendor\Webauthn\CredentialRecord::class);
if (!str_starts_with((string)$scoped->getFileName(),$root.'/vendor/')
    || $scoped->getName()===$unscoped->getName()
    || (new ReflectionClass(Webauthn\CredentialRecord::class))->getFileName()!==$unscoped->getFileName()
    || !function_exists('AYPKVendor\\trigger_deprecation')
    || !class_exists(AYPKVendor\Symfony\Component\Serializer\Serializer::class)) {
    throw new RuntimeException('Scoped dependency isolation failed');
}
echo "Scoped and unscoped WebAuthn library coexist; scoped classes resolve inside package.\n";
