from django.urls import path

from . import views

app_name = "control"

urlpatterns = [
    path("", views.index, name="index"),
    path("settings/", views.change_settings, name="settings"),
    path("chat/new/", views.new_conversation, name="new_conversation"),
    path("chat/<int:pk>/", views.conversation, name="conversation"),
    path("chat/<int:pk>/send/", views.send, name="send"),
    path("chat/<int:pk>/status/", views.status, name="status"),
    path("actions/<int:pk>/<str:decision>/", views.decide, name="decide"),
    path("schedules/<int:pk>/toggle/", views.toggle_schedule, name="toggle_schedule"),
]
