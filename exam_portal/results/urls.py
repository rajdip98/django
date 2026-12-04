from django.urls import path

from . import views

urlpatterns = [
    path("", views.my_results, name="my_results"),
    path("<int:attempt_id>/", views.result_detail, name="result_detail"),
    path("<int:attempt_id>/certificate/", views.certificate, name="certificate"),
    path("leaderboard/", views.leaderboard_index, name="leaderboard_index"),
    path("leaderboard/<int:exam_id>/", views.leaderboard, name="leaderboard"),
]
