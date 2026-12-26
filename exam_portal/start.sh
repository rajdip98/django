#!/bin/sh
# Starts the site in production: used by the Docker image, render.yaml, the
# Procfile (Railway, Heroku, Koyeb) and plain Linux servers.
# It updates the database tables, creates the admin the first time and starts
# gunicorn on $PORT (default 8000). Settings come from environment variables
# or from a .env file next to manage.py (see .env.example).
set -e
cd "$(dirname "$0")"

if [ ! -d staticfiles ]; then
  python manage.py collectstatic --noinput
fi

python manage.py migrate --noinput

# Admin account the first time (a password changed later in the admin panel is
# kept) and, with SEED_DEMO=1, sample exams on an empty site.
python manage.py prepare_site

exec gunicorn exam_portal.wsgi:application \
  --bind "0.0.0.0:${PORT:-8000}" \
  --workers "${WEB_CONCURRENCY:-3}" \
  --timeout "${GUNICORN_TIMEOUT:-120}" \
  --forwarded-allow-ips "*" \
  --access-logfile -
