from django import forms
from django.conf import settings
from django.contrib import admin, messages
from django.core.exceptions import PermissionDenied
from django.shortcuts import redirect
from django.template.response import TemplateResponse
from django.urls import path, reverse
from django.utils.html import format_html, format_html_join

from accounts.models import CLASS_LEVELS
from portal.admin_tools import csv_export_action

from portal.models import SiteSettings

from . import mailing
from . import marksheet as ms
from .models import Answer, Attempt, Marksheet

ATTEMPT_COLUMNS = [
    ("Student", lambda a: a.student.username), ("Name", lambda a: a.student.get_full_name()),
    ("Email", lambda a: a.student.email), ("Exam", lambda a: a.exam.title), ("Status", lambda a: a.get_status_display()),
    ("Score", lambda a: a.score), ("Out of", lambda a: a.total_marks), ("Percent", lambda a: a.percentage),
    ("Passed", lambda a: "yes" if a.passed else "no"), ("Correct", lambda a: a.correct_count),
    ("Wrong", lambda a: a.wrong_count), ("Unanswered", lambda a: a.unanswered_count),
    ("Language", lambda a: a.language), ("Started", lambda a: a.started_at), ("Submitted", lambda a: a.submitted_at),
]


class AnswerInline(admin.TabularInline):
    model = Answer
    extra = 0
    can_delete = False
    readonly_fields = ("question", "selected_choice", "is_correct", "marks_awarded")

    def has_add_permission(self, request, obj=None):
        return False


@admin.register(Attempt)
class AttemptAdmin(admin.ModelAdmin):
    list_display = ("student", "exam", "status", "score", "total_marks", "percentage",
                    "started_at", "submitted_at")
    list_filter = ("status", "exam__board", "exam__class_level", "exam__subject", "exam", "submitted_at")
    date_hierarchy = "started_at"
    list_select_related = ("student", "exam")
    actions = [csv_export_action("results", ATTEMPT_COLUMNS, "Download selected results as a spreadsheet (CSV)")]
    search_fields = ("student__username", "student__email", "exam__title")
    readonly_fields = ("student", "exam", "status", "started_at", "submitted_at", "score",
                       "total_marks", "correct_count", "wrong_count", "unanswered_count")
    inlines = [AnswerInline]

    def has_add_permission(self, request):
        return False


# ---- marksheets ------------------------------------------------------------------
class MarksheetCreateForm(forms.Form):
    board = forms.ModelChoiceField(queryset=None, required=False, empty_label="Every board",
                                   help_text="Students of this board (from their profile), and only exams of this board.")
    class_level = forms.TypedChoiceField(choices=[("", "Every class")] + list(CLASS_LEVELS), coerce=int,
                                         empty_value=None, required=False, label="Class")
    usernames = forms.CharField(required=False, widget=forms.Textarea(attrs={"rows": 2, "cols": 60}),
                                label="Only these students",
                                help_text="Optional: usernames separated by commas or new lines. Leave empty for "
                                          "every student of the board and class who has finished an exam.")
    title = forms.CharField(required=False, max_length=200,
                            help_text="e.g. Half-yearly marksheet 2026. Leave empty for an automatic title.")
    date_from = forms.DateField(required=False, label="Exams taken from", widget=forms.DateInput(attrs={"type": "date"}))
    date_to = forms.DateField(required=False, label="Exams taken until", widget=forms.DateInput(attrs={"type": "date"}))
    language = forms.ChoiceField(choices=[("", "Each student's exam language")] + list(settings.EXAM_LANGUAGES),
                                 required=False, label="Remark language")
    publish = forms.BooleanField(required=False, initial=True, label="Students can see them straight away")
    ai_remark = forms.BooleanField(required=False, initial=True, label="Ask AI to write each teacher's remark")
    email = forms.BooleanField(required=False, initial=True, label="Email each marksheet to the student when it is ready",
                               help_text="A copy goes to the parent / guardian email in the student's profile, when "
                                         "that is switched on in Site settings. Marksheets are only emailed once "
                                         "students can see them.")

    MAX_STUDENTS = 500

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        from exams.models import Board

        self.fields["board"].queryset = Board.objects.all()

    def clean(self):
        data = super().clean()
        if data.get("date_from") and data.get("date_to") and data["date_from"] > data["date_to"]:
            raise forms.ValidationError("“From” must be before “until”.")
        names = [n.strip() for n in (data.get("usernames") or "").replace(",", "\n").splitlines() if n.strip()]
        students = ms.students_for(data.get("board"), data.get("class_level"))
        if names:
            students = students.filter(username__in=names)
            missing = sorted(set(names) - set(students.values_list("username", flat=True)))
            if missing:
                raise forms.ValidationError(
                    "No finished exams (or not in this board/class) for: " + ", ".join(missing[:20]))
        if not students.exists():
            raise forms.ValidationError("No students match who have finished an exam.")
        if students.count() > self.MAX_STUDENTS:
            raise forms.ValidationError(f"That is more than {self.MAX_STUDENTS} students. Choose a board and class.")
        data["students"] = students
        return data


