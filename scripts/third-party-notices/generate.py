#!/usr/bin/env python3
"""Polder – Hinweise zu Drittkomponenten (THIRD_PARTY_NOTICES) erzeugen.

Erfasst die mitgelieferten Komponenten Dritter und schreibt ihre Lizenztexte – nur aus den Paketen bzw. Quellen
selbst, nichts von Hand ergänzt:

  THIRD_PARTY_NOTICES.txt                                 alles (Server, Web, Agent, Apps, restic, Installer)
  client/notices/agent.txt                                Polder Agent (Linux, Windows, macOS; /agent/ und Downloads)
  client/notices/windows.txt                              Windows-Installer (Desktop-App, Agent, restic, NSIS)
  client/notices/macos.txt                                macOS-Paket (Desktop-App, Agent, restic)
  android/app/src/main/assets/THIRD_PARTY_NOTICES.txt     Android-App (liegt in der APK)

Quellen: server/composer.lock (ohne Dev-Pakete), Go-Module von Agent und Desktop-App (go list -deps je Zielsystem),
das restic-Release (RESTIC_VERSION aus deploy/bin/polder-build-clients, eingebaute Module laut „go version -m“),
web/vendor, die Release-Abhängigkeiten der Android-App (android/app/build.gradle.kts, aufgelöst mit Gradle ohne
Android-SDK), der NSIS-Installer-Stub (Debian-Paket nsis-common) und WebView2Loader.dll (NuGet-Paket).

Benötigt: python3, go, composer, gradle (oder GRADLE=/pfad/gradle), curl-Zugang zu GitHub, proxy.golang.org,
Maven Central, Google Maven und api.nuget.org; für NSIS apt-get (oder ein installiertes nsis-common).

Aufruf aus dem Repository:  python3 scripts/third-party-notices/generate.py
Danach die geänderten Dateien prüfen und committen; die Clients übernehmen sie beim nächsten Bau
(polder-build-clients bzw. automatisch nach polder-update, Einstellung CLIENT_BUILD_ON_UPDATE).
"""
import glob
import hashlib
import io
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import urllib.request
import xml.etree.ElementTree as ET
import zipfile

REPO = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
HERE = os.path.dirname(os.path.abspath(__file__))
WORK = tempfile.mkdtemp(prefix='polder-notices-')
POLDER_PACKAGE = 'com.lumamedien.polder'
SPDX = 'https://raw.githubusercontent.com/spdx/license-list-data/main/text/{}.txt'
LIC_RE = re.compile(r'^(licen[cs]e|copying|notice|patents|unlicense)', re.I)


def run(args, cwd=None, env=None, check=True):
    r = subprocess.run(args, cwd=cwd, env=env, capture_output=True, text=True)
    if check and r.returncode != 0:
        sys.exit(f'Fehlgeschlagen: {" ".join(args)}\n{r.stderr[-3000:]}')
    return r.stdout


def fetch(url, binary=True):
    req = urllib.request.Request(url, headers={'User-Agent': 'polder-third-party-notices'})
    with urllib.request.urlopen(req, timeout=60) as r:
        data = r.read()
    return data if binary else data.decode('utf-8')


def say(msg):
    print(msg, file=sys.stderr, flush=True)


# --- Lizenztexte, Einträge, Ausgabe ---------------------------------------------------------------------------
class Notices:
    def __init__(self):
        self.texts = {}     # Schlüssel → (Titel, Text)
        self.sections = []  # (Ziele, Überschrift, Einleitung, Einträge)

    def text(self, body, title):
        norm = re.sub(r'\s+', ' ', body).strip()
        key = hashlib.sha256(norm.encode()).hexdigest()
        self.texts.setdefault(key, (title, body.strip('\n')))
        return key

    def section(self, targets, heading, intro=''):
        s = (set(targets), heading, intro, [])
        self.sections.append(s)
        return s[3]

    def render(self, target, header):
        lines = list(header)
        used = []
        for targets, heading, intro, entries in self.sections:
            if target != 'all' and target not in targets:
                continue
            visible = [e for e in entries if target == 'all' or not e.get('only') or target in e['only']]
            if not visible:
                continue
            lines += [heading, '-' * 72]
            if intro:
                lines += [intro, '']
            for e in visible:
                refs = []
                for k in e['texts']:
                    if k not in used:
                        used.append(k)
                    refs.append(f'T-{used.index(k) + 1:03d}')
                lines.append(f'- {e["name"]} {e.get("version", "")}'.rstrip())
                lines.append(f'    Lizenz: {e["license"]}')
                for n in [n for n in e.get('note', '').split('\n') if n]:
                    lines.append(f'    {n}')
                lines.append(f'    Text: {", ".join(refs) if refs else "—"}')
            lines.append('')
        lines += ['', 'ANHANG: LIZENZTEXTE', '=' * 72]
        for i, k in enumerate(used, 1):
            title, body = self.texts[k]
            lines += ['', f'[T-{i:03d}] {title}', '-' * 72, body]
        return '\n'.join(lines) + '\n'


