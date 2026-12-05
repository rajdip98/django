import time
from types import SimpleNamespace

from allauth.core.exceptions import ImmediateHttpResponse
from allauth.mfa.models import Authenticator
from django.contrib.auth.models import User
from django.contrib.messages.storage.fallback import FallbackStorage
from django.contrib.sessions.backends.db import SessionStore
from django.test import RequestFactory, TestCase, override_settings
from django.urls import reverse

from exams.models import Board
from portal.models import SiteSettings

from .adapters import SocialAccountAdapter
from .models import LoginEvent

GOOGLE_CONFIGURED = {
    "google": {
        "APPS": [{"client_id": "test-client-id", "secret": "test-secret"}],
        "SCOPE": ["profile", "email"],
        "OAUTH_PKCE_ENABLED": True,
    }
}


def set_auth_records(client, user, *methods):
    """Pretend the user signed in, in this session, with these allauth methods."""
    session = client.session
    session["account_authentication_methods_user"] = str(user.pk)
    session["account_authentication_methods"] = [{"method": m, "at": time.time()} for m in methods]
    session.save()


class RegistrationTests(TestCase):
    def _post(self, **overrides):
        data = {
            "username": "rahul",
            "first_name": "Rahul",
            "last_name": "Das",
            "email": "rahul@example.com",
            "learner_type": "school",
            "board": Board.objects.get(code="tbse").pk,
            "class_level": "10",
            "institution": "Umakanta Academy",
            "state": "Tripura",
            "password1": "S3cure-pass-123",
            "password2": "S3cure-pass-123",
        }
        data.update(overrides)
        return self.client.post(reverse("register"), data)

    def test_register_creates_user_and_logs_in(self):
        response = self._post()
        self.assertRedirects(response, reverse("dashboard"), fetch_redirect_response=False)
        user = User.objects.get(username="rahul")
        self.assertEqual(user.email, "rahul@example.com")
        self.assertEqual(user.first_name, "Rahul")
        self.assertEqual(user.profile.learner_type, "school")
        self.assertEqual(user.profile.board.code, "tbse")
        self.assertEqual(user.profile.class_level, 10)
        self.assertEqual(user.profile.state, "Tripura")
        self.assertEqual(int(self.client.session["_auth_user_id"]), user.pk)
        self.assertFalse(user.is_staff)

    def test_duplicate_email_rejected_whatever_the_capitals(self):
        User.objects.create_user("other", "Rahul@Example.com", "x")
        self.assertEqual(User.objects.get(username="other").email, "rahul@example.com")
        response = self._post(email="RAHUL@example.com")
        self.assertEqual(response.status_code, 200)
        self.assertContains(response, "already registered with this email")
        self.assertFalse(User.objects.filter(username="rahul").exists())

    def test_registration_can_be_closed(self):
        site = SiteSettings.get()
        site.registration_open = False
        site.save()
        response = self.client.get(reverse("register"))
        self.assertContains(response, "closed")
        self._post()
        self.assertFalse(User.objects.filter(username="rahul").exists())

    def test_login_with_username_or_email_and_logout(self):
        User.objects.create_user("priya", "p@example.com", "S3cure-pass-123")
        response = self.client.post(reverse("login"), {"login": "priya", "password": "S3cure-pass-123"})
        self.assertRedirects(response, reverse("dashboard"), fetch_redirect_response=False)
        response = self.client.post(reverse("logout"))
        self.assertRedirects(response, reverse("home"), fetch_redirect_response=False)
        response = self.client.post(reverse("login"), {"login": "P@example.com", "password": "S3cure-pass-123"})
        self.assertRedirects(response, reverse("dashboard"), fetch_redirect_response=False)

    def test_login_history_records_success_and_failure(self):
        user = User.objects.create_user("priya", "p@example.com", "S3cure-pass-123")
        self.client.post(reverse("login"), {"login": "priya", "password": "wrong-password"})
        self.client.post(reverse("login"), {"login": "priya", "password": "S3cure-pass-123"})
        failed, ok = LoginEvent.objects.order_by("created_at", "id")
        self.assertFalse(failed.success)
        self.assertEqual(failed.user, user)
        self.assertTrue(ok.success)
        self.assertEqual(ok.method, LoginEvent.Method.PASSWORD)
        page = self.client.get(reverse("security"))
        self.assertContains(page, "Failed")

    def test_dashboard_requires_login(self):
        response = self.client.get(reverse("dashboard"))
        self.assertRedirects(response, f"{reverse('login')}?next={reverse('dashboard')}",
                             fetch_redirect_response=False)

    def test_google_button_only_when_configured(self):
        self.assertNotContains(self.client.get(reverse("login")), "Continue with Google")
        with override_settings(SOCIALACCOUNT_PROVIDERS=GOOGLE_CONFIGURED):
            self.assertContains(self.client.get(reverse("login")), "Continue with Google")


