from django.contrib import admin
from django.urls import include, path

admin.site.site_header = "Exam Portal Admin"
admin.site.site_title = "Exam Portal Admin"
admin.site.index_title = "Manage exams, questions and results"

urlpatterns = [
    path("admin/", admin.site.urls),
    path("accounts/", include("accounts.urls")),
    path("results/", include("results.urls")),
    path("", include("exams.urls")),
]
