# Installs the SpheRealm agent. Start install.cmd as administrator, it calls this.
# Removes it: install.cmd uninstall
param([string] $Action = 'install')
$ErrorActionPreference = 'Stop'
$base = Join-Path $env:ProgramFiles 'SpheRealm Agent'
$package = $PSScriptRoot

$user = New-Object Security.Principal.WindowsPrincipal ([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $user.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    Write-Host 'Run install.cmd as administrator.'
    exit 1
}

if ($Action -eq 'uninstall') {
    $agent, $python = (Get-Content "$base\current" -TotalCount 1).Trim() -split ' '
    & "$base\runtimes\$python\python\python.exe" -I -B "$base\versions\$agent\main.py" uninstall
    if ($LASTEXITCODE -eq 0) { Remove-Item $base -Recurse -Force }
    exit $LASTEXITCODE
}

if (-not [Environment]::Is64BitOperatingSystem) { Write-Host 'The agent needs a 64-bit Windows.'; exit 1 }

function Expand-Package($archive, $folder) {
    if (Test-Path "$folder.new") { Remove-Item "$folder.new" -Recurse -Force }
    New-Item "$folder.new" -ItemType Directory -Force | Out-Null
    & "$env:SystemRoot\System32\tar.exe" -xzf $archive -C "$folder.new"
    if ($LASTEXITCODE -ne 0) { throw "$archive cannot be unpacked." }
    if (Test-Path $folder) { Remove-Item $folder -Recurse -Force }
    Move-Item "$folder.new" $folder
}

$agent, $python = (Get-Content "$package\versions" -TotalCount 1).Trim() -split ' '
# An installed agent keeps its files open.
Stop-ScheduledTask -TaskName 'SpheRealm Agent' -ErrorAction SilentlyContinue
Get-Process -Name python, pythonw -ErrorAction SilentlyContinue | Where-Object { $_.Path -like "$base\runtimes\*" } | Stop-Process -Force
New-Item "$base\versions", "$base\runtimes" -ItemType Directory -Force | Out-Null
Expand-Package "$package\python.tar.gz" "$base\runtimes\$python"
Expand-Package "$package\agent.tar.gz" "$base\versions\$agent"
& "$base\runtimes\$python\python\python.exe" -I -B "$base\versions\$agent\main.py" install $package
exit $LASTEXITCODE
