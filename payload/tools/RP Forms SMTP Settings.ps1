param(
    [string]$BwpRoot = "C:\RP"
)

$ErrorActionPreference = "Stop"
Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing

function Find-Php {
    $candidates = @(
        (Join-Path $BwpRoot "php\php.exe"),
        (Join-Path $BwpRoot "runtime\php\php.exe"),
        "php.exe"
    )
    foreach ($c in $candidates) {
        try {
            if ($c -eq "php.exe") {
                $cmd = Get-Command php.exe -ErrorAction SilentlyContinue
                if ($cmd) { return $cmd.Source }
            } elseif (Test-Path $c) { return $c }
        } catch {}
    }
    throw "PHP executable not found. RP needs PHP for Forms SMTP."
}

$php = Find-Php
$helper = Join-Path $BwpRoot "app\forms\forms-smtp-settings.php"
if (-not (Test-Path $helper)) { throw "SMTP helper not found: $helper" }

$projectsRoot = Join-Path $BwpRoot "projects"
$projects = Get-ChildItem $projectsRoot -Directory -ErrorAction Stop |
    Where-Object { Test-Path (Join-Path $_.FullName "forms.php") } |
    Sort-Object Name

if (-not $projects) {
    [System.Windows.Forms.MessageBox]::Show("No RP projects with forms.php were found.", "Rhizome Publisher") | Out-Null
    exit
}

$form = New-Object System.Windows.Forms.Form
$form.Text = "Rhizome Publisher — Email notifications"
$form.Size = New-Object System.Drawing.Size(620, 610)
$form.StartPosition = "CenterScreen"
$form.FormBorderStyle = "FixedDialog"
$form.MaximizeBox = $false

$font = New-Object System.Drawing.Font("Segoe UI", 9)
$form.Font = $font

function Add-Label($text, $x, $y, $w=150) {
    $l = New-Object System.Windows.Forms.Label
    $l.Text = $text
    $l.Location = New-Object System.Drawing.Point($x,$y)
    $l.Size = New-Object System.Drawing.Size($w,24)
    $form.Controls.Add($l)
    return $l
}
function Add-Text($x,$y,$w=360) {
    $t = New-Object System.Windows.Forms.TextBox
    $t.Location = New-Object System.Drawing.Point($x,$y)
    $t.Size = New-Object System.Drawing.Size($w,24)
    $form.Controls.Add($t)
    return $t
}

Add-Label "Project" 20 25
$projectBox = New-Object System.Windows.Forms.ComboBox
$projectBox.Location = New-Object System.Drawing.Point(180,22)
$projectBox.Size = New-Object System.Drawing.Size(380,24)
$projectBox.DropDownStyle = "DropDownList"
foreach ($p in $projects) { [void]$projectBox.Items.Add($p.Name) }
$projectBox.SelectedIndex = 0
$form.Controls.Add($projectBox)

Add-Label "Transport" 20 65
$transportBox = New-Object System.Windows.Forms.ComboBox
$transportBox.Location = New-Object System.Drawing.Point(180,62)
$transportBox.Size = New-Object System.Drawing.Size(180,24)
$transportBox.DropDownStyle = "DropDownList"
[void]$transportBox.Items.AddRange(@("smtp","mail","none"))
$form.Controls.Add($transportBox)

Add-Label "SMTP host" 20 105
$hostBox = Add-Text 180 102
Add-Label "Port" 20 145
$portBox = Add-Text 180 142 90
Add-Label "Security" 300 145 80
$securityBox = New-Object System.Windows.Forms.ComboBox
$securityBox.Location = New-Object System.Drawing.Point(380,142)
$securityBox.Size = New-Object System.Drawing.Size(180,24)
$securityBox.DropDownStyle = "DropDownList"
[void]$securityBox.Items.AddRange(@("starttls","tls","ssl","none"))
$form.Controls.Add($securityBox)

Add-Label "Username" 20 185
$userBox = Add-Text 180 182
Add-Label "Password" 20 225
$passBox = Add-Text 180 222
$passBox.UseSystemPasswordChar = $true
$passHint = Add-Label "" 180 250 380

Add-Label "From address" 20 285
$fromBox = Add-Text 180 282
Add-Label "From name" 20 325
$fromNameBox = Add-Text 180 322
Add-Label "Notification recipient" 20 365
$recipientBox = Add-Text 180 362
Add-Label "Timeout (seconds)" 20 405
$timeoutBox = Add-Text 180 402 90

$status = Add-Label "" 20 455 540
$status.ForeColor = [System.Drawing.Color]::FromArgb(40,70,40)

$save = New-Object System.Windows.Forms.Button
$save.Text = "Save settings"
$save.Location = New-Object System.Drawing.Point(180,500)
$save.Size = New-Object System.Drawing.Size(120,32)
$form.Controls.Add($save)

$test = New-Object System.Windows.Forms.Button
$test.Text = "Send test email"
$test.Location = New-Object System.Drawing.Point(315,500)
$test.Size = New-Object System.Drawing.Size(140,32)
$form.Controls.Add($test)

$close = New-Object System.Windows.Forms.Button
$close.Text = "Close"
$close.Location = New-Object System.Drawing.Point(470,500)
$close.Size = New-Object System.Drawing.Size(90,32)
$form.Controls.Add($close)

function Project-Root {
    return Join-Path $projectsRoot ([string]$projectBox.SelectedItem)
}

