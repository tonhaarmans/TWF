#define MyAppName "TransLucid Web Factory"
[Setup]
AppId={{8B96092B-6314-49DB-90EA-4082E805376F}
AppName={#MyAppName}
AppVersion=1.0.1
AppPublisher=Wide Open Windows
DefaultDirName={localappdata}\TransLucid Web Factory
DisableDirPage=yes
UsePreviousAppDir=no
DefaultGroupName=TransLucid Web Factory
DisableProgramGroupPage=yes
PrivilegesRequired=lowest
ArchitecturesAllowed=x64compatible
ArchitecturesInstallIn64BitMode=x64compatible
MinVersion=10.0
OutputDir=Output
OutputBaseFilename=TWF1.0.1-Setup
SetupIconFile=TWF.ico
UninstallDisplayIcon={app}\TWF.exe
Compression=lzma2
SolidCompression=yes
WizardStyle=modern
CloseApplications=no
RestartApplications=no
SetupLogging=yes
[Languages]
Name: "english"; MessagesFile: "compiler:Default.isl"
Name: "dutch"; MessagesFile: "compiler:Languages\Dutch.isl"
[CustomMessages]
english.DesktopTask=Create a desktop shortcut
dutch.DesktopTask=Een snelkoppeling op het bureaublad maken
english.InstallFailed=TWF installation failed. Close TWF and its preview processes and inspect the setup log in your temporary folder.
dutch.InstallFailed=De TWF-installatie is mislukt. Sluit TWF en de previewprocessen en controleer het installatielogboek in de tijdelijke map.
english.UninstallFailed=TWF removal failed. See the latest TWF-RC1-setup log in your temporary folder. Personal data will not be deleted by this wizard.
dutch.UninstallFailed=TWF kon niet worden verwijderd. Raadpleeg het nieuwste TWF-RC1-setup-logboek in de tijdelijke map. Deze wizard verwijdert geen persoonlijke gegevens.
english.Launch=Start TransLucid Web Factory
dutch.Launch=TransLucid Web Factory starten
english.ProgressTitle=Installing TransLucid Web Factory
dutch.ProgressTitle=TransLucid Web Factory installeren
english.ProgressDescription=Setup checks the package and protects existing user data.
dutch.ProgressDescription=Setup controleert het pakket en beschermt bestaande gebruikersgegevens.
english.ProgressExtract=Preparing installation files...
dutch.ProgressExtract=Installatiebestanden voorbereiden...
english.ProgressExpand=Extracting the installation package...
dutch.ProgressExpand=Installatiepakket uitpakken...
english.ProgressCheck=Checking package integrity and existing files...
dutch.ProgressCheck=Bestandsintegriteit en bestaande bestanden controleren...
english.ProgressPHP=Checking the PHP runtime and syntax...
dutch.ProgressPHP=PHP-runtime en syntax controleren...
english.ProgressTests=Functional checks and safe installation...
dutch.ProgressTests=Functionele controles en veilige installatie...
english.ProgressFinish=Installation verified. Finishing Windows integration...
dutch.ProgressFinish=Installatie geverifieerd. Windows-integratie afronden...
english.ProgressHint=Do not close Setup during these checks.
dutch.ProgressHint=Sluit Setup niet tijdens deze controles.
english.ProgressPassed=Latest completed check:
dutch.ProgressPassed=Laatst voltooide controle:
[Tasks]
Name: "desktopicon"; Description: "{cm:DesktopTask}"; Flags: unchecked
[Files]
Source: "..\TWF1.0.1.zip"; Flags: dontcopy
Source: "Setup-Bridge.ps1"; Flags: dontcopy
Source: "install-release.ps1"; DestDir: "{app}\installer-support"; Flags: ignoreversion
Source: "release-manifest.json"; DestDir: "{app}\installer-support"; Flags: ignoreversion
[Icons]
Name: "{group}\TransLucid Web Factory"; Filename: "{app}\TWF.exe"; WorkingDir: "{app}"
Name: "{group}\Uninstall TransLucid Web Factory"; Filename: "{uninstallexe}"
Name: "{autodesktop}\TransLucid Web Factory"; Filename: "{app}\TWF.exe"; WorkingDir: "{app}"; Tasks: desktopicon
[Run]
Filename: "{app}\TWF.exe"; WorkingDir: "{app}"; Description: "{cm:Launch}"; Flags: nowait postinstall skipifsilent
[Code]
var
  InstallProgress: TOutputMarqueeProgressWizardPage;

procedure InitializeWizard;
begin
  InstallProgress := CreateOutputMarqueeProgressPage(CustomMessage('ProgressTitle'), CustomMessage('ProgressDescription'));
end;

procedure InstallOutput(const S: String; const Error, FirstLine: Boolean);
begin
  Log(S);
  if Error then exit;
  if S = 'TWF_PROGRESS:EXPAND' then
    InstallProgress.SetText(CustomMessage('ProgressExpand'), CustomMessage('ProgressHint'))
  else if S = 'TWF_PROGRESS:CHECK' then
    InstallProgress.SetText(CustomMessage('ProgressCheck'), CustomMessage('ProgressHint'))
  else if Pos('No syntax errors detected', S) = 1 then
    InstallProgress.SetText(CustomMessage('ProgressPHP'), Copy(ExtractFileName(S), 1, 80))
  else if Pos('PASS', S) = 1 then
    InstallProgress.SetText(CustomMessage('ProgressTests'), CustomMessage('ProgressPassed') + ' ' + Copy(S, 1, 65))
  else if Pos('TWF 1.0.1 installed and verified.', S) = 1 then
    InstallProgress.SetText(CustomMessage('ProgressFinish'), '');
end;

function PSPath: String;
begin
  Result := ExpandConstant('{sys}\WindowsPowerShell\v1.0\powershell.exe');
end;
function PrepareToInstall(var NeedsRestart: Boolean): String;
var Code: Integer; Args: String;
begin
  Result := '';
  if CompareText(ExpandConstant('{app}'), ExpandConstant('{localappdata}\TransLucid Web Factory')) <> 0 then begin
    Result := CustomMessage('InstallFailed');
    exit;
  end;
  InstallProgress.SetText(CustomMessage('ProgressExtract'), CustomMessage('ProgressHint'));
  InstallProgress.Show;
  try
    InstallProgress.Animate;
    ExtractTemporaryFile('TWF1.0.1.zip');
    ExtractTemporaryFile('Setup-Bridge.ps1');
    Args := '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' + ExpandConstant('{tmp}\Setup-Bridge.ps1') + '" -InstallRoot "' + ExpandConstant('{app}') + '" -PackageZip "' + ExpandConstant('{tmp}\TWF1.0.1.zip') + '"';
    if not ExecAndLogOutput(PSPath, Args, '', SW_HIDE, ewWaitUntilTerminated, Code, @InstallOutput) then
      Result := CustomMessage('InstallFailed')
    else if Code <> 0 then
      Result := CustomMessage('InstallFailed');
  finally
    InstallProgress.Hide;
  end;
end;
procedure CurUninstallStepChanged(CurUninstallStep: TUninstallStep);
var Code: Integer; Args: String;
begin
  if CurUninstallStep = usUninstall then begin
    if not FileCopy(ExpandConstant('{app}\installer-support\install-release.ps1'), ExpandConstant('{tmp}\install-release.ps1'), True) then
      RaiseException(CustomMessage('UninstallFailed'));
    if not FileCopy(ExpandConstant('{app}\installer-support\release-manifest.json'), ExpandConstant('{tmp}\release-manifest.json'), True) then
      RaiseException(CustomMessage('UninstallFailed'));
    Args := '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' + ExpandConstant('{tmp}\install-release.ps1') + '" -InstallRoot "' + ExpandConstant('{app}') + '" -PackageRoot "' + ExpandConstant('{tmp}') + '" -Uninstall';
    if not Exec(PSPath, Args, '', SW_HIDE, ewWaitUntilTerminated, Code) then
      RaiseException(CustomMessage('UninstallFailed'))
    else if Code <> 0 then
      RaiseException(CustomMessage('UninstallFailed'));
  end;
end;
