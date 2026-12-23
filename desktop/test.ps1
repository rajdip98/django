# Install Billing-Setup.exe on Windows, use it, reinstall over it and remove it.
param([string]$Setup)
$ErrorActionPreference = 'Stop'
$dir = "$env:LOCALAPPDATA\Programs\Billing"
$data = "$env:USERPROFILE\BillingData"
$link = Join-Path ([Environment]::GetFolderPath('Desktop')) 'Billing.lnk'

function Check($name, $ok) {
  if (-not $ok) {
    if (Test-Path "$data\billing.log") { Get-Content "$data\billing.log" | Out-Host }
    Write-Host "::error::$name"; exit 1
  }
  Write-Host "::notice::passed: $name"
}
function WaitFor($seconds, $test) {
  foreach ($i in 1..$seconds) { if (& $test) { return $true }; Start-Sleep 1 }
  return $false
}
function Page {
  try { (Invoke-WebRequest -UseBasicParsing 'http://localhost:8000/').Content } catch { '' }
}
function Program { Get-Process pythonw -ErrorAction SilentlyContinue }
function Window { Get-Process msedge, chrome -ErrorAction SilentlyContinue | Where-Object MainWindowHandle -ne 0 }
function Install { (Start-Process $Setup '/S' -Wait -PassThru).ExitCode }

Check 'installs' ((Install) -eq 0)
Check 'desktop icon' (Test-Path $link)
Push-Location "$dir\app"
$env:DJANGO_SECRET_KEY = 'test'
# cmd joins the streams, because PowerShell treats error output as a failure.
cmd /c "`"$dir\python\python.exe`" manage.py test billing > `"$env:TEMP\tests.txt`" 2>&1"
$failed = $LASTEXITCODE
Get-Content "$env:TEMP\tests.txt" -Tail 30 | Out-Host
Check 'automated tests on Windows' ($failed -eq 0)
Pop-Location
Remove-Item Env:DJANGO_SECRET_KEY

Invoke-Item $link
Check 'opens from the icon' (WaitFor 60 { (Page) -match 'Set up your billing' })
Check 'own window' (WaitFor 60 { Window })
Window | ForEach-Object { Write-Host "::notice::window: $($_.ProcessName) '$($_.MainWindowTitle)'" }
Check 'refuses to install while open' ((Install) -ne 0)
Check 'still running after that' ((Page) -match 'Set up your billing')
Start-Sleep 5
Window | ForEach-Object { [void]$_.CloseMainWindow() }
Check 'stops when the window closes' (WaitFor 60 { -not (Program) })
Check 'data saved' (Test-Path "$data\db.sqlite3")

Check 'installs over an old version' ((Install) -eq 0)
Invoke-Item $link
Check 'opens again' (WaitFor 60 { (Page) -match 'Set up your billing' })
Check 'made a backup' (@(Get-ChildItem "$data\backups").Count -ge 1)
Check 'window again' (WaitFor 60 { Window })
Start-Sleep 5
Window | ForEach-Object { [void]$_.CloseMainWindow() }
Check 'stops again' (WaitFor 60 { -not (Program) })

Start-Process "$dir\Uninstall.exe" '/S' -Wait
Check 'removes the program' (WaitFor 60 { -not (Test-Path $dir) })
Check 'removes the icon' (-not (Test-Path $link))
Check 'keeps the bills' (Test-Path "$data\db.sqlite3")
