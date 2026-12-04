@echo off
setlocal
set "BWP_ROOT=C:\RP"
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%BWP_ROOT%\tools\RP Forms SMTP Settings.ps1" -BwpRoot "%BWP_ROOT%"
if errorlevel 1 pause

