<?php
declare(strict_types=1);
// Separate process, exercise the actual shipped scoped vendor bootstrap.
$root=$argv[1]??'';
require $root.'/vendor/scoper-autoload.php';
foreach(['UUID_TYPE_DCE'=>4,'UUID_TYPE_NAME'=>1] as $name=>$value) {
    if(!defined($name)||constant($name)!==$value) {throw new RuntimeException('UUID alias mismatch: '.$name);}
}
$uuid=\AYPKVendor\Symfony\Polyfill\Uuid\Uuid::uuid_create(4);
if(!\AYPKVendor\Symfony\Polyfill\Uuid\Uuid::uuid_is_valid($uuid) || \AYPKVendor\Symfony\Polyfill\Uuid\Uuid::uuid_type($uuid)!==4) {
    throw new RuntimeException('UUID generation failed');
}
echo "PASS: scoped UUID bootstrap preserves both legacy aliases and random UUID generation.\n";
