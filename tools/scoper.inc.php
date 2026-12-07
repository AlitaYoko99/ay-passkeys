<?php
declare(strict_types=1);

$finder = \Isolated\Symfony\Component\Finder\Finder::class;
return [
    'prefix'=>'AYPKVendor',
    'finders'=>[
        $finder::create()->files()->ignoreVCS(true)->in('vendor'),
        $finder::create()->append(['composer.json','composer.lock']),
    ],
    'expose-global-classes'=>false,
    'expose-global-functions'=>false,
    'expose-global-constants'=>false,
];
