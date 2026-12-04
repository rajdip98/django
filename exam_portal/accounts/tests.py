from django.contrib.auth.models import User
from django.test import TestCase
from django.urls import reverse


class RegistrationTests(TestCase):
    def _post(self, **overrides):
        data = {
            "username": "rahul",
            "first_name": "Rahul",
            "last_name": "Das",
            "email": "rahul@example.com",
            "password1": "S3cure-pass-123",
            "password2": "S3cure-pass-123",
        }
        data.update(overrides)
        return self.client.post(reverse("register"), data)

    def test_register_creates_user_and_logs_in(self):
        response = self._post()
        self.assertRedirects(response, reverse("dashboard"))
        user = User.objects.get(username="rahul")
        self.assertEqual(user.email, "rahul@example.com")
        self.assertEqual(int(self.client.session["_auth_user_id"]), user.pk)

    def test_duplicate_email_rejected(self):
        User.objects.create_user("other", "Rahul@Example.com", "x")
        response = self._post()
        self.assertEqual(response.status_code, 200)
        self.assertContains(response, "already exists")
        self.assertFalse(User.objects.filter(username="rahul").exists())

    def test_login_and_logout(self):
        User.objects.create_user("priya", "p@example.com", "S3cure-pass-123")
        response = self.client.post(reverse("login"), {"username": "priya", "password": "S3cure-pass-123"})
        self.assertRedirects(response, reverse("dashboard"))
        response = self.client.post(reverse("logout"))
        self.assertRedirects(response, reverse("home"))

    def test_dashboard_requires_login(self):
        response = self.client.get(reverse("dashboard"))
        self.assertRedirects(response, f"{reverse('login')}?next={reverse('dashboard')}")
