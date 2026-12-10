"""Fail closed on test files, stale class maps, or wrong distribution-specific localization."""
from pathlib import Path
import re,sys
root=Path(sys.argv[1])
variant=sys.argv[2]
assert variant in ('wordpress-org','standalone')
for p in root.rglob('*'):
    rel=p.relative_to(root)
    assert not any(x.lower() in ('test','tests','phpunit','examples','demo','benchmarks','fixtures','.github') for x in rel.parts), rel
for f in ('autoload_static.php','autoload_classmap.php','autoload_psr4.php'):
    s=(root/'vendor/composer'/f).read_text()
    assert '/doctrine/deprecations/src/PHPUnit/' not in s and '/symfony/clock/Test/' not in s, f
    assert 'VerifyDeprecations' not in s and 'ClockSensitiveTrait' not in s, f
bootstrap=(root/'ay-passkeys.php').read_text()
catalogs=[p for p in root.rglob('*') if p.is_file() and p.suffix in ('.po','.mo','.pot')]
assert (root/'composer.json').is_file() and (root/'composer.lock').is_file()
if variant=='wordpress-org':
    assert not catalogs and not (root/'languages').exists()
    assert 'load_plugin_textdomain(' not in bootstrap and 'Domain Path:' not in bootstrap
else:
    assert len(catalogs)==8 and all(p.parent==root/'languages' for p in catalogs)
    assert bootstrap.count('load_plugin_textdomain(')==1
print('PASS: '+variant+' package excludes test folders; Composer maps, configuration and localization layout verified.')
