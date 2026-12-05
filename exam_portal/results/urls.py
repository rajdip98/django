from django.urls import path

from . import views

urlpatterns = [
    path("", views.my_results, name="my_results"),
    path("<int:attempt_id>/", views.result_detail, name="result_detail"),
    path("<int:attempt_id>/certificate/", views.certificate, name="certificate"),
    path("marksheets/", views.my_marksheets, name="my_marksheets"),
    path("marksheets/<int:pk>/", views.marksheet_detail, name="marksheet_detail"),
    path("marksheets/<int:pk>/refresh/", views.marksheet_refresh, name="marksheet_refresh"),
    path("marksheets/<int:pk>/email/", views.marksheet_email, name="marksheet_email"),
    path("marksheets/verify/<str:code>/", views.marksheet_verify, name="marksheet_verify"),
    path("leaderboard/", views.leaderboard_index, name="leaderboard_index"),
    path("leaderboard/<int:exam_id>/", views.leaderboard, name="leaderboard"),
]
