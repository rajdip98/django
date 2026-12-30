#!/bin/sh
# Run the exam portal on your own computer (macOS or Linux).
# Needs Python 3.10 or newer. Then open http://127.0.0.1:8000/
set -e
cd "$(dirname "$0")/exam_portal"
PY=python3
command -v $PY >/dev/null 2>&1 || PY=python
[ -d .venv ] || $PY -m venv .venv
. .venv/bin/activate
python -m pip install --upgrade pip >/dev/null
python -m pip install -r requirements.txt
python manage.py migrate
python manage.py seed_demo
if [ -n "$ADMIN_PASSWORD" ]; then python manage.py ensure_admin --create-only; fi
echo
echo "Exam portal: http://127.0.0.1:8000/   Admin: http://127.0.0.1:8000/admin/"
echo "No admin yet? Stop with Ctrl+C and run: exam_portal/.venv/bin/python exam_portal/manage.py createsuperuser"
echo
python manage.py runserver
