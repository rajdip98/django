from django import forms
from django.contrib.auth.models import User

from .models import CLASS_LEVELS, Profile


class BootstrapMixin:
    def _style_fields(self):
        for field in self.fields.values():
            css = "form-select" if isinstance(field.widget, forms.Select) else "form-control"
            field.widget.attrs.setdefault("class", css)


class SignupDetailsForm(forms.Form):
    """
    Extra fields on the sign-up form (django-allauth adds email, username and
    password). Also used when someone signs up with Google and allauth needs
    to ask for details.
    """

    first_name = forms.CharField(max_length=150, label="First name")
    last_name = forms.CharField(max_length=150, label="Last name")
    learner_type = forms.ChoiceField(
        label="I am a", choices=Profile.LearnerType.choices, initial=Profile.LearnerType.SCHOOL,
    )
    board = forms.ModelChoiceField(
        label="Board (school students, optional)", required=False, queryset=None, empty_label="—",
    )
    class_level = forms.TypedChoiceField(
        label="Class (optional)", required=False, coerce=int, empty_value=None,
        choices=[("", "—")] + CLASS_LEVELS,
    )
    institution = forms.CharField(
        label="School / college / organisation (optional)", max_length=200, required=False,
    )
    state = forms.ChoiceField(
        label="State / UT (optional)", required=False,
        choices=[("", "Select…")] + Profile._meta.get_field("state").choices,
    )
    guardian_email = forms.EmailField(
        label="Parent / guardian email (optional)", required=False,
        help_text="We email your marksheets to this address too.",
    )

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        from exams.models import Board

        self.fields["board"].queryset = Board.objects.all()

    def signup(self, request, user):
        user.first_name = self.cleaned_data["first_name"]
        user.last_name = self.cleaned_data["last_name"]
        user.save(update_fields=["first_name", "last_name"])
        profile, _ = Profile.objects.get_or_create(user=user)
        profile.learner_type = self.cleaned_data["learner_type"]
        profile.board = self.cleaned_data["board"]
        profile.class_level = self.cleaned_data["class_level"]
        profile.institution = self.cleaned_data["institution"]
        profile.state = self.cleaned_data["state"]
        profile.guardian_email = (self.cleaned_data.get("guardian_email") or "").lower()
        profile.save()


class UserDetailsForm(BootstrapMixin, forms.ModelForm):
    """Name only: email addresses are managed on the allauth email page (with verification)."""

    class Meta:
        model = User
        fields = ("first_name", "last_name")

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        for name in self.fields:
            self.fields[name].required = True
        self._style_fields()


class ProfileForm(BootstrapMixin, forms.ModelForm):
    class Meta:
        model = Profile
        fields = ("learner_type", "board", "class_level", "preferred_language", "institution", "state",
                  "guardian_email")

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self._style_fields()
