# The exam portal as one container: works on any server with Docker, and on
# Render, Railway, Fly.io, Koyeb and Google Cloud Run. See DEPLOY.md.
FROM python:3.13-slim

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    PIP_NO_CACHE_DIR=1 \
    PIP_DISABLE_PIP_VERSION_CHECK=1

WORKDIR /app
COPY exam_portal/requirements.txt /app/requirements.txt
RUN pip install -r requirements.txt

COPY exam_portal/ /app/
# Gather CSS, JavaScript and images into /app/staticfiles (served by WhiteNoise).
RUN DJANGO_SECRET_KEY=collectstatic-only DEBUG=0 python manage.py collectstatic --noinput \
 && useradd --create-home --uid 1000 portal \
 && mkdir -p /app/media /app/data \
 && chown -R portal /app/media /app/data

USER portal
# DEBUG is off in the container. Without DATABASE_URL the site uses SQLite in
# /app/data (mount a volume there to keep it); uploads go to /app/media.
ENV DEBUG=0 \
    PORT=8000 \
    DJANGO_SQLITE_PATH=/app/data/db.sqlite3 \
    DJANGO_MEDIA_ROOT=/app/media
EXPOSE 8000
VOLUME ["/app/data", "/app/media"]
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s \
  CMD python -c "import os, urllib.request; urllib.request.urlopen('http://127.0.0.1:%s/healthz/' % os.environ.get('PORT', '8000'), timeout=4)"
CMD ["sh", "/app/start.sh"]
