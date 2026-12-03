param([string]$BaseUrl='http://127.0.0.1:8080')
$s=New-Object Microsoft.PowerShell.Commands.WebRequestSession
$c=(Invoke-RestMethod -WebSession $s -Uri "$BaseUrl/api/csrf").token
Invoke-RestMethod -WebSession $s -Method Post -Uri "$BaseUrl/api/auth/login" -Headers @{'X-CSRF-Token'=$c} -ContentType 'application/json' -Body (@{email='dispatcher1@sagipalert.test';password='ChangeMe!2026'}|ConvertTo-Json)|Out-Null
$a=Invoke-RestMethod -WebSession $s -Uri "$BaseUrl/api/dispatcher/responders/availability"
$a.responders|Select-Object responder_id,full_name,status,unit_name|ConvertTo-Json -Depth 4