N = Notices()


def licensecheck(files):
    if not files:
        return {}
    exe = os.path.join(WORK, 'licensecheck')
    if not os.path.exists(exe):
        run(['go', 'build', '-o', exe, '.'], cwd=os.path.join(HERE, 'licensecheck'))
    out = {}
    for line in run([exe] + files).splitlines():
        p = line.split('\t')
        out[p[0]] = p[2] if len(p) > 2 else ''
    return out


# --- Go -----------------------------------------------------------------------------------------------------
GOMODCACHE = run(['go', 'env', 'GOMODCACHE']).strip()
GOROOT = run(['go', 'env', 'GOROOT']).strip()


def esc(p):
    return re.sub(r'[A-Z]', lambda m: '!' + m.group(0).lower(), p)


def go_dir(path, version):
    d = f'{GOMODCACHE}/{esc(path)}@{version}'
    if not os.path.isdir(d):
        out = run(['go', 'mod', 'download', '-json', f'{path}@{version}'], cwd=WORK, env=dict(os.environ, GOFLAGS='-mod=mod'))
        d = json.loads(out).get('Dir', d)
    return d


def lic_files(d):
    return [f for f in sorted(glob.glob(d + '/*')) if os.path.isfile(f) and LIC_RE.match(os.path.basename(f))
            and not os.path.basename(f).upper().startswith('LICENSE-LOGO')]


def go_entry(path, version, subs=(), only=None, note=''):
    d = go_dir(path, version)
    files = lic_files(d)
    sub_files = [(label, f) for sub, label in subs for f in lic_files(f'{d}/{sub}')]
    ids = licensecheck(files + [f for _, f in sub_files])
    lic, refs = [], []
    for f in files:
        b = os.path.basename(f)
        refs.append(N.text(open(f, encoding='utf-8', errors='replace').read(), f'{path} {version} – {b}'))
        if ids.get(f) and not b.upper().startswith(('NOTICE', 'PATENTS', 'LICENSE-3RD')):
            lic.append(ids[f])
    for label, f in sub_files:
        rel = os.path.relpath(f, d)
        refs.append(N.text(open(f, encoding='utf-8', errors='replace').read(), f'{path} {version} – {rel}'))
        lic.append(f'{label}: {ids.get(f) or "siehe Text"}')
    return {'name': path, 'version': version, 'license': ', '.join(dict.fromkeys(lic)) or 'siehe Text', 'texts': refs,
            'only': only, 'note': note}


def go_list(cwd, pkg, platforms, tags=''):
    res = {}
    for goos, goarch in platforms:
        args = ['go', 'list', '-deps', '-f', '{{if .Module}}{{.Module.Path}} {{.Module.Version}}{{end}}']
        if tags:
            args += ['-tags', tags]
        out = run(args + [pkg], cwd=cwd, env=dict(os.environ, GOOS=goos, GOARCH=goarch, CGO_ENABLED='0'))
        for line in out.splitlines():
            p = line.split()
            if len(p) == 2 and not p[0].startswith('github.com/LuMa-Medien/'):
                res.setdefault((p[0], p[1]), set()).add({'darwin': 'macos'}.get(goos, goos))
    return res


