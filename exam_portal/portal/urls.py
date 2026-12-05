from django.urls import path

from . import views

urlpatterns = [
    path("healthz/", views.healthz, name="healthz"),
    path("notifications/", views.notifications, name="notifications"),
    path("notifications/<int:pk>/open/", views.open_notification, name="open_notification"),
    path("about/", views.info_page, {"page": "about"}, name="about"),
    path("contact/", views.info_page, {"page": "contact"}, name="contact"),
    path("faq/", views.info_page, {"page": "faq"}, name="faq"),
    path("privacy/", views.info_page, {"page": "privacy"}, name="privacy"),
    path("terms/", views.info_page, {"page": "terms"}, name="terms"),
    path("refund-policy/", views.info_page, {"page": "refund_policy"}, name="refund_policy"),
]
