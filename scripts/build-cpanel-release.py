"""Build a local, secret-free cPanel release; never connects to the hosting server."""
import argparse
import datetime
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import uuid
import zipfile

ROOT = Path(__file__).resolve().parent.parent


def run(command, cwd, log, env=None):
    with log.open('wb') as output:
        result = subprocess.run(command, cwd=cwd, env=env, stdout=output, stderr=subprocess.STDOUT)
    if result.returncode:
        raise RuntimeError(f'Command failed; inspect local log: {log.name}')


VENDOR_PREFIX = 'si-melayur-app/vendor/'


def write_release_file(package, name, content):
    # Windows file modes otherwise become world-writable 0666 after extraction.
    entry = zipfile.ZipInfo(name)
    entry.create_system = 3
    entry.external_attr = 0o100644 << 16
    package.writestr(entry, content, compress_type=zipfile.ZIP_DEFLATED, compresslevel=6)


def release_files(layout, previous_archive):
    if previous_archive is not None:
        with zipfile.ZipFile(previous_archive) as previous:
            for entry in previous.infolist():
                if entry.filename.startswith(VENDOR_PREFIX) and not entry.is_dir():
                    yield entry.filename, previous.read(entry)

    for directory, subdirectories, filenames in os.walk(layout):
        directory = Path(directory)
        if previous_archive is not None and directory == layout / 'si-melayur-app':
            subdirectories.remove('vendor')
        for filename in filenames:
            path = directory / filename
            relative = path.relative_to(layout).as_posix()
            if relative != 'release-manifest.json':
                yield relative, path.read_bytes()


