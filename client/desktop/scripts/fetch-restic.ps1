# Lädt restic für Windows von den offiziellen GitHub-Releases und prüft die Datei gegen SHA256SUMS.
#
#   pwsh fetch-restic.ps1 -Version 0.18.1 -OutDir dist
#
# Ergebnis: <OutDir>\restic.exe. Schlägt die Prüfsumme fehl, bricht das Skript ab.
param(
    [Parameter(Mandatory = $true)][string]$Version,
    [Parameter(Mandatory = $true)][string]$OutDir
)
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'

$base = "https://github.com/restic/restic/releases/download/v$Version"
$asset = "restic_${Version}_windows_amd64.zip"
$tmp = Join-Path ([System.IO.Path]::GetTempPath()) ("restic-" + [System.Guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Force -Path $tmp | Out-Null
New-Item -ItemType Directory -Force -Path $OutDir | Out-Null

try {
    Invoke-WebRequest -UseBasicParsing -Uri "$base/SHA256SUMS" -OutFile (Join-Path $tmp 'SHA256SUMS')
    Invoke-WebRequest -UseBasicParsing -Uri "$base/$asset" -OutFile (Join-Path $tmp $asset)

    $line = Get-Content (Join-Path $tmp 'SHA256SUMS') | Where-Object { $_ -match ("\s" + [regex]::Escape($asset) + "$") } | Select-Object -First 1
    if (-not $line) { throw "Keine Prüfsumme für $asset in SHA256SUMS" }
    $expected = ($line -split '\s+')[0].ToLower()
    $actual = (Get-FileHash -Algorithm SHA256 -Path (Join-Path $tmp $asset)).Hash.ToLower()
    if ($expected -ne $actual) { throw "Prüfsumme von $asset stimmt nicht: erwartet $expected, erhalten $actual" }
    Write-Host "SHA256 OK: $asset ($actual)"

    Expand-Archive -Path (Join-Path $tmp $asset) -DestinationPath $tmp -Force
    $exe = Get-ChildItem -Path $tmp -Filter 'restic_*_windows_amd64.exe' | Select-Object -First 1
    if (-not $exe) { throw "restic.exe nicht im Archiv gefunden" }
    Copy-Item $exe.FullName (Join-Path $OutDir 'restic.exe') -Force
    Write-Host "restic.exe -> $OutDir"
}
finally {
    Remove-Item -Recurse -Force $tmp -ErrorAction SilentlyContinue
}
