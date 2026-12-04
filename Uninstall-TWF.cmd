@echo off
setlocal
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0payload\bin\install-release.ps1" -InstallRoot "%LOCALAPPDATA%\TransLucid Web Factory" -PackageRoot "%~dp0." -Uninstall
set "rc=%ERRORLEVEL%"
echo Exit code: %rc%
pause
exit /b %rc%