def go_std():
    return [N.text(open(f'{GOROOT}/LICENSE').read(), 'Go (Standardbibliothek und Laufzeit) – LICENSE'),
            N.text(open(f'{GOROOT}/PATENTS').read(), 'Go (Standardbibliothek und Laufzeit) – PATENTS')]


# --- Abschnitte -----------------------------------------------------------------------------------------------
def server_section():
    say('Server (composer.lock) …')
    tmp = os.path.join(WORK, 'composer')
    os.makedirs(tmp)
    for f in ('composer.json', 'composer.lock'):
        shutil.copy(os.path.join(REPO, 'server', f), tmp)
    run(['composer', 'install', '--no-dev', '--no-interaction', '--prefer-dist', '--no-scripts', '--no-autoloader', '-q'], cwd=tmp)
    entries = N.section({'all'}, '1. SERVER (PHP, per Composer bei der Installation geladen; composer.lock ohne Dev-Pakete)')
    for p in sorted(json.load(open(f'{tmp}/composer.lock'))['packages'], key=lambda x: x['name']):
        refs = [N.text(open(f, encoding='utf-8', errors='replace').read(), f'{p["name"]} {p["version"]} – {os.path.basename(f)}')
                for f in lic_files(f'{tmp}/vendor/{p["name"]}')]
        entries.append({'name': p['name'], 'version': p['version'], 'license': ', '.join(p.get('license', [])) or 'siehe Text', 'texts': refs})


def web_section():
    entries = N.section({'all'}, '2. WEB-OBERFLÄCHE (web/vendor)')
    for d in sorted(glob.glob(f'{REPO}/web/vendor/*/')):
        origin = open(d + 'HERKUNFT.txt', encoding='utf-8').readline().strip() if os.path.exists(d + 'HERKUNFT.txt') else ''
        refs = [N.text(open(f, encoding='utf-8').read(), f'web/vendor/{os.path.basename(d.rstrip("/"))} – {os.path.basename(f)}') for f in lic_files(d.rstrip('/'))]
        ids = licensecheck(lic_files(d.rstrip('/')))
        entries.append({'name': os.path.basename(d.rstrip('/')), 'license': ', '.join(v for v in ids.values() if v) or 'siehe Text', 'texts': refs, 'note': origin})


def agent_section():
    say('Agent (Go) …')
    entries = N.section({'agent', 'windows', 'macos'}, '3. POLDER AGENT (polder-agent: Linux, Windows, macOS – statisch gebautes Go-Programm)')
    entries.append({'name': 'Go-Standardbibliothek und -Laufzeit (The Go Authors)', 'version': '(Version des Build-Werkzeugs)', 'license': 'BSD-3-Clause', 'texts': go_std()})
    mods = go_list(f'{REPO}/client', './cmd/polder-agent', [('linux', 'amd64'), ('linux', 'arm64'), ('windows', 'amd64'), ('darwin', 'amd64'), ('darwin', 'arm64')])
    for (p, v), oss in sorted(mods.items()):
        only = None if {'windows', 'macos'} <= oss else oss | {'agent'}
        entries.append(go_entry(p, v, only=only, note='' if len(oss) == 3 else 'Nur in: ' + ', '.join(sorted(oss))))


def webview2_entry():
    d = go_dir(*next((k for k in DESKTOP_MODS if k[0] == 'github.com/wailsapp/go-webview2')))
    dll = open(f'{d}/webviewloader/x64/WebView2Loader.dll', 'rb').read()
    # VERSIONINFO (UTF-16): „FileVersion“, Füllzeichen, Wert
    m = re.search(r'FileVersion\x00+([0-9]+(?:\.[0-9]+){3})', dll.decode('utf-16-le', 'replace')) \
        or re.search(r'FileVersion\x00+([0-9]+(?:\.[0-9]+){3})', dll[1:].decode('utf-16-le', 'replace'))
    if not m:
        sys.exit('WebView2Loader.dll: Version nicht gefunden')
    ver = m.group(1)
    pkg = fetch(f'https://api.nuget.org/v3-flatcontainer/microsoft.web.webview2/{ver}/microsoft.web.webview2.{ver}.nupkg')
    z = zipfile.ZipFile(io.BytesIO(pkg))
    if z.read('build/native/x64/WebView2Loader.dll') != dll:
        sys.exit(f'WebView2Loader.dll weicht vom NuGet-Paket {ver} ab')
    return {'name': 'Microsoft Edge WebView2 Loader (WebView2Loader.dll, eingebettet über go-webview2)', 'version': ver,
            'license': 'BSD-3-Clause (Microsoft)', 'only': {'windows'},
            'texts': [N.text(z.read('LICENSE.txt').decode('utf-8-sig'), f'Microsoft.Web.WebView2 {ver} – LICENSE.txt')],
            'note': f'Nur Windows. Byte-gleich mit dem NuGet-Paket Microsoft.Web.WebView2 {ver}; Lizenztext aus diesem Paket.'}


