from django.conf import settings
from django.db import models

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

    def __str__(self):
        return f"Profile of {self.user.username}"
