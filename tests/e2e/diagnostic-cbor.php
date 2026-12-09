<?php
declare(strict_types=1);
require $argv[1].'/vendor/scoper-autoload.php';
use AYPKVendor\CBOR\Decoder;
use AYPKVendor\Webauthn\StringStream;
for($i=0;$i<10000;$i++){
    // Synthetic random coordinate bytes exercise CBOR only; no crypto claim.
    $bytes=hex2bin('a5010203262001215820').random_bytes(32).hex2bin('225820').random_bytes(32);
    $stream=new StringStream($bytes);
    $key=Decoder::create()->decode($stream);
    $encoded=(string)$key;
    if(!$stream->isEOF()||$bytes!==$encoded){
        $offset=0;
        while($offset<min(strlen($bytes),strlen($encoded))&&$bytes[$offset]===$encoded[$offset]){++$offset;}
        throw new RuntimeException('CBOR re-encoding mismatch input_length='.strlen($bytes).' output_length='.strlen($encoded).' first_difference_offset='.$offset);
    }
}
echo "PASS: 10000 synthetic COSE CBOR round trips byte-identical on ".PHP_VERSION."\n";