class ProfileTests(TestCase):
    def setUp(self):
        self.user = User.objects.create_user("meera", "m@example.com", "Old-pass-12345", first_name="Meera")
        self.client.force_login(self.user)

    def test_profile_created_automatically(self):
        self.assertEqual(self.user.profile.learner_type, "other")

    def test_update_profile(self):
        response = self.client.post(reverse("profile"), {
            "user-first_name": "Meera", "user-last_name": "Roy",
            "profile-learner_type": "school", "profile-board": Board.objects.get(code="cbse").pk,
            "profile-class_level": "11", "profile-preferred_language": "bn",
            "profile-institution": "Holy Cross", "profile-state": "Tripura",
        })
        self.assertRedirects(response, reverse("profile"))
        self.user.refresh_from_db()
        self.assertEqual(self.user.last_name, "Roy")
        self.assertEqual(self.user.profile.board.code, "cbse")
        self.assertEqual(self.user.profile.class_level, 11)
        self.assertEqual(self.user.profile.preferred_language, "bn")

    def test_change_password(self):
        response = self.client.post(reverse("password_change"), {
            "oldpassword": "Old-pass-12345",
            "password1": "Brand-new-pass-678",
            "password2": "Brand-new-pass-678",
        })
        self.assertRedirects(response, reverse("profile"))
        self.user.refresh_from_db()
        self.assertTrue(self.user.check_password("Brand-new-pass-678"))

    def test_security_page(self):
        response = self.client.get(reverse("security"))
        self.assertContains(response, "Two-factor authentication")
        self.assertContains(response, "Login history")


class GoogleRulesTests(TestCase):
    def _request(self):
        request = RequestFactory().get("/")
        request.session = SessionStore()
        request._messages = FallbackStorage(request)
        return request

    def _sociallogin(self, verified, process="login"):
        return SimpleNamespace(email_addresses=[SimpleNamespace(email="g@example.com", verified=verified)],
                               state={"process": process})

    def test_unverified_google_email_is_refused(self):
        adapter = SocialAccountAdapter()
        with self.assertRaises(ImmediateHttpResponse) as caught:
            adapter.pre_social_login(self._request(), self._sociallogin(verified=False))
        self.assertEqual(caught.exception.response.url, reverse("login"))
        with self.assertRaises(ImmediateHttpResponse) as caught:
            adapter.pre_social_login(self._request(), self._sociallogin(verified=False, process="connect"))
        self.assertEqual(caught.exception.response.url, reverse("socialaccount_connections"))

    def test_verified_google_email_is_accepted(self):
        SocialAccountAdapter().pre_social_login(self._request(), self._sociallogin(verified=True))

    def test_no_automatic_merging_by_email_and_reauthentication_to_link(self):
        from django.conf import settings

        self.assertFalse(settings.SOCIALACCOUNT_EMAIL_AUTHENTICATION)
        self.assertFalse(settings.SOCIALACCOUNT_EMAIL_AUTHENTICATION_AUTO_CONNECT)
        self.assertTrue(settings.SOCIALACCOUNT_REAUTHENTICATION_REQUIRED)

    def test_connections_page_requires_login(self):
        response = self.client.get(reverse("socialaccount_connections"))
        self.assertEqual(response.status_code, 302)
        self.assertIn(reverse("login"), response["Location"])


