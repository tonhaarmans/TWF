param([int]$Port = 8890)
$url = "http://127.0.0.1:$Port/"
for ($i=0; $i -lt 60; $i++) {
    try {
        $r = Invoke-WebRequest -Uri ($url + '__tlf_health__') -UseBasicParsing -TimeoutSec 1
        if ($r.StatusCode -eq 200 -and $r.Content -eq 'TLF GUI') { Start-Process $url; exit 0 }
    } catch {}
    Start-Sleep -Milliseconds 200
}
exit 1
