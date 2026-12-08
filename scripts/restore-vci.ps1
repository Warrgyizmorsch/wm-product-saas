# Run this while on VCI-Demo-Branch to rebuild the single database for the VCI demo:
# drops every table, runs all migrations (including the VCI-only ones), then VciDemoSeeder
# (VCI tenant, roles, users, demo data).
#
#   powershell -File scripts\restore-vci.ps1
$ErrorActionPreference = 'Stop'
Set-Location (Split-Path -Parent $PSScriptRoot)

$branch = (git branch --show-current).Trim()
if ($branch -ne 'VCI-Demo-Branch') {
    Write-Host "You are on '$branch'. Run 'git checkout VCI-Demo-Branch' first." -ForegroundColor Red
    exit 1
}

php artisan optimize:clear | Out-Null
php artisan migrate:fresh --force
if ($LASTEXITCODE -ne 0) { Write-Host 'Migration FAILED - see the error above.' -ForegroundColor Red; exit 1 }
php artisan db:seed --class=VciDemoSeeder --force
if ($LASTEXITCODE -ne 0) { Write-Host 'VciDemoSeeder FAILED - see the error above.' -ForegroundColor Red; exit 1 }

php artisan optimize:clear | Out-Null
Write-Host 'Done: VCI demo database ready. Log in as admin@example.com (VCI tenant, password: password).' -ForegroundColor Green
