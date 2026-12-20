# Started by the scheduled task. Runs the current version, and goes back to the previous one if
# an update does not work (see spherealm/update.py).
Set-Location $PSScriptRoot
while ($true) {
    $agent, $python = (Get-Content current -TotalCount 1).Trim() -split ' '
    & "runtimes\$python\python\python.exe" -I -B "versions\$agent\main.py" run
    $next = (Get-Content current -TotalCount 1).Trim()
    # If `current` changed meanwhile, this was the old version making place for an update.
    if ((Test-Path trying) -and (Test-Path previous) -and $next -eq "$agent $python") {
        Move-Item current failed -Force
        (Get-Item failed).LastWriteTime = Get-Date
        Move-Item previous current -Force
        Remove-Item trying -Force
    }
    Start-Sleep -Seconds 10
}
