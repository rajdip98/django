from django.conf import settings
from django.db import models

CLASS_LEVELS = [(n, f"Class {n}") for n in range(1, 13)]

INDIAN_STATES = [
    "Andaman and Nicobar Islands", "Andhra Pradesh", "Arunachal Pradesh", "Assam", "Bihar",
    "Chandigarh", "Chhattisgarh", "Dadra and Nagar Haveli and Daman and Diu", "Delhi", "Goa",
    "Gujarat", "Haryana", "Himachal Pradesh", "Jammu and Kashmir", "Jharkhand", "Karnataka",
    "Kerala", "Ladakh", "Lakshadweep", "Madhya Pradesh", "Maharashtra", "Manipur", "Meghalaya",
    "Mizoram", "Nagaland", "Odisha", "Puducherry", "Punjab", "Rajasthan", "Sikkim",
    "Tamil Nadu", "Telangana", "Tripura", "Uttar Pradesh", "Uttarakhand", "West Bengal",
]


class Profile(models.Model):
    class LearnerType(models.TextChoices):
        SCHOOL = "school", "School student"
        COLLEGE = "college", "College / university student"
        ASPIRANT = "aspirant", "Competitive exam aspirant"
        PROFESSIONAL = "professional", "Working professional"
        OTHER = "other", "Other / lifelong learner"

    user = models.OneToOneField(settings.AUTH_USER_MODEL, on_delete=models.CASCADE, related_name="profile")
    learner_type = models.CharField(
        "I am a", max_length=20, choices=LearnerType.choices, default=LearnerType.OTHER,
    )
    institution = models.CharField(
        "School / college / organisation", max_length=200, blank=True,
    )
    state = models.CharField(
        max_length=60, blank=True, choices=[(s, s) for s in INDIAN_STATES],
    )
    board = models.ForeignKey(
        "exams.Board", on_delete=models.SET_NULL, null=True, blank=True, related_name="+",
        help_text="School students: your board, e.g. CBSE or TBSE.",
    )
    class_level = models.PositiveSmallIntegerField(
        "Class", null=True, blank=True, choices=CLASS_LEVELS,
    )
    preferred_language = models.CharField(
        "Exam language", max_length=10, blank=True, choices=settings.EXAM_LANGUAGES,
        help_text="Exams start in this language when it is available. You can switch during the exam.",
    )
    guardian_email = models.EmailField(
        "Parent / guardian email (optional)", blank=True,
        help_text="Marksheets are emailed to this address too.",
    )
    google_admin_login_allowed = models.BooleanField(
        "May open the admin after a Google sign-in", default=False,
        help_text="Staff only, set by a super admin. When off, a staff member who signed in with Google "
                  "must enter their password again before the admin opens.",
    )

    def __str__(self):
        return f"Profile of {self.user.username}"


class LoginEvent(models.Model):
    """One sign-in or failed sign-in attempt, for the login history."""

    class Method(models.TextChoices):
        PASSWORD = "password", "Password"
        GOOGLE = "google", "Google"
        OTHER = "other", "Other"

    user = models.ForeignKey(
        settings.AUTH_USER_MODEL, on_delete=models.CASCADE, null=True, blank=True, related_name="login_events",
    )
    identifier = models.CharField(
        max_length=254, blank=True, help_text="What was typed into the login box (failed attempts).",
    )
    method = models.CharField(max_length=20, choices=Method.choices, default=Method.PASSWORD)
    success = models.BooleanField(default=True)
    ip_address = models.GenericIPAddressField(null=True, blank=True)
    user_agent = models.CharField(max_length=300, blank=True)
    created_at = models.DateTimeField(auto_now_add=True, db_index=True)

    class Meta:
        ordering = ["-created_at"]

    def __str__(self):
        who = self.user.username if self.user else self.identifier or "unknown"
        return f"{who} – {'signed in' if self.success else 'failed'} ({self.get_method_display()})"
