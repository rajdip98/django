from django.contrib.auth.views import LogoutView
from django.urls import path

from . import views

app_name = 'billing'

urlpatterns = [
    path('', views.home, name='home'),
    path('setup/', views.setup, name='setup'),
    path('login/', views.Login.as_view(), name='login'),
    path('logout/', LogoutView.as_view(), name='logout'),
    path('manifest.webmanifest', views.manifest, name='manifest'),
    path('sw.js', views.service_worker, name='service_worker'),

    path('bills/', views.bill_list, name='bill_list'),
    path('bills/new/', views.bill_new, name='bill_new'),
    path('bills/quote/', views.bill_quote, name='bill_quote'),
    path('bills/create/', views.bill_create, name='bill_create'),
    path('bills/<int:pk>/', views.bill_detail, name='bill_detail'),
    path('bills/<int:pk>/print/<str:paper>/', views.bill_print, name='bill_print'),
    path('bills/<int:pk>/pay/', views.bill_pay, name='bill_pay'),
    path('bills/<int:pk>/cancel/', views.bill_cancel, name='bill_cancel'),
    path('payments/<int:pk>/receipt/', views.payment_receipt, name='payment_receipt'),
    path('payments/<int:pk>/void/', views.payment_void, name='payment_void'),
    path('dues/', views.dues, name='dues'),

    path('customers/', views.customer_list, name='customer_list'),
    path('customers/new/', views.customer_edit, name='customer_new'),
    path('customers/quick/', views.customer_quick, name='customer_quick'),
    path('customers/<int:pk>/', views.customer_detail, name='customer_detail'),
    path('customers/<int:pk>/edit/', views.customer_edit, name='customer_edit'),

    path('items/', views.product_list, name='product_list'),
    path('items/new/', views.product_edit, name='product_new'),
    path('items/<int:pk>/', views.product_edit, name='product_edit'),
    path('items/<int:pk>/stock/', views.product_stock, name='product_stock'),

    path('reports/', views.reports, name='reports'),
    path('reports/export/', views.reports_export, name='reports_export'),
    path('settings/', views.business_settings, name='settings'),
    path('staff/', views.staff, name='staff'),
    path('staff/<int:pk>/toggle/', views.staff_toggle, name='staff_toggle'),
    path('staff/<int:pk>/password/', views.staff_password, name='staff_password'),
]
