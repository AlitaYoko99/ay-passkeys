<?php
declare(strict_types=1);
// Build-time only. The library's unqualified Symfony helper calls otherwise fall back to the wrong namespace.
$root=$argv[1]??'';
if (!is_file($root.'/symfony/deprecation-contracts/function.php')) { throw new RuntimeException('Unexpected vendor layout'); }
$count=0;
foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS)) as $file) {
    if (!$file->isFile() || $file->getExtension()!=='php' || str_contains($file->getPathname(),'/deprecation-contracts/')) { continue; }
    $path=$file->getPathname();
    $original=file_get_contents($path);
    $tokens=token_get_all($original);
    $output='';
    foreach($tokens as $i=>$token) {
        if(is_array($token) && $token[0]===T_STRING && $token[1]==='trigger_deprecation') {
            $j=$i+1;
            while(isset($tokens[$j]) && is_array($tokens[$j]) && $tokens[$j][0]===T_WHITESPACE){++$j;}
            $k=$i-1;
            while($k>=0 && is_array($tokens[$k]) && $tokens[$k][0]===T_WHITESPACE){--$k;}
            $previous=$tokens[$k]??null;
            if(($tokens[$j]??null)==='(' && !(is_array($previous)&&in_array($previous[0],[T_FUNCTION,T_OBJECT_OPERATOR,T_NULLSAFE_OBJECT_OPERATOR,T_DOUBLE_COLON],true))){
                $output.='\\AYPKVendor\\trigger_deprecation';++$count;continue;
            }
        }
        $output.=is_array($token)?$token[1]:$token;
    }
    if($output!==$original){file_put_contents($path,$output);}
}
if($count<1){throw new RuntimeException('Expected helper calls not found');}
echo "Qualified $count scoped deprecation helper calls.\n";
// Composer uses stable file IDs derived from the original package name/path. Give the scoped
// autoloaded bootstrap files separate IDs so another plugin cannot suppress their loading.
$files=$root.'/composer/autoload_files.php';
$static=$root.'/composer/autoload_static.php';
$map=require $files;
if(!is_array($map)||!$map){throw new RuntimeException('No Composer bootstrap files');}
foreach([$files,$static] as $path){
    $code=file_get_contents($path);
    foreach(array_keys($map) as $id){
        if(!preg_match('/^[0-9a-f]{32}$/D',$id)){throw new RuntimeException('Unexpected file ID');}
        $code=str_replace("'".$id."'","'".substr(hash('sha256','AYPKVendor070:'.$id),0,32)."'",$code,$replacements);
        if($replacements!==1){throw new RuntimeException('Unexpected Composer file map');}
    }
    file_put_contents($path,$code);
}
echo "Isolated ".count($map)." Composer bootstrap file IDs.\n";
