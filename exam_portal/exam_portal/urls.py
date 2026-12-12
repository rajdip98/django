from django.contrib import admin
from django.urls import include, path

from accounts.views import admin_login

admin.site.site_header = "Exam Portal Admin"
admin.site.site_title = "Exam Portal Admin"
admin.site.index_title = "Manage exams, questions and results"

urlpatterns = [
    path("admin/login/", admin_login, name="admin_login"),
    path("admin/", admin.site.urls),
    path("control/", include("control.urls")),
    path("wallet/", include("payments.urls")),
    path("", include("portal.urls")),
    path("accounts/", include("accounts.urls")),
    path("results/", include("results.urls")),
    path("", include("exams.urls")),
]