def reuse_production_vendor(previous_archive, private):
    destination = (private / 'vendor').resolve()

    with zipfile.ZipFile(previous_archive) as package:
        for filename in ('composer.json', 'composer.lock'):
            if package.read('si-melayur-app/' + filename) != (private / filename).read_bytes():
                raise RuntimeError(f'The previous release has a different {filename}.')

        lock = json.loads((private / 'composer.lock').read_bytes())
        installed = json.loads(package.read(VENDOR_PREFIX + 'composer/installed.json'))
        expected = {(item['name'], item['version']) for item in lock['packages']}
        available = {(item['name'], item['version']) for item in installed['packages']}
        if installed.get('dev') is not False or available != expected:
            raise RuntimeError('The previous release does not contain the locked production dependencies.')

        for entry in package.infolist():
            if entry.is_dir() or not entry.filename.startswith(VENDOR_PREFIX):
                continue
            target = (destination / entry.filename.removeprefix(VENDOR_PREFIX)).resolve()
            if target == destination or not target.is_relative_to(destination):
                raise RuntimeError('A vendor entry in the previous release has an invalid path.')
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(package.read(entry))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php', required=True)
    parser.add_argument('--composer', required=True)
    parser.add_argument('--label', help='Release filename suffix, using lowercase letters, digits, and hyphens.')
    parser.add_argument('--reuse-vendor-from', type=Path, help='Trusted previous cPanel ZIP with the same composer.lock.')
    args = parser.parse_args()
    if args.label is not None and not re.fullmatch(r'[a-z0-9]+(?:-[a-z0-9]+)*', args.label):
        parser.error('--label must use lowercase letters and digits separated by hyphens')
    php = str(Path(args.php).resolve())
    composer = str(Path(args.composer).resolve())
    version = subprocess.check_output([php, '-r', 'echo PHP_VERSION;'], text=True).strip()
    if not version.startswith('8.5.'):
        raise RuntimeError('Build with PHP 8.5.x.')
    commit = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=ROOT, text=True).strip()
    tag = datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%SZ') + '-' + uuid.uuid4().hex[:6]
    output = ROOT / '.codex-artifacts' / 'releases' / tag
    layout = output / 'layout'
    private = layout / 'si-melayur-app'
    public = layout / 'public_html' / 'si-melayur'
    private.mkdir(parents=True)
    public.mkdir(parents=True)
    candidates = subprocess.check_output(['git', 'ls-files', '--cached', '--others', '--exclude-standard', '-z'], cwd=ROOT).split(b'\0')
    for raw in candidates:
        if not raw:
            continue
        relative = raw.decode('utf-8')
        path = ROOT / relative
        if not path.is_file() or path.is_symlink() or not path.resolve().is_relative_to(ROOT):
            continue
        target = None
        if relative in {'artisan', 'composer.json', 'composer.lock', 'database/seeders/DatabaseSeeder.php'} \
                or relative.startswith(('app/', 'config/', 'routes/', 'resources/views/', 'lang/', 'database/migrations/')) \
                or relative in {'bootstrap/app.php', 'bootstrap/providers.php'}:
            target = private / relative
        elif relative == 'storage/app/knowledge-base/metadata/documents.json' \
                or re.fullmatch(r'storage/app/knowledge-base/processed/KB-\d{3}[^/]*\.md', relative):
            target = private / relative
        elif relative in {'public/.htaccess', 'public/favicon.ico', 'public/robots.txt'} \
                or (relative.startswith('public/images/') and '/uploads/' not in relative and path.suffix.lower() in {'.png', '.jpg', '.jpeg', '.svg', '.ico', '.webp'}):
            target = public / relative.removeprefix('public/')
        if target:
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(path, target)
    for directory in ['bootstrap/cache', 'database/factories', 'storage/app/private/google', 'storage/app/private/deployment',
                      'storage/app/public', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'deploy']:
        destination = private / directory
        destination.mkdir(parents=True, exist_ok=True)
        (destination / '.gitkeep').touch()
    uploaded = private / 'storage/app/knowledge-base/metadata/uploaded-documents.json'
    uploaded.write_text(json.dumps({'schema_version': '1.0', 'documents': []}, indent=2) + '\n', encoding='utf-8')
    shutil.copyfile(ROOT / 'deployment/cpanel/index.php', public / 'index.php')
    shutil.copyfile(ROOT / 'deployment/cpanel/initialize.php', private / 'deploy/initialize.php')

    template = (ROOT / '.env.production.example').read_text(encoding='utf-8-sig')
    settings = {
        'APP_URL': 'https://ppid.dkp.jatimprov.go.id/si-melayur',
        'QUEUE_CONNECTION': 'sync',
    }
    for key, value in settings.items():
        template = re.sub(r'^' + key + r'=.*$', key + '=' + value, template, flags=re.MULTILINE)
    template += '\nAPP_PUBLIC_PATH=../public_html/si-melayur\nASSET_URL=https://ppid.dkp.jatimprov.go.id/si-melayur\nSESSION_COOKIE=simelayur_session\nSESSION_PATH=/si-melayur\n'
    (private / '.env.cpanel.example').write_text(template, encoding='utf-8')
    (private / 'deploy/admin.example.json').write_text(json.dumps({'name': '', 'email': '', 'password': ''}, indent=2) + '\n', encoding='utf-8')
    if args.reuse_vendor_from is not None:
        reuse_production_vendor(args.reuse_vendor_from, private)
        run([php, '-r', "require 'vendor/autoload.php';"], private, output / 'autoload.log')
    else:
        run([php, composer, 'install', '--no-dev', '--prefer-dist', '--optimize-autoloader', '--no-interaction', '--no-scripts', '--no-plugins'], private, output / 'composer.log')
    run([php, composer, 'check-platform-reqs', '--no-dev'], private, output / 'platform.log')
    print('Production dependencies installed; building subdirectory assets.', flush=True)
    env = os.environ.copy()
    env['ASSET_URL'] = '/si-melayur'
    npm = shutil.which('npm.cmd') or shutil.which('npm')
    if not npm:
        raise RuntimeError('npm is required on the build computer.')
    run([npm, 'run', 'build', '--', '--outDir', str(public / 'build')], ROOT, output / 'build.log', env=env)

    # The font plugin emits root-relative font URLs independently of Vite's base.
    # Normalize generated font styles/metadata for this fixed installation prefix.
    for asset in (public / 'build').rglob('*'):
        if asset.suffix not in {'.css', '.json'}:
            continue
        text = asset.read_text(encoding='utf-8')
        fixed = re.sub(r'([\"\x27(])/build/', r'\1/si-melayur/build/', text)
        if fixed != text:
            asset.write_text(fixed, encoding='utf-8')

    shutil.copyfile(ROOT / 'deployment/cpanel/README.md', layout / 'PANDUAN-INSTALASI.md')
    finalize_release(layout, commit, version, settings['APP_URL'], args.label, args.reuse_vendor_from)