class StaffSecurityTests(TestCase):
    def setUp(self):
        self.staff = User.objects.create_user("teacher", "t@example.com", "S3cure-pass-123", is_staff=True)

    def test_admin_login_url_sends_people_to_the_one_login_page(self):
        response = self.client.get(reverse("admin_login") + "?next=/admin/")
        self.assertRedirects(response, f"{reverse('login')}?next=/admin/", fetch_redirect_response=False)
        student = User.objects.create_user("stud", "s@example.com", "x")
        self.client.force_login(student)
        response = self.client.get(reverse("admin_login"))
        self.assertRedirects(response, reverse("dashboard"), fetch_redirect_response=False)

    def test_staff_2fa_can_be_made_compulsory(self):
        self.client.force_login(self.staff)
        set_auth_records(self.client, self.staff, "password")
        self.assertEqual(self.client.get(reverse("admin:index")).status_code, 200)
        site = SiteSettings.get()
        site.require_staff_2fa = True
        site.save()
        response = self.client.get(reverse("admin:index"))
        self.assertEqual(response.status_code, 302)
        self.assertTrue(response["Location"].startswith(reverse("mfa_activate_totp")))
        # Students are not affected.
        student = User.objects.create_user("stud", "s@example.com", "x")
        self.client.force_login(student)
        self.assertEqual(self.client.get(reverse("dashboard")).status_code, 200)
        # With an authenticator the admin opens again.
        Authenticator.objects.create(user=self.staff, type=Authenticator.Type.TOTP, data={"secret": "x"})
        self.client.force_login(self.staff)
        set_auth_records(self.client, self.staff, "password")
        self.assertEqual(self.client.get(reverse("admin:index")).status_code, 200)

    def test_google_sign_in_alone_does_not_open_the_admin(self):
        self.client.force_login(self.staff)
        set_auth_records(self.client, self.staff, "socialaccount")
        response = self.client.get(reverse("admin:index"))
        self.assertEqual(response.status_code, 302)
        self.assertTrue(response["Location"].startswith(reverse("account_reauthenticate")))
        # After typing the password again (a password record) it opens.
        set_auth_records(self.client, self.staff, "socialaccount", "password")
        self.assertEqual(self.client.get(reverse("admin:index")).status_code, 200)

    def test_super_admin_can_allow_google_admin_sign_in(self):
        self.staff.profile.google_admin_login_allowed = True
        self.staff.profile.save()
        self.client.force_login(self.staff)
        set_auth_records(self.client, self.staff, "socialaccount")
        self.assertEqual(self.client.get(reverse("admin:index")).status_code, 200)

    def test_only_superusers_can_grant_google_admin_sign_in(self):
        admin_user = User.objects.create_superuser("boss", "b@example.com", "x")
        self.staff.user_permissions.add(*__import__("django.contrib.auth.models", fromlist=["Permission"])
                                        .Permission.objects.filter(codename__in=["change_user", "view_user"]))
        self.client.force_login(self.staff)
        set_auth_records(self.client, self.staff, "password")
        page = self.client.get(reverse("admin:auth_user_change", args=[admin_user.pk]))
        self.assertEqual(page.status_code, 200)
        self.assertNotContains(page, 'name="profile-0-google_admin_login_allowed"')
        self.client.force_login(admin_user)
        set_auth_records(self.client, admin_user, "password")
        page = self.client.get(reverse("admin:auth_user_change", args=[self.staff.pk]))
        self.assertContains(page, 'name="profile-0-google_admin_login_allowed"')


class ClientIpTests(TestCase):
    def ip(self, forwarded=None, remote="10.0.0.1", proxy=True):
        from django.test import RequestFactory

        from .signals import client_ip

        meta = {"REMOTE_ADDR": remote}
        if forwarded is not None:
            meta["HTTP_X_FORWARDED_FOR"] = forwarded
        with self.settings(SECURE_PROXY_SSL_HEADER=("HTTP_X_FORWARDED_PROTO", "https") if proxy else None):
            return client_ip(RequestFactory().get("/", **meta))

    def test_proxy_added_address_is_used(self):
        # The visitor may send any X-Forwarded-For; the proxy appends the real address at the end.
        self.assertEqual(self.ip("1.2.3.4, 203.0.113.9"), "203.0.113.9")
        self.assertEqual(self.ip("203.0.113.9"), "203.0.113.9")

    def test_junk_never_reaches_the_database(self):
        self.assertEqual(self.ip("not-an-ip"), "10.0.0.1")
        self.assertIsNone(self.ip("junk", remote="also junk"))
        self.assertEqual(self.ip("2001:db8::1"), "2001:db8::1")

    def test_header_ignored_without_proxy(self):
        self.assertEqual(self.ip("1.2.3.4", proxy=False), "10.0.0.1")

    def test_login_with_forged_header_works(self):
        User.objects.create_user("ipuser", "ipuser@example.com", "Some-pass-123")
        with self.settings(SECURE_PROXY_SSL_HEADER=("HTTP_X_FORWARDED_PROTO", "https")):
            r = self.client.post("/accounts/login/", {"login": "ipuser", "password": "Some-pass-123"},
                                 HTTP_X_FORWARDED_FOR="<script>", HTTP_X_FORWARDED_PROTO="https")
        self.assertEqual(r.status_code, 302)
