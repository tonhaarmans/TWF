<?php
declare(strict_types=1);

function bwpWriteProjectLaunchers(string $engineRoot, string $projectId): void
{
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/', $projectId)) {
        throw new RuntimeException('Invalid project id for launcher generation.');
    }

    $commands = rtrim($engineRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'commands';
    if (!is_dir($commands) && !@mkdir($commands, 0775, true) && !is_dir($commands)) {
        throw new RuntimeException('Could not create commands directory.');
    }

    $safe = preg_replace('/[^A-Za-z0-9_-]+/', '-', $projectId) ?: $projectId;

    $updateTemplate = <<<'CMD'
@echo off
setlocal
set "ENGINE=%~dp0.."
cd /d "%ENGINE%"
title WOW BrainWebPublisher - Update __PROJECT__
set "PHP_EXE=%ENGINE%\runtime\php\php.exe"
if not exist "%PHP_EXE%" (
  powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%ENGINE%\bin\runtime.ps1"
  if errorlevel 1 (pause & exit /b 2)
)
echo.
"%PHP_EXE%" "%ENGINE%\bin\update-one-project.php" "__PROJECT__"
set "RESULT=%ERRORLEVEL%"
echo.
if not "%RESULT%"=="0" (
  echo Update failed. Preview will not be started.
  echo.
  pause
  exit /b %RESULT%
)
echo Starting project preview...
echo.
start "" "%ENGINE%\commands\Preview __SAFE__.cmd"
exit /b 0
CMD;

    $previewTemplate = <<<'CMD'
@echo off
setlocal
set "ENGINE=%~dp0.."
cd /d "%ENGINE%"
title WOW BrainWebPublisher - Preview __PROJECT__
set "PHP_EXE=%ENGINE%\runtime\php\php.exe"
if not exist "%PHP_EXE%" (
  powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%ENGINE%\bin\runtime.ps1"
  if errorlevel 1 (pause & exit /b 2)
)
set "PROJECT=__PROJECT__"
set "PORT=8787"
for /f "usebackq delims=" %%P in (`powershell.exe -NoProfile -Command "$p=Get-Content '%ENGINE%\projects\%PROJECT%\project.json' -Raw|ConvertFrom-Json; if($p.preview.port){$p.preview.port}else{8787}"`) do set "PORT=%%P"
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "$c=Get-NetTCPConnection -LocalAddress '127.0.0.1' -LocalPort %PORT% -State Listen -ErrorAction SilentlyContinue | Select-Object -First 1; if($c){exit 10}else{exit 0}"
if errorlevel 10 (
  echo.
  echo Port %PORT% is already in use.
  pause
  exit /b 10
)
set "BWP_PROJECT_ID=%PROJECT%"
set "BWP_PREVIEW_PORT=%PORT%"
set "WOW_PUBLISHER_PREVIEW=1"
if not exist "%ENGINE%\projects\%PROJECT%\storage\preview" mkdir "%ENGINE%\projects\%PROJECT%\storage\preview"
set "PREVIEW_LOG=%ENGINE%\projects\%PROJECT%\storage\preview\preview-server.log"
echo.
echo Previewing %PROJECT% at http://127.0.0.1:%PORT%/
echo.
start "" /b powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%ENGINE%\bin\open-project-preview.ps1" -ProjectId "%PROJECT%" -Port %PORT% -EngineRoot "%ENGINE%"
"%PHP_EXE%" -S 127.0.0.1:%PORT% -t "%ENGINE%\projects\%PROJECT%\dist\deploy\public" "%ENGINE%\bin\project-router.php" 1>>"%PREVIEW_LOG%" 2>>&1
echo.
echo Preview stopped.
pause
CMD;

    $publishTemplate = <<<'CMD'
@echo off
setlocal
set "ENGINE=%~dp0.."
cd /d "%ENGINE%"
title WOW BrainWebPublisher - Publish __PROJECT__
set "PHP_EXE=%ENGINE%\runtime\php\php.exe"
if not exist "%PHP_EXE%" (
  powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%ENGINE%\bin\runtime.ps1"
  if errorlevel 1 (pause & exit /b 2)
)
echo.
"%PHP_EXE%" "%ENGINE%\bin\publish-project.php" "__PROJECT__"
set "RESULT=%ERRORLEVEL%"
if not "%RESULT%"=="0" (echo.&pause&exit /b %RESULT%)

set "DEPLOY=%ENGINE%\projects\__PROJECT__\dist\deploy"
set "ZIP=%ENGINE%\projects\__PROJECT__\dist\__SAFE__-production.zip"
if exist "%ZIP%" del /q "%ZIP%"
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "Compress-Archive -Path '%DEPLOY%\*' -DestinationPath '%ZIP%' -CompressionLevel Optimal -Force"

echo.
echo Production ZIP:
echo   %ZIP%
echo.
pause
CMD;

    $update = str_replace(['__PROJECT__','__SAFE__'], [$projectId,$safe], $updateTemplate) . "\r\n";
    $preview = str_replace(['__PROJECT__','__SAFE__'], [$projectId,$safe], $previewTemplate) . "\r\n";
    $publish = str_replace(['__PROJECT__','__SAFE__'], [$projectId,$safe], $publishTemplate) . "\r\n";

    $updateFile = $commands . DIRECTORY_SEPARATOR . 'Update ' . $safe . '.cmd';
    $previewFile = $commands . DIRECTORY_SEPARATOR . 'Preview ' . $safe . '.cmd';
    $publishFile = $commands . DIRECTORY_SEPARATOR . 'Publish ' . $safe . '.cmd';

    if (@file_put_contents($updateFile, $update, LOCK_EX) === false) {
        throw new RuntimeException('Could not create: ' . $updateFile);
    }
    if (@file_put_contents($previewFile, $preview, LOCK_EX) === false) {
        throw new RuntimeException('Could not create: ' . $previewFile);
    }
    if (@file_put_contents($publishFile, $publish, LOCK_EX) === false) {
        throw new RuntimeException('Could not create: ' . $publishFile);
    }
}
