@echo off
setlocal
title Rhizome Publisher - Spreadsheet Import
if "%~1"=="" (
 echo Missing project ID.
 pause
 exit /b 2
)
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0import-spreadsheet.ps1" -ProjectId "%~1" -SourceFile "%~2"
set "RC=%ERRORLEVEL%"
echo.
if not "%RC%"=="0" echo FAILED with exit code %RC%.
echo Press any key to close this window...
pause >nul
exit /b %RC%
