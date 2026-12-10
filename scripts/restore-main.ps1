# Run this on main to get the single database back to main's state after working on the VCI branch.
# It drops EVERY table (so all VCI-branch tables/columns and all VCI data are gone), re-runs main's migrations
# (including any data they seed) and then runs the main DatabaseSeeder.
#
#   powershell -File scripts\restore-main.ps1
$ErrorActionPreference = 'Stop'
Set-Location (Split-Path -Parent $PSScriptRoot)

$branch = (git branch --show-current).Trim()
if ($branch -ne 'main') {
    Write-Host "You are on '$branch'. Run 'git checkout main' first." -ForegroundColor Red
    exit 1
}

php artisan optimize:clear | Out-Null
php artisan migrate:fresh --seed --force
if ($LASTEXITCODE -ne 0) { Write-Host 'Rebuild FAILED - see the error above.' -ForegroundColor Red; exit 1 }

php artisan optimize:clear | Out-Null
Write-Host 'Done: database is back to main. Log out / use a private window to clear any old VCI session.' -ForegroundColor Green
