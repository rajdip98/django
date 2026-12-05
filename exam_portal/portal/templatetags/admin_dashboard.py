from datetime import datetime, time, timedelta
from decimal import Decimal

from django import template
from django.contrib.auth import get_user_model
from django.db.models import Sum
from django.urls import reverse
from django.utils import timezone

register = template.Library()


def _today_start():
    return timezone.make_aware(datetime.combine(timezone.localdate(), time.min))


@register.simple_tag(takes_context=True)
def admin_dashboard(context):
    """Numbers and shortcuts for the admin home page, limited to what this user may see."""
    from exams.models import Exam, Question
    from payments.models import TopUpRequest, Wallet
    from payments.services import fee_income
    from portal.models import SiteSettings
    from results.models import Attempt

    request = context["request"]
    user = request.user
    today = _today_start()
    cards, todo, actions = [], [], []

    def can(perm):
        return user.has_perm(perm)

    if can("auth.view_user"):
        students = get_user_model().objects.filter(is_staff=False, is_superuser=False)
        cards.append(("Students", students.count(), f"+{students.filter(date_joined__gte=today).count()} today",
                      reverse("admin:auth_user_changelist") + "?is_staff__exact=0", "people"))
    if can("exams.view_exam"):
        cards.append(("Live exams", Exam.objects.filter(is_active=True).count(),
                      f"{Exam.objects.filter(is_active=False).count()} hidden",
                      reverse("admin:exams_exam_changelist") + "?is_active__exact=1", "journal-check"))
    if can("results.view_attempt"):
        cards.append(("Attempts today", Attempt.objects.filter(started_at__gte=today).count(),
                      f"{Attempt.objects.filter(status=Attempt.Status.IN_PROGRESS).count()} in progress now",
                      reverse("admin:results_attempt_changelist"), "pencil-square"))
    if can("payments.view_wallettransaction"):
        income = fee_income(since=timezone.now() - timedelta(days=30))["net"]
        held = Wallet.objects.aggregate(s=Sum("balance"))["s"] or Decimal("0")
        cards.append(("Fee income, 30 days", f"₹{income}", f"₹{Decimal(held).quantize(Decimal('0.01'))} in wallets",
                      reverse("admin:payments_wallettransaction_changelist"), "currency-rupee"))

    if can("payments.view_topuprequest") or can("payments.change_topuprequest"):
        n = TopUpRequest.objects.filter(status=TopUpRequest.Status.PENDING).count()
        if n:
            todo.append((f"{n} UPI payment(s) to check",
                         reverse("admin:payments_topuprequest_changelist") + "?status__exact=pending"))
    if can("exams.change_question"):
        n = Question.objects.filter(is_approved=False).count()
        if n:
            todo.append((f"{n} question(s) waiting for review",
                         reverse("admin:exams_question_changelist") + "?is_approved__exact=0"))
    if can("exams.change_questiontranslation"):
        from exams.models import QuestionTranslation

        n = QuestionTranslation.objects.filter(is_approved=False).count()
        if n:
            todo.append((f"{n} translation(s) waiting for review",
                         reverse("admin:exams_questiontranslation_changelist") + "?is_approved__exact=0"))
    if user.is_superuser:
        from control.models import AIAction

        n = AIAction.objects.filter(status=AIAction.Status.PENDING).count()
        if n:
            todo.append((f"{n} AI change(s) waiting for your approval", reverse("control:index")))

    for perm, label, url, icon in [
        ("exams.add_exam", "Add exam", reverse("admin:exams_exam_add"), "plus-circle"),
        ("questionbank.add_generationjob", "Generate questions from a PDF",
         reverse("admin:questionbank_generationjob_add"), "stars"),
        ("payments.add_upiaccount", "UPI QR code", reverse("admin:payments_upiaccount_changelist"), "qr-code"),
        ("payments.add_wallettransaction", "Add money to a wallet",
         reverse("admin:payments_wallettransaction_add"), "wallet2"),
        ("portal.add_notice", "Publish a notice", reverse("admin:portal_notice_add"), "megaphone"),
        ("portal.add_notification", "Notify students", reverse("admin:portal_notification_broadcast"), "bell"),
        ("results.view_attempt", "Results", reverse("admin:results_attempt_changelist"), "bar-chart"),
        ("results.add_marksheet", "Create marksheets (AI)", reverse("admin:results_marksheet_create"),
         "file-earmark-text"),
        ("auth.change_user", "Change a user's password", reverse("admin:auth_user_changelist"), "people"),
    ]:
        if can(perm):
            actions.append((label, url, icon))
    if user.has_usable_password():
        actions.append(("Change my password", reverse("admin:password_change"), "key"))
    if user.is_superuser:
        actions += [("Site settings", reverse("admin:portal_sitesettings_changelist"), "gear"),
                    ("AI control centre", reverse("control:index"), "robot")]

    site = SiteSettings.get(request)
    return {"cards": cards, "todo": todo, "actions": actions, "site": site}
