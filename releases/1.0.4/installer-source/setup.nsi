Unicode true
!include MUI2.nsh
!include x64.nsh
!include WinVer.nsh
!define KEY "Software\Microsoft\Windows\CurrentVersion\Uninstall\TransLucidWebFactory"
!define OLD "Software\Microsoft\Windows\CurrentVersion\Uninstall\{8B96092B-6314-49DB-90EA-4082E805376F}_is1"
Name "TransLucid Web Factory 1.0.4"
OutFile "TWF1.0.4-Setup.exe"
RequestExecutionLevel user
SetCompress off
VIProductVersion "1.0.4.39"
VIAddVersionKey "ProductName" "TransLucid Web Factory"
VIAddVersionKey "FileDescription" "TransLucid Web Factory Setup"
VIAddVersionKey "FileVersion" "1.0.4"
VIAddVersionKey "LegalCopyright" "Wide Open Windows"
!define MUI_ICON "TWF.ico"
!define MUI_ABORTWARNING
!define MUI_WELCOMEPAGE_TEXT "Wacht tot alle builds en uploads klaar zijn en sluit TransLucid Web Factory voordat je verdergaat.$\r$\n$\r$\nDe installatie controleert de bestanden en de PHP-runtime. Deze controles kunnen enkele minuten duren."
!insertmacro MUI_PAGE_WELCOME
!insertmacro MUI_PAGE_INSTFILES
!define MUI_FINISHPAGE_RUN "$INSTDIR\TWF.exe"
!insertmacro MUI_PAGE_FINISH
!insertmacro MUI_UNPAGE_CONFIRM
!insertmacro MUI_UNPAGE_INSTFILES
!insertmacro MUI_LANGUAGE "Dutch"
Function .onInit
 ${IfNot} ${RunningX64}
 ${OrIfNot} ${AtLeastWin10}
 MessageBox MB_OK "Windows 10 of hoger (64-bit) vereist."
 Abort
 ${EndIf}
 SetRegView 64
 StrCpy $INSTDIR "$LOCALAPPDATA\TransLucid Web Factory"
FunctionEnd
Section
 InitPluginsDir
 SetOutPath "$PLUGINSDIR"
 File "TWF1.0.4.zip"
 File "Setup-Bridge.ps1"
 DetailPrint "Bestanden uitpakken en controleren. Wacht tot de installatie klaar is."
 nsExec::ExecToLog '"$WINDIR\Sysnative\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "$PLUGINSDIR\Setup-Bridge.ps1" -InstallRoot "$INSTDIR" -PackageZip "$PLUGINSDIR\TWF1.0.4.zip"'
 Pop $0
 ${If} $0 != 0
 MessageBox MB_ICONSTOP "Installatie gestopt ($0). Open Details voor de foutmelding en de locatie van het logbestand."
 Abort
 ${EndIf}
 SetOutPath "$INSTDIR"
 ReadRegStr $1 HKCU "${OLD}" "UninstallString"
 ${If} $1 != ""
 WriteRegStr HKCU "${OLD}" "DisplayVersion" "1.0.4"
 WriteRegStr HKCU "${OLD}" "DisplayName" "TransLucid Web Factory 1.0.4"
 ${Else}
 WriteUninstaller "$INSTDIR\Uninstall-TWF.exe"
 WriteRegStr HKCU "${KEY}" "DisplayName" "TransLucid Web Factory 1.0.4"
 WriteRegStr HKCU "${KEY}" "DisplayVersion" "1.0.4"
 WriteRegStr HKCU "${KEY}" "DisplayIcon" "$INSTDIR\TWF.exe"
 WriteRegStr HKCU "${KEY}" "UninstallString" '"$INSTDIR\Uninstall-TWF.exe"'
 ${EndIf}
 CreateDirectory "$SMPROGRAMS\TransLucid Web Factory"
 CreateShortcut "$SMPROGRAMS\TransLucid Web Factory\TransLucid Web Factory.lnk" "$INSTDIR\TWF.exe"
SectionEnd
Section "Uninstall"
 SetRegView 64
 StrCpy $INSTDIR "$LOCALAPPDATA\TransLucid Web Factory"
 InitPluginsDir
 SetOutPath "$PLUGINSDIR"
 File "install-release.ps1"
 File "release-manifest.json"
 nsExec::ExecToLog '"$WINDIR\Sysnative\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "$PLUGINSDIR\install-release.ps1" -InstallRoot "$INSTDIR" -PackageRoot "$PLUGINSDIR" -Uninstall'
 Pop $0
 ${If} $0 != 0
 Abort
 ${EndIf}
 Delete "$SMPROGRAMS\TransLucid Web Factory\TransLucid Web Factory.lnk"
 RMDir "$SMPROGRAMS\TransLucid Web Factory"
 DeleteRegKey HKCU "${KEY}"
 Delete "$INSTDIR\Uninstall-TWF.exe"
SectionEnd