def marksheet_create_view(model_admin, request):
    if not request.user.has_perm("results.add_marksheet"):
        raise PermissionDenied
    initial = {}
    if request.GET.get("usernames"):
        initial["usernames"] = request.GET["usernames"]
    site = SiteSettings.get(request)
    initial["email"] = site.email_marksheets
    form = MarksheetCreateForm(request.POST or None, initial=initial)
    if request.method == "POST" and form.is_valid():
        d = form.cleaned_data
        created, skipped = ms.create_for_students(
            d["students"], by=request.user, title=d["title"], board=d["board"], class_level=d["class_level"],
            date_from=d["date_from"], date_to=d["date_to"], language=d["language"] or None,
            published=d["publish"], ai=d["ai_remark"], email=d["email"] and site.email_marksheets,
        )
        messages.success(request, f"Created {len(created)} marksheet(s)."
                         + (" The AI is writing the remarks; they appear in a minute or two." if d["ai_remark"] else ""))
        if created and d["email"] and site.email_marksheets:
            if d["publish"]:
                messages.info(request, "Each marksheet is emailed to its student as soon as it is ready.")
            else:
                messages.info(request, "They will be emailed when you let students see them.")
        if skipped:
            messages.warning(request, f"Skipped {len(skipped)} student(s) with no matching finished exam: "
                             + ", ".join(skipped[:20]))
        return redirect("admin:results_marksheet_changelist")
    context = {**model_admin.admin_site.each_context(request), "title": "Create marksheets automatically",
               "form": form, "opts": Marksheet._meta, "email_configured": mailing.email_configured(),
               "auto_email_off": not site.email_marksheets}
    return TemplateResponse(request, "admin/results/marksheet/create.html", context)