DESKTOP_MODS = {}


def desktop_section():
    say('Desktop-App (Go, Wails) …')
    DESKTOP_MODS.update(go_list(f'{REPO}/client/desktop', '.', [('windows', 'amd64'), ('darwin', 'amd64'), ('darwin', 'arm64')], tags='desktop,production'))
    entries = N.section({'windows', 'macos'}, '4. DESKTOP-APP (Polder.exe im Windows-Installer, Polder.app im macOS-Paket; Wails)')
    entries.append({'name': 'Go-Standardbibliothek und -Laufzeit (The Go Authors)', 'version': '(Version des Build-Werkzeugs)', 'license': 'BSD-3-Clause', 'texts': go_std()})
    subs = {
        'github.com/wailsapp/wails/v2': [('internal/frontend/desktop/windows/winc', 'winc (nur Windows)'),
                                         ('internal/go-common-file-dialog', 'go-common-file-dialog (nur Windows)'),
                                         ('internal/typescriptify', 'typescriptify')],
        'github.com/wailsapp/go-webview2': [('webviewloader', 'webviewloader')],
    }
    for (p, v), oss in sorted(DESKTOP_MODS.items()):
        entries.append(go_entry(p, v, subs.get(p, ()), only=None if len(oss) == 2 else oss,
                                note='' if len(oss) == 2 else 'Nur in: ' + ', '.join(sorted(oss))))
    # WebView2Loader.dll (Microsoft) steckt nur mit dem Build-Tag native_webview2loader im Programm; Polder baut ohne
    # (Go-Loader von go-webview2). Mit dem Tag: webview2_entry() hier wieder anhängen.


def restic_section():
    ver = re.search(r'RESTIC_VERSION=\$\{RESTIC_VERSION:-([0-9.]+)\}', open(f'{REPO}/deploy/bin/polder-build-clients').read()).group(1)
    say(f'restic {ver} …')
    base = f'https://github.com/restic/restic/releases/download/v{ver}'
    sums = fetch(f'{base}/SHA256SUMS', binary=False)
    deps = set()
    for asset in (f'restic_{ver}_windows_amd64.zip', f'restic_{ver}_darwin_arm64.bz2', f'restic_{ver}_darwin_amd64.bz2'):
        data = fetch(f'{base}/{asset}')
        want = next(line.split()[0] for line in sums.splitlines() if line.split()[-1].lstrip('*') == asset)
        if hashlib.sha256(data).hexdigest() != want:
            sys.exit(f'{asset}: Prüfsumme falsch')
        if asset.endswith('.zip'):
            z = zipfile.ZipFile(io.BytesIO(data))
            data = z.read(next(n for n in z.namelist() if n.endswith('.exe')))
        else:
            import bz2
            data = bz2.decompress(data)
        f = os.path.join(WORK, 'restic-bin')
        open(f, 'wb').write(data)
        for line in run(['go', 'version', '-m', f]).splitlines():
            p = line.split()
            if p and p[0] == 'dep':
                deps.add((p[1], p[2]))
    entries = N.section({'windows', 'macos'}, f'5. RESTIC {ver} (restic.exe im Windows-Installer, restic im macOS-Paket; offizielles Release, unverändert)',
                        f'restic wird als eigenständiges Programm mitgeliefert (nicht mit Polder verlinkt). Quellcode:\n'
                        f'https://github.com/restic/restic/tree/v{ver} – darin enthaltene Go-Module (laut "go version -m"):')
    entries.append(go_entry('github.com/restic/restic', f'v{ver}'))
    for p, v in sorted(deps):
        e = go_entry(p, v)
        if 'MPL' in e['license']:
            e['note'] = f'MPL-2.0: Quellcode dieser Komponente (Go-Modul {p} {v}) über https://pkg.go.dev/{p}@{v}'
        entries.append(e)


