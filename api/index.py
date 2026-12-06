"""
Vercel entry point for the exam portal in exam_portal/.

Vercel runs this file as a Python function and every request is sent here
(see vercel.json). Set these in Vercel > Project > Settings > Environment
Variables for a real site: DJANGO_SECRET_KEY, DATABASE_URL (PostgreSQL),
ADMIN_PASSWORD, and optionally ANTHROPIC_API_KEY. Without DATABASE_URL the
site runs as a demo whose data resets.
"""
import os
import sys
from pathlib import Path

PROJECT = Path(__file__).resolve().parent.parent / "exam_portal"
sys.path.insert(0, str(PROJECT))
os.environ.setdefault("DJANGO_SETTINGS_MODULE", "exam_portal.settings")

import django  # noqa: E402

django.setup()

from exam_portal.startup import prepare  # noqa: E402

prepare()

from django.core.wsgi import get_wsgi_application  # noqa: E402

app = application = get_wsgi_application()
