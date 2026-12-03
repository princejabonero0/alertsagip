param(
    [string]$BaseUrl = 'http://127.0.0.1:8080'
)

$ErrorActionPreference = 'Stop'
function Get-Csrf([Microsoft.PowerShell.Commands.WebRequestSession]$Session) {
    return (Invoke-RestMethod -WebSession $Session -Uri "$BaseUrl/api/csrf").token
}

$guest = New-Object Microsoft.PowerShell.Commands.WebRequestSession
$phone = '09' + (Get-Random -Minimum 100000000 -Maximum 999999999)
$device = [guid]::NewGuid().ToString()
$csrf = Get-Csrf $guest

$sent = Invoke-RestMethod -WebSession $guest -Method Post -Uri "$BaseUrl/api/reports/otp/send" `
    -Headers @{ 'X-CSRF-Token' = $csrf } -ContentType 'application/json' `
    -Body (@{ phone=$phone; device_id=$device } | ConvertTo-Json)
if (-not $sent.development_otp) { throw 'OTP was not issued in development mode' }

Invoke-RestMethod -WebSession $guest -Method Post -Uri "$BaseUrl/api/reports/otp/verify" `
    -Headers @{ 'X-CSRF-Token' = $csrf } -ContentType 'application/json' `
    -Body (@{ phone=$phone; device_id=$device; otp=$sent.development_otp } | ConvertTo-Json) | Out-Null

$submitted = Invoke-RestMethod -WebSession $guest -Method Post -Uri "$BaseUrl/api/reports" `
    -Headers @{ 'X-CSRF-Token' = $csrf } -ContentType 'application/json' `
    -Body (@{
        type='fire'; description='Capstone end-to-end emergency demonstration';
        phone=$phone; device_id=$device; reporter_name='Capstone Reporter';
        location_source='gps'; lat=10.2428; lng=123.7952; barangay_id=14;
        is_panic=$false; client_report_id=[guid]::NewGuid().ToString()
    } | ConvertTo-Json)

$incidentCode = $submitted.incident_code
$trackingToken = $submitted.tracking_token
$tracked = Invoke-RestMethod -Uri "$BaseUrl/api/track/$trackingToken"
if ($tracked.incident.code -ne $incidentCode) { throw 'Tracking link returned the wrong incident' }

$dispatcher = New-Object Microsoft.PowerShell.Commands.WebRequestSession
$csrf = Get-Csrf $dispatcher
Invoke-RestMethod -WebSession $dispatcher -Method Post -Uri "$BaseUrl/api/auth/login" `
    -Headers @{ 'X-CSRF-Token' = $csrf } -ContentType 'application/json' `
    -Body (@{ email='dispatcher1@sagipalert.test'; password='ChangeMe!2026' } | ConvertTo-Json) | Out-Null

Invoke-RestMethod -WebSession $dispatcher -Method Put -Uri "$BaseUrl/api/dispatcher/incidents/$($tracked.incident.id)/verification" `
    -Headers @{ 'X-CSRF-Token' = $csrf } -ContentType 'application/json' `
    -Body (@{ verification='verified'; priority='critical'; severity='severe'; reason='Caller confirmed an active fire' } | ConvertTo-Json) | Out-Null

$assignment = Invoke-RestMethod -WebSession $dispatcher -Method Post -Uri "$BaseUrl/api/dispatcher/incidents/$($tracked.incident.id)/assignments" `
    -Headers @{ 'X-CSRF-Token' = $csrf } -ContentType 'application/json' `
    -Body (@{ responder_id=2 } | ConvertTo-Json)

$responder = New-Object Microsoft.PowerShell.Commands.WebRequestSession
$csrf = Get-Csrf $responder
Invoke-RestMethod -WebSession $responder -Method Post -Uri "$BaseUrl/api/auth/login" `
    -Headers @{ 'X-CSRF-Token' = $csrf } -ContentType 'application/json' `
    -Body (@{ email='resp.mdrrmo1@sagipalert.test'; password='ChangeMe!2026' } | ConvertTo-Json) | Out-Null

Invoke-RestMethod -WebSession $responder -Method Put -Uri "$BaseUrl/api/responder/assignments/$($assignment.assignment_id)/response" `
    -Headers @{ 'X-CSRF-Token' = $csrf } -ContentType 'application/json' `
    -Body (@{ action='accept' } | ConvertTo-Json) | Out-Null

Invoke-RestMethod -WebSession $responder -Method Put -Uri "$BaseUrl/api/responder/incidents/$($tracked.incident.id)/status" `
    -Headers @{ 'X-CSRF-Token' = $csrf } -ContentType 'application/json' `
    -Body (@{ status='en_route'; activity='Responder en route'; outcome='' } | ConvertTo-Json) | Out-Null

Invoke-RestMethod -WebSession $responder -Method Post -Uri "$BaseUrl/api/responder/incidents/$($tracked.incident.id)/location" `
    -Headers @{ 'X-CSRF-Token' = $csrf } -ContentType 'application/json' `
    -Body (@{ lat=10.2431; lng=123.7954; accuracy_m=8; heading=180; speed_mps=12 } | ConvertTo-Json) | Out-Null

Invoke-RestMethod -WebSession $responder -Method Put -Uri "$BaseUrl/api/responder/incidents/$($tracked.incident.id)/status" `
    -Headers @{ 'X-CSRF-Token' = $csrf } -ContentType 'application/json' `
    -Body (@{ status='on_scene'; activity='Responder arrived on scene'; outcome='' } | ConvertTo-Json) | Out-Null

$resolved = Invoke-RestMethod -WebSession $responder -Method Put -Uri "$BaseUrl/api/responder/incidents/$($tracked.incident.id)/status" `
    -Headers @{ 'X-CSRF-Token' = $csrf } -ContentType 'application/json' `
    -Body (@{ status='resolved'; activity='Fire contained and scene secured'; outcome='Resolved - no casualties' } | ConvertTo-Json)

$live = Invoke-RestMethod -Uri "$BaseUrl/api/track/$trackingToken/live-location"

$csrf = Get-Csrf $guest
$feedback = Invoke-RestMethod -WebSession $guest -Method Post -Uri "$BaseUrl/api/track/$trackingToken/feedback" `
    -Headers @{ 'X-CSRF-Token' = $csrf } -ContentType 'application/json' `
    -Body (@{ rating=5; comment='Capstone end-to-end demonstration completed successfully' } | ConvertTo-Json)

[pscustomobject]@{
    result='PASS'
    incidentCode=$incidentCode
    incidentId=$tracked.incident.id
    assignmentId=$assignment.assignment_id
    resolved=$resolved.status
    liveTrackingActive=$live.tracking_active
    feedback=$feedback.ok
} | ConvertTo-Json -Depth 5