def nsis_section():
    say('NSIS …')
    cp = '/usr/share/doc/nsis-common/copyright'
    if not os.path.exists(cp):
        d = os.path.join(WORK, 'nsis')
        os.makedirs(d)
        run(['apt-get', 'download', 'nsis-common'], cwd=d)
        deb = glob.glob(f'{d}/*.deb')[0]
        run(['dpkg-deb', '-x', deb, f'{d}/x'])
        cp = f'{d}/x/usr/share/doc/nsis-common/copyright'
    text = open(cp, encoding='utf-8').read()

    def block(name):
        m = re.search(r'^License: ' + re.escape(name) + r'\n((?: .*\n?)+)', text, re.M)
        if not m:
            sys.exit(f'NSIS: Lizenz {name} nicht gefunden')
        return '\n'.join(l[1:] for l in m.group(1).splitlines()).replace('\n.\n', '\n\n')

    def copyright_of(files):
        m = re.search(r'^Files: ' + re.escape(files) + r'\n((?:.*\n)*?)License:', text, re.M)
        return 'Copyright: ' + ' '.join(l.strip() for l in m.group(1).splitlines()).replace('Copyright: ', '') if m else ''

    entries = N.section({'windows'}, '6. WINDOWS-INSTALLER (Polder-Setup.exe, erzeugt mit NSIS 3; Installer-Stub mit LZMA-Entpacker)')
    entries.append({'name': 'NSIS (Nullsoft Scriptable Install System) – Installer-Stub', 'version': '3.x', 'license': 'Zlib',
                    'texts': [N.text(copyright_of('*') + '\n\n' + block('Zlib'), 'NSIS – Zlib')], 'note': 'Text aus der Copyright-Datei des Debian-Pakets nsis-common.'})
    entries.append({'name': 'NSIS LZMA-Entpacker (Igor Pavlov, Amir Szekely)', 'version': '3.x', 'license': 'CPL-1.0 mit Ausnahme für das LZMA-Modul',
                    'texts': [N.text(copyright_of('Source/7zip/*') + '\n\n' + block('lzma-cpl-exception'), 'NSIS LZMA – CPL-1.0 mit Ausnahme')],
                    'note': 'Text aus der Copyright-Datei des Debian-Pakets nsis-common.'})


# --- Android --------------------------------------------------------------------------------------------------
def toml_libs():
    """Bibliotheken und Versionen aus gradle/libs.versions.toml (einfaches Format ohne TOML-Bibliothek)."""
    text = open(f'{REPO}/android/gradle/libs.versions.toml', encoding='utf-8').read()
    versions = dict(re.findall(r'^([\w-]+)\s*=\s*"([^"]+)"', text.split('[libraries]')[0].split('[versions]')[1], re.M))
    libs = {}
    for name, body in re.findall(r'^([\w-]+)\s*=\s*\{([^}]*)\}', text.split('[libraries]')[1].split('[plugins]')[0], re.M):
        module = re.search(r'module\s*=\s*"([^"]+)"', body).group(1)
        ref = re.search(r'version\.ref\s*=\s*"([^"]+)"', body)
        libs[name] = (module, versions[ref.group(1)] if ref else None)
    return libs


def bom_versions(module, version):
    g, a = module.split(':')
    raw = fetch(f'https://dl.google.com/android/maven2/{g.replace(".", "/")}/{a}/{version}/{a}-{version}.pom')
    root = ET.fromstring(re.sub(rb'xmlns=["\'][^"\']+["\']', b'', raw, count=1))
    return {f'{d.findtext("groupId")}:{d.findtext("artifactId")}': d.findtext('version') for d in root.iter('dependency')}


