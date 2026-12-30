from django.urls import path

from . import views

urlpatterns = [
    path("", views.wallet, name="wallet"),
    path("upi/<int:pk>/qr/", views.upi_qr, name="upi_qr"),
    path("payments/<int:pk>/screenshot/", views.topup_screenshot, name="topup_screenshot"),
]
