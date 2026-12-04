@echo off
if not exist "%LOCALAPPDATA%\TransLucid Web Factory\TWF.exe" (
 echo TWF is not installed. Run Install-TWF.cmd first.
 pause
 exit /b 1
)
start "" /D "%LOCALAPPDATA%\TransLucid Web Factory" "%LOCALAPPDATA%\TransLucid Web Factory\TWF.exe"
