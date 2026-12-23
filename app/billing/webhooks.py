"""
Tells other apps what happened. Messages are saved in the same transaction as
the bill, then sent in the background and tried again if the other app is down.
"""
import hashlib
import hmac
import json
import logging
import threading
import time
import urllib.error
import urllib.request
from datetime import timedelta

from django.db import connection, transaction
from django.utils import timezone

from .models import Webhook, WebhookDelivery
from .serializers import as_json

logger = logging.getLogger(__name__)
RETRY_MINUTES = [1, 5, 30, 120, 720]


def emit(event, record):
    hooks = [hook for hook in Webhook.objects.filter(active=True) if event in hook.events]
    if not hooks:
        return
    body = json.dumps({'event': event, 'created_at': timezone.now().isoformat(),
                       'data': as_json(record)})
    for hook in hooks:
        WebhookDelivery.objects.create(webhook=hook, event=event, body=body)
    transaction.on_commit(send_soon)


def send_test(hook):
    WebhookDelivery.objects.create(webhook=hook, event='test', body=json.dumps(
        {'event': 'test', 'created_at': timezone.now().isoformat(), 'data': {}}))
    transaction.on_commit(send_soon)


def send_soon():
    threading.Thread(target=_send_in_background, daemon=True).start()


def _send_in_background():
    try:
        send_due()
    except Exception:
        logger.exception('Sending webhooks failed; they will be tried again.')
    finally:
        connection.close()


def send_forever(seconds=30):
    while True:
        _send_in_background()
        time.sleep(seconds)


def signature(secret, timestamp, body):
    return hmac.new(secret.encode(), f'{timestamp}.{body}'.encode(), hashlib.sha256).hexdigest()


class _NoRedirects(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def _post(delivery):
    timestamp = int(time.time())
    request = urllib.request.Request(delivery.webhook.url, delivery.body.encode(), {
        'Content-Type': 'application/json', 'User-Agent': 'Billing-Webhook/1',
        'X-Billing-Event': delivery.event, 'X-Billing-Delivery': str(delivery.pk),
        'X-Billing-Timestamp': str(timestamp),
        'X-Billing-Signature': signature(delivery.webhook.secret, timestamp, delivery.body)})
    try:
        with urllib.request.build_opener(_NoRedirects).open(request, timeout=10) as response:
            return True, f'Answered {response.status}'
    except urllib.error.HTTPError as error:
        return False, f'Answered {error.code}'
    except (OSError, ValueError) as error:
        return False, f'Could not connect: {error}'


def send_due():
    due = WebhookDelivery.objects.filter(
        delivered=False, next_try__lte=timezone.now(), webhook__active=True)
    for delivery in due.select_related('webhook').order_by('pk')[:100]:
        # Claim it, so two workers never send the same message at once.
        attempts = delivery.attempts + 1
        claimed = WebhookDelivery.objects.filter(
            pk=delivery.pk, attempts=delivery.attempts, delivered=False,
        ).update(attempts=attempts, next_try=timezone.now() + timedelta(minutes=2))
        if not claimed:
            continue
        delivered, result = _post(delivery)
        wait = RETRY_MINUTES[attempts - 1] if attempts <= len(RETRY_MINUTES) else None
        WebhookDelivery.objects.filter(pk=delivery.pk).update(
            delivered=delivered, result=result[:200],
            next_try=None if delivered or wait is None else timezone.now() + timedelta(minutes=wait))