def finalize_release(layout, commit, version, base_url, label, previous_archive=None):
    secrets = []
    for line in (ROOT / '.env').read_text(encoding='utf-8-sig').splitlines():
        if '=' in line and not line.lstrip().startswith('#'):
            key, value = line.split('=', 1)
            value = value.strip().strip('\"\x27')
            if re.search(r'(KEY|TOKEN|PASSWORD|SECRET|HASH)$', key) and len(value) >= 24:
                secrets.append(value.encode())
    for credential in (ROOT / 'storage/app/private/google').glob('*.json'):
        data = json.loads(credential.read_text(encoding='utf-8-sig'))
        for key in ['private_key', 'private_key_id', 'client_secret']:
            if len(data.get(key, '')) >= 24:
                secrets.append(data[key].encode())
    output = layout.parent
    archive = output / f'si-melayur-cpanel-{label or commit[:7]}.zip'
    temp_archive = archive.with_suffix('.zip.tmp')
    files = []
    with zipfile.ZipFile(temp_archive, 'w') as package:
        for relative, content in release_files(layout, previous_archive):
            path = Path(relative)
            if any(secret in content for secret in secrets):
                raise RuntimeError(f'Local secret found in release: {relative}')
            if path.name in {'.env', 'hot', 'database.sqlite', 'auth.json'}:
                raise RuntimeError(f'Private/development file in release: {relative}')
            if relative.startswith('public_html/') and path.suffix == '.php' and path.name != 'index.php':
                raise RuntimeError(f'Unexpected public PHP entry: {relative}')
            files.append({'path': relative, 'bytes': len(content), 'sha256': hashlib.sha256(content).hexdigest()})
            write_release_file(package, relative, content)

        files.sort(key=lambda entry: entry['path'])
        snapshot = ''.join(entry['path'] + entry['sha256'] for entry in files if not entry['path'].startswith(VENDOR_PREFIX))
        manifest = {'created_at_utc': output.name, 'source_commit': commit,
                    'source_snapshot_sha256': hashlib.sha256(snapshot.encode()).hexdigest(),
                    'php_build_version': version, 'base_url': base_url, 'file_count': len(files),
                    'personal_credentials_included': False, 'participant_data_included': False, 'database_dump_included': False,
                    'uploaded_knowledge_base_included': False, 'files': files}
        manifest_contents = (json.dumps(manifest, indent=2) + '\n').encode()
        write_release_file(package, 'release-manifest.json', manifest_contents)

    temp_archive.replace(archive)
    (layout / 'release-manifest.json').write_bytes(manifest_contents)
    digest = hashlib.sha256(archive.read_bytes()).hexdigest()
    (output / (archive.name + '.sha256')).write_text(digest + '  ' + archive.name + '\n', encoding='utf-8')
    report = {'archive': str(archive), 'layout': str(layout), 'sha256': digest, 'bytes': archive.stat().st_size, 'files': len(files) + 1}
    (ROOT / '.codex-artifacts/latest-cpanel-release.json').write_text(json.dumps(report, indent=2), encoding='utf-8')
    print(json.dumps(report, indent=2))


if __name__ == '__main__':
    main()
