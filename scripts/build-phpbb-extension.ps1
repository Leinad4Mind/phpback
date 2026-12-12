$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $true

$root = Split-Path -Parent $PSScriptRoot
$source = Join-Path $root 'integrations/phpbb'
$build = New-Item -ItemType Directory -Path (Join-Path $root 'build') -Force
$output = Join-Path $build.FullName 'phpback-phpbb-sso.zip'

Compress-Archive -LiteralPath (Join-Path $source 'leinad4mind') -DestinationPath $output -Force
Write-Output "Built $output"
