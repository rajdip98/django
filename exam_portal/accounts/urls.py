from allauth.account import views as allauth_views
from django.urls import include, path

from . import views

# Short names used across the site, served by django-allauth's views. The rest
# of allauth (Google sign-in, two-factor, sessions, email, password reset) is
# included below under the same /accounts/ prefix.
urlpatterns = [
    path("register/", allauth_views.signup, name="register"),
    path("login/", allauth_views.login, name="login"),
    path("logout/", allauth_views.logout, name="logout"),
    path("profile/", views.profile, name="profile"),
    path("security/", views.security, name="security"),
    path("password/", allauth_views.password_change, name="password_change"),
    path("", include("allauth.urls")),
]
