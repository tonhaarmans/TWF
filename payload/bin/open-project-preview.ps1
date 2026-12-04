param(
    [Parameter(Mandatory=$true)][string]$ProjectId,
    [Parameter(Mandatory=$true)][int]$Port,
    [Parameter(Mandatory=$true)][string]$EngineRoot
)
$ErrorActionPreference='SilentlyContinue'
$url='http://127.0.0.1:'+ $Port + '/'

# Wait for a real HTTP response, not merely an open TCP port. Any HTTP status
# proves the PHP/router stack is answering; a connection failure does not.
for($i=0;$i -lt 80;$i++){
    try {
        $request=[System.Net.HttpWebRequest]::Create($url)
        $request.Method='GET'
        $request.Timeout=500
        $request.AllowAutoRedirect=$false
        try {
            $response=$request.GetResponse()
            if($response){$response.Close();Start-Sleep -Milliseconds 150;Start-Process $url;exit 0}
        } catch [System.Net.WebException] {
            if($_.Exception.Response){
                $_.Exception.Response.Close()
                Start-Sleep -Milliseconds 150
                Start-Process $url
                exit 0
            }
        }
    } catch {}
    Start-Sleep -Milliseconds 250
}
exit 3
