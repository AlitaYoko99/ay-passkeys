#!/usr/bin/env python3
"""Generate standard gettext catalogs for the bundled translations (no build dependencies)."""
from pathlib import Path
import ast, gettext, json, re, struct, sys
root = Path(__file__).resolve().parent.parent
source = json.loads((root/'languages/de_CH.json').read_text())
pattern = re.compile(r"(?:__|_e|esc_html__|esc_attr__)\(\s*'((?:\\.|[^'\\])*)'\s*,\s*'ay-passkeys'\s*\)")
messages = set()
for path in [root/'ay-passkeys.php', root/'uninstall.php', *(root/'src').glob('*.php')]:
    messages.update(ast.literal_eval("'"+m+"'") for m in pattern.findall(path.read_text()))
assert set(source) == messages, f"Missing: {sorted(messages-set(source))}; obsolete: {sorted(set(source)-messages)}"
assert all(isinstance(v,str) and v.strip() for v in source.values())
for k,v in source.items():
    assert re.findall(r'%[sd]',k)==re.findall(r'%[sd]',v), k
target=Path(sys.argv[1]); target.mkdir(parents=True, exist_ok=True)
def quote(s):
    return json.dumps(s,ensure_ascii=False)
for locale in ['de_CH','de_DE','de_AT','de_CH_informal']:
    # Swiss German spelling for Switzerland, standard German spelling elsewhere.
    # Only explicit whole-word substitutions for the catalog's known occurrences.
    table={k:v for k,v in source.items()}
    if locale in ('de_DE','de_AT'):
        table={k:v.replace('abzuschliessen','abzuschließen').replace('Schliesse','Schließe').replace('anschliessend','anschließend').replace('abschliessen','abschließen').replace('ausser','außer') for k,v in table.items()}
    header=f'Project-Id-Version: AY Passkeys 1.0.0-rc.1\nLanguage: {locale}\nMIME-Version: 1.0\nContent-Type: text/plain; charset=UTF-8\nContent-Transfer-Encoding: 8bit\nPlural-Forms: nplurals=2; plural=(n != 1);\n'
    table['']=header
    base=target/f'ay-passkeys-{locale}'
    base.with_suffix('.po').write_text('\n\n'.join('msgid '+quote(k)+'\nmsgstr '+quote(v) for k,v in sorted(table.items()))+'\n',encoding='utf-8')
    entries=sorted((k.encode(),v.encode()) for k,v in table.items())
    n=len(entries); offset=28+16*n
    originals=b''; translated=b''; a=[]; b=[]
    for k,v in entries:
        a.append((len(k),offset+len(originals))); originals+=k+b'\0'
    for k,v in entries:
        b.append((len(v),offset+len(originals)+len(translated))); translated+=v+b'\0'
    data=struct.pack('<7I',0x950412de,0,n,28,28+8*n,0,0)+b''.join(struct.pack('<2I',*x) for x in a+b)+originals+translated
    mo=base.with_suffix('.mo');mo.write_bytes(data)
    with mo.open('rb') as f:
        loaded=gettext.GNUTranslations(f)
        assert all(loaded.gettext(k)==v for k,v in table.items() if k)
    print(f'{locale}: {n-1} translated messages, verified MO')
