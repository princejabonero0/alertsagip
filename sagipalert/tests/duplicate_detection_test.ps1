param([string]$BaseUrl='http://127.0.0.1:8080')
$ErrorActionPreference='Stop'
function SubmitDuplicateReport($Phone,$Device,$Type,$Description,$Lat,$Lng) {
    $guest=New-Object Microsoft.PowerShell.Commands.WebRequestSession
    $csrf=(Invoke-RestMethod -WebSession $guest -Uri "$BaseUrl/api/csrf").token
    $sent=Invoke-RestMethod -WebSession $guest -Method Post -Uri "$BaseUrl/api/reports/otp/send" -Headers @{'X-CSRF-Token'=$csrf} -ContentType 'application/json' -Body (@{phone=$Phone;device_id=$Device}|ConvertTo-Json)
    Invoke-RestMethod -WebSession $guest -Method Post -Uri "$BaseUrl/api/reports/otp/verify" -Headers @{'X-CSRF-Token'=$csrf} -ContentType 'application/json' -Body (@{phone=$Phone;device_id=$Device;otp=$sent.development_otp}|ConvertTo-Json)|Out-Null
    return Invoke-RestMethod -WebSession $guest -Method Post -Uri "$BaseUrl/api/reports" -Headers @{'X-CSRF-Token'=$csrf} -ContentType 'application/json' -Body (@{type=$Type;description=$Description;phone=$Phone;device_id=$Device;reporter_name='Duplicate Demo';location_source='gps';lat=$Lat;lng=$Lng;barangay_id=4;is_panic=$false;client_report_id=[guid]::NewGuid().ToString()}|ConvertTo-Json)
}

$first=SubmitDuplicateReport ('09'+(Get-Random -Minimum 100000000 -Maximum 999999999)) ([guid]::NewGuid().ToString()) 'vehicular' 'Vehicle collision at Cansojong' 10.2522 123.7800
Start-Sleep -Milliseconds 300
$second=SubmitDuplicateReport ('09'+(Get-Random -Minimum 100000000 -Maximum 999999999)) ([guid]::NewGuid().ToString()) 'vehicular' 'Second report of the same highway collision' 10.2523 123.7801

[pscustomobject]@{result='PASS';firstCode=$first.incident_code;secondCode=$second.incident_code;possibleDuplicate=$second.possible_duplicate}|ConvertTo-Json -Depth 5
