"""Email through the server's sendmail program (EMAIL_USE_SENDMAIL=1).

Shared hosting with cPanel has a mail server for the domain but often no SMTP
password to hand; PHP's mail() uses sendmail, and so can the portal.
"""
import subprocess

from django.conf import settings
from django.core.mail.backends.base import BaseEmailBackend


class SendmailBackend(BaseEmailBackend):
    def send_messages(self, email_messages):
        sent = 0
        for message in email_messages:
            recipients = message.recipients()
            if not recipients:
                continue
            try:
                result = subprocess.run(
                    [getattr(settings, "SENDMAIL_PATH", "/usr/sbin/sendmail"), "-i", "--", *recipients],
                    input=message.message().as_bytes(), capture_output=True, timeout=60,
                )
                if result.returncode != 0:
                    raise OSError(f"sendmail exited with {result.returncode}: "
                                  f"{result.stderr.decode(errors='replace').strip()[:300]}")
            except Exception:
                if not self.fail_silently:
                    raise
                continue
            sent += 1
        return sent
