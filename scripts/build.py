"""Build the WordPress directory installer from runtime files."""

import argparse
import hashlib
import json
from pathlib import Path
import re
from zipfile import ZIP_DEFLATED, ZipFile, ZipInfo

root = Path(__file__).resolve().parents[1]
slug = 'tickloom-signups'
parser = argparse.ArgumentParser()
parser.add_argument('--output', type=Path, default=root / 'dist' / f'{slug}.zip')
parser.add_argument('--extract', action='store_true')
args = parser.parse_args()
out = args.output.resolve()
out.parent.mkdir(parents=True, exist_ok=True)
files = [root / n for n in ('LICENSE', 'readme.txt', 'uninstall.php', f'{slug}.php')]
for directory, suffixes in [('includes', {'.php'}), ('assets', {'.js', '.css', '.webp'}), ('blocks', {'.json'})]:
    folder = root / directory
    files.extend(p for p in folder.rglob('*') if p.is_file() and p.suffix in suffixes)
contents = {}
for path in sorted(files):
    assert not path.is_symlink() and path.is_file() and path.resolve().is_relative_to(root)
    contents[path.relative_to(root).as_posix()] = path.read_bytes()
version = re.search(rb'^ \* Version: ([\d.]+)$', contents[f'{slug}.php'], re.M)[1].decode()
assert f"define( 'TICKLOOM_SIGNUPS_VERSION', '{version}' );".encode() in contents[f'{slug}.php']
assert f'Stable tag: {version}\n'.encode() in contents['readme.txt']
assert json.loads(contents['blocks/signup/block.json'])['version'] == version
with ZipFile(out, 'w', compression=ZIP_DEFLATED, compresslevel=9) as archive:
    for name, body in contents.items():
        info = ZipInfo(f'{slug}/{name}', (2000, 1, 1, 0, 0, 0))
        info.external_attr = 0o100644 << 16
        info.compress_type = ZIP_DEFLATED
        archive.writestr(info, body, compress_type=ZIP_DEFLATED, compresslevel=9)
    assert archive.testzip() is None
manifest = {'version': version, 'zip_sha256': hashlib.sha256(out.read_bytes()).hexdigest(),
            'files': {name: hashlib.sha256(body).hexdigest() for name, body in contents.items()}}
out.with_suffix('.json').write_text(json.dumps(manifest, indent=2, sort_keys=True) + '\n')
if args.extract:
    destination = out.parent / slug
    assert not destination.exists()
    with ZipFile(out) as archive:
        archive.extractall(out.parent)
print(f'{out}: {len(contents)} files, SHA-256 {manifest["zip_sha256"]}')