def android_release_deps():
    libs = toml_libs()
    gradle = open(f'{REPO}/android/app/build.gradle.kts', encoding='utf-8').read()
    deps, boms = [], {}
    for kind, plat, alias in re.findall(r'^\s*(implementation)\((platform\()?libs\.([\w.]+)\)?\)', gradle, re.M):
        module, version = libs[alias.replace('.', '-')]
        if plat:
            boms.update(bom_versions(module, version))
        else:
            deps.append((module, version))
    out = []
    for module, version in deps:
        version = version or boms.get(module)
        if not version:
            sys.exit(f'Android: keine Version für {module}')
        out.append(f'{module}:{version}')
    kotlin = re.search(r'^kotlin\s*=\s*"([^"]+)"', open(f'{REPO}/android/gradle/libs.versions.toml').read(), re.M).group(1)
    out.append(f'org.jetbrains.kotlin:kotlin-stdlib:{kotlin}')
    return out


GRADLE_BUILD = r'''
val platformType = Attribute.of("org.jetbrains.kotlin.platform.type", String::class.java)
abstract class Compat : AttributeCompatibilityRule<String> {
    override fun execute(d: CompatibilityCheckDetails<String>) { if (d.consumerValue == "androidJvm" && d.producerValue == "jvm") d.compatible() }
}
abstract class Disamb : AttributeDisambiguationRule<String> {
    override fun execute(d: MultipleCandidatesDetails<String>) {
        if ("androidJvm" in d.candidateValues) d.closestMatch("androidJvm") else if ("jvm" in d.candidateValues) d.closestMatch("jvm")
    }
}
abstract class EnvCompat : AttributeCompatibilityRule<TargetJvmEnvironment> {
    override fun execute(d: CompatibilityCheckDetails<TargetJvmEnvironment>) { if (d.consumerValue?.name == "android") d.compatible() }
}
abstract class EnvDisamb : AttributeDisambiguationRule<TargetJvmEnvironment> {
    override fun execute(d: MultipleCandidatesDetails<TargetJvmEnvironment>) { d.candidateValues.firstOrNull { it.name == "android" }?.let { d.closestMatch(it) } }
}
dependencies.attributesSchema {
    attribute(platformType) { compatibilityRules.add(Compat::class.java); disambiguationRules.add(Disamb::class.java) }
    attribute(TargetJvmEnvironment.TARGET_JVM_ENVIRONMENT_ATTRIBUTE) { compatibilityRules.add(EnvCompat::class.java); disambiguationRules.add(EnvDisamb::class.java) }
}
val rel by configurations.creating {
    isCanBeConsumed = false
    isCanBeResolved = true
    attributes {
        attribute(Usage.USAGE_ATTRIBUTE, objects.named(Usage::class.java, Usage.JAVA_RUNTIME))
        attribute(Category.CATEGORY_ATTRIBUTE, objects.named(Category::class.java, Category.LIBRARY))
        attribute(platformType, "androidJvm")
        attribute(TargetJvmEnvironment.TARGET_JVM_ENVIRONMENT_ATTRIBUTE, objects.named(TargetJvmEnvironment::class.java, TargetJvmEnvironment.ANDROID))
    }
}
dependencies {
@DEPS@
}
tasks.register("listDeps") {
    doLast {
        val r = rel.incoming.resolutionResult
        r.allDependencies.filterIsInstance<org.gradle.api.artifacts.result.UnresolvedDependencyResult>().forEach { println("UNRES " + it.requested) }
        r.allComponents.mapNotNull { it.id as? org.gradle.api.artifacts.component.ModuleComponentIdentifier }
            .forEach { println("DEP ${it.group}:${it.module}:${it.version}") }
        rel.incoming.artifactView { lenient(true) }.artifacts.forEach { println("ART " + it.id.componentIdentifier + "\t" + it.file) }
    }
}
'''


