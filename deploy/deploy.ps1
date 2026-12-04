# Sends the last commit to the demo server and puts it on the air:
#
#     powershell -ExecutionPolicy Bypass -File deploy\deploy.ps1 root@SERVER_IP
#
# The interface is built here, where the Thmanyah fonts are (they are not in
# git), so the server needs neither git nor Node.
# -PackOnly makes the package and sends nothing.
param(
    [string] $Server,
    [switch] $PackOnly
)

$ErrorActionPreference = 'Stop'
Set-Location (Split-Path $PSScriptRoot)

function Assert-Ok([string] $What) {
    if ($LASTEXITCODE -ne 0) { throw "Stopped: $What failed." }
}

if (-not $Server -and -not $PackOnly) { throw 'Say where: deploy.ps1 root@SERVER_IP' }
if (git status --porcelain) { throw 'Commit your changes first: only what is committed is sent.' }

npm.cmd run build
Assert-Ok 'the build'

$package = Join-Path $env:TEMP 'tannour.tar'
git archive --format=tar --output=$package HEAD
Assert-Ok 'packing the code'
& "$env:SystemRoot\System32\tar.exe" -rf $package public/build
Assert-Ok 'packing the interface'

if ($PackOnly) {
    Write-Output "Packed: $package"
    exit
}

$release = '/var/www/tannour/releases/' + (Get-Date -Format 'yyyyMMddHHmmss')

scp $package "${Server}:/tmp/tannour.tar"
Assert-Ok 'the upload'
ssh $Server "mkdir -p $release && tar -xf /tmp/tannour.tar -C $release && rm /tmp/tannour.tar && bash $release/deploy/release.sh"
Assert-Ok 'the release'

Remove-Item $package
