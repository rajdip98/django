@echo off
title Billing
cd /d "%~dp0app"
if not exist ".venv" goto setup
copy /b /y requirements.txt+requirements-local.txt ".venv\wanted.txt" >nul
fc /b ".venv\wanted.txt" ".venv\ready.txt" >nul 2>&1
if not errorlevel 1 goto run

:setup

echo Setting up. This needs the internet and takes a few minutes.
py -3.13 --version >nul 2>&1
if errorlevel 1 (
  echo.
  echo Python 3.13 is not installed. Get it from https://www.python.org/downloads/
  echo Then open Start Billing again.
  pause
  exit /b 1
)
py -3.13 -m venv .venv
if errorlevel 1 goto failed
".venv\Scripts\python.exe" -m pip install -q -r requirements-local.txt
if errorlevel 1 goto failed
copy /b /y requirements.txt+requirements-local.txt ".venv\ready.txt" >nul

:run
".venv\Scripts\python.exe" run_local.py %*
if errorlevel 1 goto failed
exit /b 0

:failed
echo.
echo Billing could not start. The message above says why.
pause
exit /b 1
