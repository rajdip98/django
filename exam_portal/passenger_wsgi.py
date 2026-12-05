"""
Entry point for shared hosting with cPanel's "Setup Python App" (Hostinger,
GoDaddy, Namecheap, A2 Hosting and others that use Phusion Passenger).

In cPanel set "Application root" to this folder (the one with manage.py),
"Application startup file" to passenger_wsgi.py and "Application Entry
point" to application. Put the settings in a .env file in this folder (copy
.env.example). Full steps: DEPLOY.md, "Shared hosting with cPanel".
"""
import os
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
os.environ.setdefault("DJANGO_SETTINGS_MODULE", "exam_portal.settings")

from django.core.wsgi import get_wsgi_application  # noqa: E402

application = get_wsgi_application()
