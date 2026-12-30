@echo off
rem Run the exam portal on your own Windows computer.
rem Needs Python 3.10 or newer from python.org (tick "Add python.exe to PATH").
rem Then open http://127.0.0.1:8000/ in your browser.
cd /d "%~dp0exam_portal"
if not exist .venv\Scripts\python.exe (
  py -3 -m venv .venv 2>nul || python -m venv .venv
)
if not exist .venv\Scripts\python.exe (
  echo Python was not found. Install it from https://www.python.org/downloads/ and try again.
  pause
  exit /b 1
)
.venv\Scripts\python -m pip install --upgrade pip
.venv\Scripts\python -m pip install -r requirements.txt || goto :error
.venv\Scripts\python manage.py migrate || goto :error
.venv\Scripts\python manage.py seed_demo
if not "%ADMIN_PASSWORD%"=="" .venv\Scripts\python manage.py ensure_admin --create-only
echo.
echo Exam portal: http://127.0.0.1:8000/    Admin: http://127.0.0.1:8000/admin/
echo No admin yet? Close this window and run: exam_portal\.venv\Scripts\python exam_portal\manage.py createsuperuser
echo.
.venv\Scripts\python manage.py runserver
goto :eof
:error
echo Something went wrong; see the messages above.
pause
