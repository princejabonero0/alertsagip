param([string]$BaseUrl='http://127.0.0.1:8080')
$ErrorActionPreference='Stop'
function Csrf($Session) { (Invoke-RestMethod -WebSession $Session -Uri "$BaseUrl/api/csrf").token }

$guest=New-Object Microsoft.PowerShell.Commands.WebRequestSession
$phone='09'+(Get-Random -Minimum 100000000 -Maximum 999999999)
$device=[guid]::NewGuid().ToString()
$csrf=Csrf $guest
$sent=Invoke-RestMethod -WebSession $guest -Method Post -Uri "$BaseUrl/api/reports/otp/send" -Headers @{'X-CSRF-Token'=$csrf} -ContentType 'application/json' -Body (@{phone=$phone;device_id=$device}|ConvertTo-Json)
Invoke-RestMethod -WebSession $guest -Method Post -Uri "$BaseUrl/api/reports/otp/verify" -Headers @{'X-CSRF-Token'=$csrf} -ContentType 'application/json' -Body (@{phone=$phone;device_id=$device;otp=$sent.development_otp}|ConvertTo-Json)|Out-Null
$submitted=Invoke-RestMethod -WebSession $guest -Method Post -Uri "$BaseUrl/api/reports" -Headers @{'X-CSRF-Token'=$csrf} -ContentType 'application/json' -Body (@{type='medical';description='Decline and reassignment demonstration';phone=$phone;device_id=$device;reporter_name='Capstone Decline Tester';location_source='gps';lat=10.2318;lng=123.7889;barangay_id=6;is_panic=$false;client_report_id=[guid]::NewGuid().ToString()}|ConvertTo-Json)
$tracked=Invoke-RestMethod -Uri "$BaseUrl/api/track/$($submitted.tracking_token)"

$dispatcher=New-Object Microsoft.PowerShell.Commands.WebRequestSession
$dispatcherCsrf=Csrf $dispatcher
Invoke-RestMethod -WebSession $dispatcher -Method Post -Uri "$BaseUrl/api/auth/login" -Headers @{'X-CSRF-Token'=$dispatcherCsrf} -ContentType 'application/json' -Body (@{email='dispatcher1@sagipalert.test';password='ChangeMe!2026'}|ConvertTo-Json)|Out-Null
Invoke-RestMethod -WebSession $dispatcher -Method Put -Uri "$BaseUrl/api/dispatcher/incidents/$($tracked.incident.id)/verification" -Headers @{'X-CSRF-Token'=$dispatcherCsrf} -ContentType 'application/json' -Body (@{verification='verified';priority='high';severity='severe';reason='Medical emergency confirmed'}|ConvertTo-Json)|Out-Null
$first=Invoke-RestMethod -WebSession $dispatcher -Method Post -Uri "$BaseUrl/api/dispatcher/incidents/$($tracked.incident.id)/assignments" -Headers @{'X-CSRF-Token'=$dispatcherCsrf} -ContentType 'application/json' -Body (@{responder_id=2}|ConvertTo-Json)

$responder=New-Object Microsoft.PowerShell.Commands.WebRequestSession
$responderCsrf=Csrf $responder
Invoke-RestMethod -WebSession $responder -Method Post -Uri "$BaseUrl/api/auth/login" -Headers @{'X-CSRF-Token'=$responderCsrf} -ContentType 'application/json' -Body (@{email='resp.mdrrmo1@sagipalert.test';password='ChangeMe!2026'}|ConvertTo-Json)|Out-Null
Invoke-RestMethod -WebSession $responder -Method Put -Uri "$BaseUrl/api/responder/assignments/$($first.assignment_id)/response" -Headers @{'X-CSRF-Token'=$responderCsrf} -ContentType 'application/json' -Body (@{action='decline';reason='Currently handling another emergency'}|ConvertTo-Json)|Out-Null

$second=Invoke-RestMethod -WebSession $dispatcher -Method Post -Uri "$BaseUrl/api/dispatcher/incidents/$($tracked.incident.id)/assignments" -Headers @{'X-CSRF-Token'=$dispatcherCsrf} -ContentType 'application/json' -Body (@{responder_id=7}|ConvertTo-Json)
$alerts=Invoke-RestMethod -WebSession $dispatcher -Uri "$BaseUrl/api/dispatcher/alerts"

[pscustomobject]@{result='PASS';incidentCode=$submitted.incident_code;firstAssignment=$first.assignment_id;secondAssignment=$second.assignment_id;openAlerts=$alerts.alerts.Count}|ConvertTo-Json -Depth 5
