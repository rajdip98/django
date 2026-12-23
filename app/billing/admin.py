"""
The Django admin at /admin/, for looking things up and simple corrections. Bills,
payments and stock are read-only: changing them here would skip tax and stock rules.
"""
from django.contrib import admin

from . import models

admin.site.site_header = admin.site.site_title = 'Billing records'
admin.site.index_title = 'All records'


class Editable(admin.ModelAdmin):
    def has_delete_permission(self, request, obj=None):
        return False


class ReadOnly(Editable):
    def has_add_permission(self, request):
        return False

    def has_change_permission(self, request, obj=None):
        return False


def lines(model):
    return type('Lines', (admin.TabularInline,), {
        'model': model, 'extra': 0, 'can_delete': False,
        'has_add_permission': lambda self, request, obj=None: False,
        'has_change_permission': lambda self, request, obj=None: False})


@admin.register(models.Customer)
class CustomerAdmin(Editable):
    list_display = ['name', 'phone', 'group', 'gstin', 'credit_limit']
    search_fields = ['name', 'phone', 'gstin']


@admin.register(models.Supplier)
class SupplierAdmin(Editable):
    list_display = ['name', 'phone', 'gstin']
    search_fields = ['name', 'phone', 'gstin']


@admin.register(models.Product)
class ProductAdmin(Editable):
    list_display = ['name', 'code', 'category', 'price', 'gst_rate', 'stock', 'active']
    list_filter = ['active', 'category', 'gst_rate']
    search_fields = ['name', 'code', 'hsn']


@admin.register(models.Invoice)
class InvoiceAdmin(ReadOnly):
    list_display = ['number', 'date', 'customer_name', 'total', 'amount_paid', 'cancelled', 'source']
    list_filter = ['cancelled', 'date', 'source']
    search_fields = ['number', 'customer_name', 'external_id']
    inlines = [lines(models.InvoiceLine), lines(models.Payment)]


@admin.register(models.Purchase)
class PurchaseAdmin(ReadOnly):
    list_display = ['id', 'date', 'supplier', 'total', 'amount_paid', 'cancelled']
    inlines = [lines(models.PurchaseLine)]


@admin.register(models.Payment)
class PaymentAdmin(ReadOnly):
    list_display = ['id', 'date', 'invoice', 'amount', 'method', 'voided', 'received_by']
    list_filter = ['method', 'voided', 'date']


@admin.register(models.Estimate)
class EstimateAdmin(ReadOnly):
    list_display = ['number', 'date', 'customer_name', 'total', 'status']


@admin.register(models.StockMovement)
class StockAdmin(ReadOnly):
    list_display = ['created_at', 'product', 'change', 'note', 'created_by']
    search_fields = ['product__name', 'note']


@admin.register(models.Expense)
class ExpenseAdmin(ReadOnly):
    list_display = ['date', 'kind', 'description', 'amount']


@admin.register(models.Activity)
class ActivityAdmin(ReadOnly):
    list_display = ['at', 'user', 'text']
    search_fields = ['text']


admin.site.register(models.Category, Editable)
