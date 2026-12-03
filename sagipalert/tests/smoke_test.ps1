param(
    [string]$BaseUrl = 'http://localhost:8080'
)

Write-Host 'SagipAlert smoke test' -ForegroundColor Cyan

try {
    $health = Invoke-RestMethod -Uri "$BaseUrl/api/health" -TimeoutSec 10
    if (-not $health.ok) { throw 'Health endpoint did not return ok=true' }
    Write-Host 'PASS: health endpoint' -ForegroundColor Green
} catch {
    Write-Host "FAIL: health endpoint - $($_.Exception.Message)" -ForegroundColor Red
    exit 1
}

try {
    $csrf = Invoke-RestMethod -Uri "$BaseUrl/api/csrf" -TimeoutSec 10
    if (-not $csrf.token) { throw 'CSRF token was not returned' }
    Write-Host 'PASS: CSRF endpoint' -ForegroundColor Green
} catch {
    Write-Host "FAIL: CSRF endpoint - $($_.Exception.Message)" -ForegroundColor Red
    exit 1
}

Write-Host 'PASS: HTTP smoke checks complete' -ForegroundColor Green