def pom_license(gav, cache, depth=0):
    g, a, v = gav.split(':')
    paths = glob.glob(f'{cache}/{g}/{a}/{v}/*/{a}-{v}.pom')
    raw = open(paths[0], 'rb').read() if paths else None
    if raw is None:
        for base in ('https://dl.google.com/android/maven2', 'https://repo1.maven.org/maven2'):
            try:
                raw = fetch(f'{base}/{g.replace(".", "/")}/{a}/{v}/{a}-{v}.pom')
                break
            except Exception:
                pass
    if raw is None:
        return None, None
    root = ET.fromstring(re.sub(rb'xmlns=["\'][^"\']+["\']', b'', raw, count=1))
    ls = root.findall('./licenses/license')
    if ls:
        return '; '.join((l.findtext('name') or '').strip() for l in ls), (gav if depth else None)
    par = root.find('./parent')
    if par is not None and depth < 6:
        return pom_license(f'{par.findtext("groupId")}:{par.findtext("artifactId")}:{par.findtext("version")}', cache, depth + 1)
    return None, None


def android_section():
    say('Android (Gradle) …')
    d = os.path.join(WORK, 'gradle')
    os.makedirs(d)
    open(f'{d}/settings.gradle.kts', 'w').write('dependencyResolutionManagement { repositories { google(); mavenCentral() } }\nrootProject.name = "deps"\n')
    deps = android_release_deps()
    open(f'{d}/build.gradle.kts', 'w').write(GRADLE_BUILD.replace('@DEPS@', '\n'.join(f'    rel("{x}")' for x in deps)))
    gradle = os.environ.get('GRADLE') or shutil.which('gradle') or sys.exit('gradle fehlt (GRADLE=/pfad/zu/gradle)')
    out = run([gradle, '-q', '--no-daemon', 'listDeps'], cwd=d)
    unres = [l for l in out.splitlines() if l.startswith('UNRES ')]
    if unres:
        sys.exit('Android: nicht aufgelöst:\n' + '\n'.join(unres))
    gavs = sorted({l[4:] for l in out.splitlines() if l.startswith('DEP ')})
    arts = dict(l[4:].split('\t', 1) for l in out.splitlines() if l.startswith('ART '))
    cache = os.path.expanduser('~/.gradle/caches/modules-2/files-2.1')

    apache = N.text(fetch(SPDX.format('Apache-2.0'), binary=False), 'Apache License 2.0 (Text aus spdx/license-list-data; für Pakete, die laut POM unter Apache-2.0 stehen und keinen Text mitliefern)')
    mpl = N.text(fetch(SPDX.format('MPL-2.0'), binary=False), 'Mozilla Public License 2.0 (Text aus spdx/license-list-data)')
    # in Google-Pakete eingebettete Komponenten (third_party_licenses.txt/.json)
    gms = {}
    for gav, f in arts.items():
        try:
            z = zipfile.ZipFile(f)
        except Exception:
            continue
        if 'third_party_licenses.json' not in z.namelist():
            continue
        j = json.loads(z.read('third_party_licenses.json'))
        txt = z.read('third_party_licenses.txt')
        for name, v in j.items():
            body = txt[v['start']:v['start'] + v['length']].decode('utf-8', 'replace')
            gms.setdefault(name, {'text': body, 'from': set()})['from'].add(gav)
    sdk = N.text(gms['Android SDK Platforms']['text'], 'Android Software Development Kit License (Text aus third_party_licenses.txt der Google-Pakete, Eintrag "Android SDK Platforms")') if 'Android SDK Platforms' in gms else None

    entries = N.section({'android'}, '7. ANDROID-APP (Release-Abhängigkeiten aus android/app/build.gradle.kts; aufgelöst ohne Android-SDK)')
    for gav in gavs:
        g, a, v = gav.split(':')
        if a.endswith('-bom') or v.startswith('9999.0-empty'):
            continue
        name, via = pom_license(gav, cache)
        name = name or 'siehe Text'
        refs, note = [], []
        f = arts.get(gav)
        if f:
            try:
                z = zipfile.ZipFile(f)
                for n in z.namelist():
                    b = os.path.basename(n)
                    if re.match(r'(LICENSE|NOTICE)(\.(txt|md))?$', b, re.I) and 'publicsuffix' not in n:
                        refs.append(N.text(z.read(n).decode('utf-8', 'replace'), f'{gav} – {n}'))
                if 'okhttp3/internal/publicsuffix/NOTICE' in z.namelist():
                    refs.append(N.text(z.read('okhttp3/internal/publicsuffix/NOTICE').decode(), f'{gav} – okhttp3/internal/publicsuffix/NOTICE'))
                    refs.append(mpl)
                    note.append('Enthält publicsuffixes.gz (Public Suffix List, MPL-2.0); Quelle der Daten:')
                    note.append('https://publicsuffix.org/list/public_suffix_list.dat')
            except zipfile.BadZipFile:
                pass
        if 'Android Software Development Kit' in name and sdk:
            refs.append(sdk)
            note.insert(0, 'Proprietär (Google); Weitergabe als Teil einer App nach den Bedingungen der Lizenz.')
        elif 'Apache' in name and not any('LICENSE' in N.texts[k][0] for k in refs):
            refs.append(apache)
            note.insert(0, 'Lizenz laut POM' + (f' (geerbt von {via})' if via else ''))
        elif 'BSD' in name and not refs and 'Protocol Buffers for Java' in gms:
            refs.append(N.text(gms['Protocol Buffers for Java']['text'], 'Protocol Buffers for Java (aus third_party_licenses.txt der Google-Pakete)'))
            note.insert(0, 'Eingebettete Kopie von Protocol Buffers (Lizenz laut POM)')
        entries.append({'name': gav, 'license': name, 'texts': refs, 'note': '\n'.join(note)})
    embedded = N.section({'android'}, '7a. IN DIE GOOGLE-PAKETE EINGEBETTETE KOMPONENTEN',
                         '(aus third_party_licenses.txt der Pakete Play Services, Firebase und Google ID; Version dort nicht angegeben)')
    for k in sorted(gms):
        if k == 'Android SDK Platforms':
            continue
        src = sorted(gms[k]['from'])
        embedded.append({'name': k, 'license': 'siehe Text', 'texts': [N.text(gms[k]['text'], f'{k} (aus third_party_licenses.txt von {src[0]})')],
                         'note': 'enthalten in: ' + ', '.join(src[:3]) + (' …' if len(src) > 3 else '')})


