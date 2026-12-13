"""Validate the exact tested directory ZIP and stage approved listing assets."""
from pathlib import Path, PurePosixPath
from zipfile import ZipFile
import hashlib, re, sys

archive, version, target = Path(sys.argv[1]), sys.argv[2], Path(sys.argv[3])
assert re.fullmatch(r'[0-9]+\.[0-9]+\.[0-9]+', version)
target.mkdir(parents=True, exist_ok=False)
with ZipFile(archive) as z:
    assert z.testzip() is None
    names = z.namelist()
    assert len(names) == len(set(names))
    for i in z.infolist():
        p = PurePosixPath(i.filename)
        assert p.parts[0] == 'ay-passkeys' and not p.is_absolute()
        assert '..' not in p.parts and '\\' not in i.filename
        assert (i.external_attr >> 16) & 0o170000 != 0o120000
        assert not any(x.lower() in ('test','tests','phpunit','.github','.svn','fixtures','examples') for x in p.parts)
        assert p.suffix.lower() not in ('.po','.mo','.pot')
    z.extractall(target)
root=target/'ay-passkeys'
bootstrap=(root/'ay-passkeys.php').read_text()
assert re.search(r'^\s*\* Version: '+re.escape(version)+r'\s*$',bootstrap,re.M)
assert 'load_plugin_textdomain(' not in bootstrap
assert f'Stable tag: {version}' in (root/'readme.txt').read_text().splitlines()
assert (root/'composer.json').is_file() and (root/'composer.lock').is_file()
assert (root/'vendor/scoper-autoload.php').is_file()
assert not (root/'languages').exists()
assets=Path('AY-Passkeys-1.0.0-WordPress-Assets.zip')
if assets.exists():
    assert hashlib.sha256(assets.read_bytes()).hexdigest()=='7a1e412a2fbcec3c9051f116ff4aa1c095fea9ce0d0f9ad809bdf89532cae2af'
    allowed={'banner-772x250.png','banner-1544x500.png','icon-128x128.png','icon-256x256.png','icon.svg',*(f'screenshot-{i}.png' for i in range(1,6))}
    out=target/'directory-assets'
    out.mkdir()
    with ZipFile(assets) as z:
        assert z.testzip() is None
        assert set(z.namelist())=={'assets/'+x for x in allowed}
        for name in allowed:
            (out/name).write_bytes(z.read('assets/'+name))
    print('PASS: approved directory artwork staged.')
else:
    print('No local asset archive. Existing SVN listing assets must be complete.')
print('PASS: verified directory package staged; no bundled language catalogs or test directories.')
