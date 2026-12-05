"""Small helpers shared by the admin pages."""
import csv

from django.contrib import admin
from django.http import HttpResponse
from django.utils import timezone


def _cell(value):
    if value is None:
        return ""
    if hasattr(value, "isoformat") and hasattr(value, "tzinfo"):
        value = timezone.localtime(value) if timezone.is_aware(value) else value
        return value.strftime("%Y-%m-%d %H:%M")
    text = str(value)
    # Stop spreadsheet apps from running text that looks like a formula.
    return "'" + text if text[:1] in ("=", "+", "-", "@", "\t", "\r") and not _is_number(text) else text


def _is_number(text):
    try:
        float(text)
        return True
    except ValueError:
        return False


def csv_export_action(filename, columns, description="Download selected as a spreadsheet (CSV)"):
    """
    An admin action that downloads the selected rows. ``columns`` is a list of
    (header, function(obj)) pairs, so only the fields listed are ever exported.
    """

    @admin.action(description=description, permissions=["view"])
    def export(modeladmin, request, queryset):
        response = HttpResponse(content_type="text/csv; charset=utf-8")
        stamp = timezone.localtime().strftime("%Y%m%d-%H%M")
        response["Content-Disposition"] = f'attachment; filename="{filename}-{stamp}.csv"'
        response.write("﻿")  # so Excel reads Bengali and Hindi correctly
        writer = csv.writer(response)
        writer.writerow([header for header, _ in columns])
        for obj in queryset.iterator(chunk_size=500) if not queryset._prefetch_related_lookups else queryset:
            writer.writerow([_cell(getter(obj)) for _, getter in columns])
        return response

    export.__name__ = f"export_{filename.replace('-', '_')}"
    return export