# --- Ausgabe --------------------------------------------------------------------------------------------------
HEADER = [
    'POLDER – HINWEISE ZU DRITTKOMPONENTEN (THIRD-PARTY NOTICES)',
    '=' * 72,
    '',
    'Polder (LuMa Medien) steht unter Apache License 2.0 mit Commons Clause (siehe LICENSE).',
    'Die folgenden Komponenten Dritter werden mit Polder ausgeliefert bzw. in die Programme eingebaut. Sie stehen',
    'unter ihren eigenen Lizenzen; die Commons Clause gilt für sie NICHT. Die Lizenztexte stammen aus den jeweiligen',
    'Paketen bzw. Quellen; gleiche Texte stehen nur einmal im Anhang (T-nnn).',
    '',
    'Erzeugt mit scripts/third-party-notices/generate.py.',
    '',
]
TARGETS = {
    'all': ('THIRD_PARTY_NOTICES.txt', 'Inhalt: alle Teile (Server, Web, Agent, Desktop-App, restic, Windows-Installer, Android-App).'),
    'agent': ('client/notices/agent.txt', 'Inhalt: Polder Agent (polder-agent).'),
    'windows': ('client/notices/windows.txt', 'Inhalt: Windows-Installer (Desktop-App, Polder Agent, restic, NSIS).'),
    'macos': ('client/notices/macos.txt', 'Inhalt: macOS-Paket (Desktop-App, Polder Agent, restic).'),
    'android': ('android/app/src/main/assets/THIRD_PARTY_NOTICES.txt', 'Inhalt: Android-App.'),
}


def main():
    try:
        server_section()
        web_section()
        agent_section()
        desktop_section()
        restic_section()
        nsis_section()
        android_section()
        for target, (path, scope) in TARGETS.items():
            out = os.path.join(REPO, path)
            os.makedirs(os.path.dirname(out), exist_ok=True)
            with open(out, 'w', encoding='utf-8') as fh:
                fh.write(N.render(target, HEADER + [scope, '']))
            say(f'{path}: {os.path.getsize(out) // 1024} KB')
    finally:
        shutil.rmtree(WORK, ignore_errors=True)


if __name__ == '__main__':
    main()
