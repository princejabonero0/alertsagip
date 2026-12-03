param(
    [switch]$SkipDatabase
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

if (-not (Test-Path '.env')) {
    Copy-Item '.env.example' '.env'
    Write-Host 'Created .env from .env.example. Update secrets before use.' -ForegroundColor Yellow
}

if (-not (Test-Path 'storage/logs')) { New-Item -ItemType Directory -Force -Path 'storage/logs' | Out-Null }
if (-not (Test-Path 'storage/uploads')) { New-Item -ItemType Directory -Force -Path 'storage/uploads' | Out-Null }

Write-Host 'Checking PHP...' -ForegroundColor Cyan
& C:\xampp\php\php.exe -v

if (-not $SkipDatabase) {
    if (-not (Get-Command psql -ErrorAction SilentlyContinue)) {
        throw 'psql is not on PATH. Add PostgreSQL bin to PATH or apply migrations manually.'
    }
    Write-Host 'Apply migrations and seed manually with the commands documented in README.md.' -ForegroundColor Yellow
}

Write-Host 'SagipAlert setup scaffolding complete.' -ForegroundColor Green
