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
            "learner_type": "aspirant",
            "institution": "Presidency College",
            "state": "West Bengal",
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
        self.assertEqual(user.profile.learner_type, "aspirant")
        self.assertEqual(user.profile.institution, "Presidency College")
        self.assertEqual(user.profile.state, "West Bengal")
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


class ProfileTests(TestCase):
    def setUp(self):
        self.user = User.objects.create_user("meera", "m@example.com", "Old-pass-12345", first_name="Meera")
        self.client.force_login(self.user)

    def test_profile_created_automatically(self):
        self.assertEqual(self.user.profile.learner_type, "other")

    def test_update_profile(self):
        response = self.client.post(reverse("profile"), {
            "user-first_name": "Meera", "user-last_name": "Roy", "user-email": "meera@example.com",
            "profile-learner_type": "professional", "profile-institution": "Infosys", "profile-state": "Karnataka",
        })
        self.assertRedirects(response, reverse("profile"))
        self.user.refresh_from_db()
        self.assertEqual(self.user.last_name, "Roy")
        self.assertEqual(self.user.profile.learner_type, "professional")

    def test_cannot_take_another_users_email(self):
        User.objects.create_user("other", "taken@example.com", "x")
        response = self.client.post(reverse("profile"), {
            "user-first_name": "Meera", "user-last_name": "Roy", "user-email": "TAKEN@example.com",
            "profile-learner_type": "other",
        })
        self.assertContains(response, "already exists")

    def test_change_password(self):
        response = self.client.post(reverse("password_change"), {
            "old_password": "Old-pass-12345",
            "new_password1": "Brand-new-pass-678",
            "new_password2": "Brand-new-pass-678",
        })
        self.assertRedirects(response, reverse("profile"))
        self.user.refresh_from_db()
        self.assertTrue(self.user.check_password("Brand-new-pass-678"))
