# Requires PowerShell 7.4+, Git, PHP and Composer 2.
param([string] $FrontendArchive)

$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $true

$root = Split-Path -Parent $PSScriptRoot
$build = New-Item -ItemType Directory -Path (Join-Path $root 'build') -Force
$stage = New-Item -ItemType Directory -Path (Join-Path $build.FullName ([guid]::NewGuid().ToString()))

try {
    # Export the committed application files.
    $sourceZip = Join-Path $stage.FullName 'source.zip'
    git -C $root archive --format=zip --prefix=phpback/ --output="$sourceZip" HEAD -- `
        .htaccess app public writable env spark composer.json composer.lock README.md CHANGELOG.md LICENSE.TXT
    [IO.Compression.ZipFile]::ExtractToDirectory($sourceZip, $stage.FullName)

    $package = Join-Path $stage.FullName 'phpback'
    $dist = Join-Path $package 'public/dist'
    if ($FrontendArchive) {
        New-Item -ItemType Directory -Path $dist -Force | Out-Null
        tar -xzf $FrontendArchive --strip-components=2 -C $dist package/dist
    } else {
        Copy-Item -LiteralPath (Join-Path $root 'public/dist') -Destination $dist -Recurse
    }
    if (-not (Test-Path -LiteralPath (Join-Path $dist '.vite/manifest.json'))) {
        throw 'Missing frontend assets. Run npm ci and npm run build or provide a frontend package archive.'
    }
    composer --working-dir="$package" install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress
    composer --working-dir="$package" check-platform-reqs --no-dev

    $output = Join-Path $build.FullName 'phpback.zip'
    $packageZip = Join-Path $stage.FullName 'phpback.zip'
    [IO.Compression.ZipFile]::CreateFromDirectory($package, $packageZip, 'Optimal', $true)
    [IO.File]::Move($packageZip, $output, $true)
    Write-Output "Built $output"
} finally {
    # Only remove the staging directory created under this build directory.
    $stagePath = (Resolve-Path -LiteralPath $stage.FullName).ProviderPath
    if ((Split-Path -Parent $stagePath) -eq $build.FullName) {
        Remove-Item -LiteralPath $stagePath -Recurse -Force
    }
}