@admin.register(Marksheet)
class MarksheetAdmin(admin.ModelAdmin):
    list_display = ("serial_no", "student", "title", "percentage", "grade", "cgpa", "result", "remark_status",
                    "is_published", "email_badge", "created_at", "open_link")
    list_filter = ("result", "grade", "remark_status", "is_published", "email_status", "board", "class_level",
                   "created_at")
    search_fields = ("student__username", "student__first_name", "student__last_name", "title", "verify_code")
    list_select_related = ("student",)
    list_editable = ("is_published",)
    date_hierarchy = "created_at"
    raw_id_fields = ("student",)
    readonly_fields = ("serial_no", "student", "board", "class_level", "date_from", "date_to", "marks_table",
                       "total_score", "total_out_of", "percentage", "grade", "cgpa", "result", "exams_counted",
                       "remark_status", "remark_error", "verify_code", "created_by", "created_at", "updated_at",
                       "open_link", "email_status", "emailed_at", "emailed_to", "email_error")
    fieldsets = [
        (None, {"fields": ["serial_no", "title", "student", "is_published", "open_link"]}),
        ("Which exams", {"fields": ["board", "class_level", "date_from", "date_to"]}),
        ("Marks", {"fields": ["marks_table", ("total_score", "total_out_of"), ("percentage", "grade", "cgpa"),
                              "result", "exams_counted"]}),
        ("Teacher's remark", {"fields": ["language", "remark", "remark_status", "remark_error"],
                              "description": "You can edit the remark before students see it."}),
        ("Email", {"fields": ["email_status", "emailed_at", "emailed_to", "email_error"],
                   "description": "Use the action “Email selected marksheets” on the list to send it (again)."}),
        ("Record", {"fields": ["verify_code", "created_by", "created_at", "updated_at"]}),
    ]
    change_list_template = "admin/results/marksheet/change_list.html"
    actions = ["publish", "unpublish", "send_email", "update_marks", "rewrite_remark", csv_export_action("marksheets", [
        ("Serial", lambda m: m.serial), ("Student", lambda m: m.student.username),
        ("Name", lambda m: m.student.get_full_name()), ("Title", lambda m: m.title),
        ("Percent", lambda m: m.percentage), ("Grade", lambda m: m.grade), ("CGPA", lambda m: m.cgpa),
        ("Result", lambda m: m.get_result_display()), ("Subjects", lambda m: "; ".join(
            f"{r['subject']} {r['percent']}% {r['grade']}" for r in m.rows)),
        ("Remark", lambda m: m.remark), ("Created", lambda m: m.created_at),
    ], description="Download selected marksheets as a spreadsheet (CSV)")]

    def get_urls(self):
        return [path("create/", self.admin_site.admin_view(lambda request: marksheet_create_view(self, request)),
                     name="results_marksheet_create")] + super().get_urls()

    def has_add_permission(self, request):
        return False  # made with "Create marksheets", never typed in

    @admin.display(description="Serial no.", ordering="pk")
    def serial_no(self, obj):
        return obj.serial

    @admin.display(description="Marksheet")
    def open_link(self, obj):
        if not obj.pk:
            return "–"
        return format_html('<a href="{}" target="_blank">Open / print</a>', reverse("marksheet_detail", args=[obj.pk]))

    @admin.display(description="Subjects")
    def marks_table(self, obj):
        rows = format_html_join("", "<tr><td>{}</td><td>{}</td><td>{}</td><td>{}%</td><td><b>{}</b></td></tr>",
                                ((r["subject"], r["score"], r["out_of"], r["percent"], r["grade"]) for r in obj.rows))
        return format_html('<table><tr><th>Subject</th><th>Marks</th><th>Out of</th><th>%</th><th>Grade</th></tr>'
                           '{}</table>', rows)

    def changelist_view(self, request, extra_context=None):
        site = SiteSettings.get(request)
        extra_context = {**(extra_context or {}), "email_configured": mailing.email_configured(),
                         "auto_email": site.email_marksheets, "email_site_url": mailing.site_url(site),
                         "site_url_set": bool(site.site_url or settings.SITE_URL)}
        return super().changelist_view(request, extra_context)

    @admin.display(description="Email", ordering="email_status")
    def email_badge(self, obj):
        colours = {"sent": "#198754", "failed": "#dc3545", "no_address": "#dc3545", "sending": "#0d6efd"}
        label = obj.get_email_status_display()
        title = obj.email_error or obj.emailed_to or ""
        return format_html('<span style="color:{}" title="{}">{}</span>', colours.get(obj.email_status, "#6c757d"),
                           title, label)

    def save_model(self, request, obj, form, change):
        super().save_model(request, obj, form, change)
        if "is_published" in form.changed_data and obj.is_published:
            mailing.queue_auto_send([obj.pk])

    @admin.action(description="Let students see selected marksheets", permissions=["change"])
    def publish(self, request, queryset):
        ids = list(queryset.filter(is_published=False).values_list("pk", flat=True))
        self.message_user(request, f"{queryset.update(is_published=True)} marksheet(s) published.", messages.SUCCESS)
        mailing.queue_auto_send(ids)

    @admin.action(description="Email selected marksheets to the students (and parents)", permissions=["change"])
    def send_email(self, request, queryset):
        hidden = queryset.filter(is_published=False).count()
        ids = list(queryset.filter(is_published=True).values_list("pk", flat=True))
        if ids:
            mailing.queue_send(ids, base_url=request.build_absolute_uri("/"))
            self.message_user(request, f"Sending {len(ids)} marksheet(s) by email. The Email column shows the result "
                                       "when you reload the page.", messages.SUCCESS)
        if hidden:
            self.message_user(request, f"{hidden} hidden marksheet(s) not sent: let students see them first.",
                              messages.WARNING)
        if not mailing.email_configured():
            self.message_user(request, "Email is not set up on this server, so emails are only written to the "
                                       "server log. See “Email” in Site settings.", messages.WARNING)

    @admin.action(description="Hide selected marksheets from students", permissions=["change"])
    def unpublish(self, request, queryset):
        self.message_user(request, f"{queryset.update(is_published=False)} marksheet(s) hidden.", messages.SUCCESS)

    @admin.action(description="Update marks from the latest results (and rewrite the remark)", permissions=["change"])
    def update_marks(self, request, queryset):
        done = failed = 0
        for sheet in queryset.select_related("student", "board"):
            try:
                ms.refresh(sheet)
                done += 1
            except ms.MarksheetError:
                failed += 1
        self.message_user(request, f"Updated {done} marksheet(s)." + (f" {failed} had no results left." if failed else ""),
                          messages.SUCCESS)

    @admin.action(description="Ask AI to write the remark again", permissions=["change"])
    def rewrite_remark(self, request, queryset):
        n = 0
        for sheet in queryset:
            Marksheet.objects.filter(pk=sheet.pk).update(remark_status=Marksheet.RemarkStatus.PENDING, remark_error="")
            ms.start_remark_in_background(sheet)
            n += 1
        self.message_user(request, f"The AI is writing {n} remark(s). Refresh in a minute.", messages.SUCCESS)