function Invoke-Helper([string]$command, [string[]]$extra=@()) {
    $args = @($helper, $command, (Project-Root)) + $extra
    $output = & $php @args 2>&1
    if ($LASTEXITCODE -ne 0) { throw ($output -join "`r`n") }
    return ($output -join "`n")
}

function Load-Settings {
    try {
        $raw = Invoke-Helper "read"
        $cfg = $raw | ConvertFrom-Json
        $transportBox.SelectedItem = [string]$cfg.transport
        if ($transportBox.SelectedIndex -lt 0) { $transportBox.SelectedItem = "mail" }
        $hostBox.Text = [string]$cfg.host
        $portBox.Text = [string]$cfg.port
        $securityBox.SelectedItem = [string]$cfg.security
        if ($securityBox.SelectedIndex -lt 0) { $securityBox.SelectedItem = "starttls" }
        $userBox.Text = [string]$cfg.username
        $passBox.Text = ""
        $passHint.Text = $(if ($cfg.password_present) { "Password is already stored. Leave blank only if not changing settings." } else { "No password stored." })
        $fromBox.Text = [string]$cfg.from
        $fromNameBox.Text = [string]$cfg.from_name
        $recipientBox.Text = [string]$cfg.recipient
        $timeoutBox.Text = [string]$cfg.timeout
        $status.Text = "Loaded."
    } catch {
        $status.Text = "Could not load settings: $($_.Exception.Message)"
    }
}

$projectBox.add_SelectedIndexChanged({ Load-Settings })

$save.add_Click({
    try {
        if ($transportBox.SelectedItem -eq "smtp" -and [string]::IsNullOrWhiteSpace($passBox.Text)) {
            # Preserve existing password by reading existing config directly is deliberately avoided.
            # Ask only when SMTP is selected and no new password supplied.
            $raw = Invoke-Helper "read" | ConvertFrom-Json
            if ($raw.password_present) {
                [System.Windows.Forms.MessageBox]::Show(
                    "For safety, RP does not read the stored password back into the GUI.`r`n`r`nPlease enter the SMTP password again when saving SMTP settings.",
                    "Rhizome Publisher",
                    [System.Windows.Forms.MessageBoxButtons]::OK,
                    [System.Windows.Forms.MessageBoxIcon]::Information
                ) | Out-Null
                return
            }
        }

        $settings = [ordered]@{
            transport = [string]$transportBox.SelectedItem
            host = $hostBox.Text.Trim()
            port = [int]$portBox.Text
            security = [string]$securityBox.SelectedItem
            username = $userBox.Text.Trim()
            password = $passBox.Text
            from = $fromBox.Text.Trim()
            from_name = $fromNameBox.Text.Trim()
            recipient = $recipientBox.Text.Trim()
            timeout = [int]$timeoutBox.Text
        }

        $tmp = Join-Path $env:TEMP ("rp-smtp-" + [guid]::NewGuid().ToString("N") + ".json")
        try {
            $json = $settings | ConvertTo-Json
            $utf8NoBom = New-Object System.Text.UTF8Encoding($false)
            [System.IO.File]::WriteAllText($tmp, $json, $utf8NoBom)
            $null = Invoke-Helper "save" @($tmp)
            $passBox.Text = ""
            $passHint.Text = "Password stored in private project configuration."
            $status.Text = "Settings saved. A backup of forms.php was created."
        } finally {
            Remove-Item $tmp -Force -ErrorAction SilentlyContinue
        }
    } catch {
        [System.Windows.Forms.MessageBox]::Show($_.Exception.Message, "Could not save settings",
            [System.Windows.Forms.MessageBoxButtons]::OK,
            [System.Windows.Forms.MessageBoxIcon]::Error) | Out-Null
    }
})

$test.add_Click({
    try {
        if ([string]$transportBox.SelectedItem -ne "smtp") {
            throw "Select SMTP as transport before sending a test email."
        }

        $status.Text = "Testing with RP Forms mail engine..."
        $form.Refresh()

        $raw = Invoke-Helper "test"
        $r = $raw | ConvertFrom-Json

        if (-not $r.ok) {
            $d = $r.diagnostic
            $detail = ""
            if ($d.error) { $detail = [string]$d.error }
            elseif ($d.stage) { $detail = "Failed at: " + [string]$d.stage }
            throw $detail
        }

        $status.Text = "Test email sent to " + [string]$r.recipient
        [System.Windows.Forms.MessageBox]::Show(
            "RP Forms mail test succeeded.`r`n`r`nA test email was sent to:`r`n" + [string]$r.recipient +
            "`r`n`r`nThis uses the exact same mail engine as real form submissions.",
            "Rhizome Publisher",
            [System.Windows.Forms.MessageBoxButtons]::OK,
            [System.Windows.Forms.MessageBoxIcon]::Information
        ) | Out-Null
    } catch {
        $status.Text = "RP Forms mail test failed."
        [System.Windows.Forms.MessageBox]::Show(
            $_.Exception.Message,
            "RP Forms mail test failed",
            [System.Windows.Forms.MessageBoxButtons]::OK,
            [System.Windows.Forms.MessageBoxIcon]::Error
        ) | Out-Null
    }
})

$close.add_Click({ $form.Close() })
$form.add_Shown({ Load-Settings })
[void]$form.ShowDialog()

