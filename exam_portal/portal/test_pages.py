"""About, contact, FAQ and policy pages in the portal, and the plain-HTML website in html_site/."""
import re
import shutil
import subprocess
from html.parser import HTMLParser
from pathlib import Path
from unittest import skipUnless

from django.conf import settings
from django.contrib.auth import get_user_model
from django.test import TestCase
from django.urls import reverse

from .models import SiteSettings

PAGE_NAMES = ["about", "contact", "faq", "privacy", "terms", "refund_policy"]
HTML_SITE = Path(settings.BASE_DIR).parent / "html_site"


class InfoPageTests(TestCase):
    def setUp(self):
        site = SiteSettings.get()
        site.site_name = "Student Cart Online"
        site.save()

    def test_pages_open_for_visitors(self):
        for name in PAGE_NAMES:
            with self.subTest(page=name):
                response = self.client.get(reverse(name))
                self.assertEqual(response.status_code, 200)
                html = response.content.decode()
                self.assertIn("Student Cart Online", html)
                self.assertNotIn("{{", html)
                self.assertNotIn("{%", html)
                self.assertNotIn(".html\"", html.split("<main", 1)[1].split("</main>", 1)[0])

    def test_urls(self):
        self.assertEqual(reverse("refund_policy"), "/refund-policy/")
        self.assertEqual(reverse("privacy"), "/privacy/")

    def test_footer_links_on_every_page(self):
        html = self.client.get(reverse("home")).content.decode()
        for name in PAGE_NAMES:
            self.assertIn(f'href="{reverse(name)}"', html)

    def test_policies_dated_and_link_to_each_other(self):
        html = self.client.get(reverse("privacy")).content.decode()
        self.assertIn("Last updated", html)
        self.assertIn("Anthropic", html)  # AI marksheets send first name and marks
        self.assertIn(f'href="{reverse("contact")}"', html)
        terms = self.client.get(reverse("terms")).content.decode()
        self.assertIn(f'href="{reverse("refund_policy")}"', terms)

    def test_contact_shows_support_details(self):
        site = SiteSettings.get()
        site.support_email = "help@example.in"
        site.support_phone = "+91 98765 43210"
        site.save()
        html = self.client.get(reverse("contact")).content.decode()
        self.assertIn('href="mailto:help@example.in"', html)
        self.assertIn('href="tel:+919876543210"', html)
        self.assertNotIn("will appear here soon", html)

    def test_contact_without_details(self):
        html = self.client.get(reverse("contact")).content.decode()
        self.assertIn("will appear here soon", html)
        self.assertNotIn("Admin → Site settings", html)
        staff = get_user_model().objects.create_user("staff", password="pw-12345-long", is_staff=True)
        self.client.force_login(staff)
        html = self.client.get(reverse("contact")).content.decode()
        self.assertIn(reverse("admin:portal_sitesettings_changelist"), html)

    def test_signup_mentions_terms(self):
        html = self.client.get(reverse("register")).content.decode()
        self.assertIn(f'href="{reverse("terms")}"', html)
        self.assertIn(f'href="{reverse("privacy")}"', html)

    def test_post_not_allowed(self):
        self.assertEqual(self.client.post(reverse("about")).status_code, 405)


class _Links(HTMLParser):
    def __init__(self):
        super().__init__()
        self.refs = []

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        for key in ("href", "src"):
            if attrs.get(key):
                self.refs.append(attrs[key])


class HtmlSiteTests(TestCase):
    """The plain-HTML pages for shared hosting (upload html_site/ into public_html)."""

    pages = ["index.html", "exams.html", "about.html", "faq.html", "contact.html", "privacy.html",
             "terms.html", "refund.html", "404.html", "403.html", "admin.html"]

    def test_files_exist(self):
        for name in self.pages + [".htaccess", "robots.txt", "sitemap.xml", "UPLOAD-INSTRUCTIONS.txt",
                                  "assets/style.css", "assets/site.js", "assets/favicon.svg"]:
            self.assertTrue((HTML_SITE / name).is_file(), name)

    def test_every_local_link_points_to_a_file(self):
        for name in self.pages:
            parser = _Links()
            parser.feed((HTML_SITE / name).read_text(encoding="utf-8"))
            self.assertIn("assets/style.css", " ".join(parser.refs), name)
            for ref in parser.refs:
                if re.match(r"^(https?:|mailto:|tel:|#)", ref):
                    continue
                path = ref.split("#")[0].split("?")[0].lstrip("/")
                target = HTML_SITE / (path or "index.html")
                self.assertTrue(target.is_file(), f"{name} links to missing {ref}")

    def test_pages_are_complete(self):
        for name in self.pages:
            html = (HTML_SITE / name).read_text(encoding="utf-8")
            with self.subTest(page=name):
                self.assertTrue(html.startswith("<!DOCTYPE html>"))
                self.assertIn('<meta name="viewport"', html)
                self.assertIn("<title>", html)
                self.assertIn("assets/site.js", html)
                self.assertTrue(html.rstrip().endswith("</html>"))

    def test_htaccess_serves_index_and_error_pages(self):
        text = (HTML_SITE / ".htaccess").read_text()
        self.assertIn("DirectoryIndex index.html", text)
        self.assertIn("ErrorDocument 404 /404.html", text)
        self.assertIn("ErrorDocument 403 /403.html", text)
        self.assertIn("Options -Indexes", text)
        denied = re.search(r'<FilesMatch "(.+)">', text).group(1)
        for name in (".env", "settings.py", "db.sqlite3", "UPLOAD-INSTRUCTIONS.txt", "requirements.txt"):
            self.assertRegex(name, denied)
        for name in ("robots.txt", "index.html", "sitemap.xml", "style.css"):
            self.assertNotRegex(name, denied)
        # The https redirect stays off until the user has an SSL certificate.
        self.assertNotRegex(text, r"(?m)^RewriteEngine On")

    def test_sitemap_lists_public_pages(self):
        text = (HTML_SITE / "sitemap.xml").read_text()
        for name in ["exams.html", "about.html", "faq.html", "contact.html", "privacy.html", "terms.html", "refund.html"]:
            self.assertIn(f"https://studentcartonline.in/{name}", text)
        self.assertNotIn("404.html", text)

    def test_settings(self):
        js = (HTML_SITE / "assets/site.js").read_text()
        # Exams run on the website itself: no exam portal address, no portal checks.
        self.assertNotIn("portalUrl", js)
        self.assertNotIn("/healthz/", js)
        self.assertIn('fetch("exam.php?list=1"', js)
        for key in ("email", "phone", "whatsapp"):
            self.assertRegex(js, rf'{key}: ""')

    def test_no_page_needs_the_exam_portal(self):
        for name in self.pages:
            html = (HTML_SITE / name).read_text(encoding="utf-8")
            self.assertNotIn("data-portal", html, name)
            self.assertNotIn("data-gateway", html, name)
            self.assertNotIn("exam.studentcartonline.in", html, name)
            self.assertNotIn("/accounts/", html, name)
        js = (HTML_SITE / "assets/site.js").read_text()
        self.assertNotIn("contact.html?soon=1", js)

    def test_login_and_register_pages(self):
        register = (HTML_SITE / "register.html").read_text(encoding="utf-8")
        self.assertIn('action="register.php"', register)
        for field in ("first_name", "last_name", "email", "password", "password2", "learner_type", "board",
                      "class_level", "agree", "website"):
            self.assertIn(f'name="{field}"', register)
        login = (HTML_SITE / "login.html").read_text(encoding="utf-8")
        self.assertIn('<form method="post" action="student.php" id="login-form">', login)
        self.assertIn('name="action" value="login"', login)
        self.assertIn('href="student.php?action=forgot"', login)
        self.assertIn('href="register.html"', login)
        register_php = (HTML_SITE / "register.php").read_text(encoding="utf-8")
        for needle in ("student_create(", "student_sign_in(", "site_same_origin()", "form_rate_limited($dir, 'register'"):
            self.assertIn(needle, register_php)
        root = (HTML_SITE.parent / ".htaccess").read_text()
        for name in ("register", "exam", "student"):
            self.assertIn(name + r"\.php", root)

    def test_exam_pages(self):
        exams = (HTML_SITE / "exams.html").read_text(encoding="utf-8")
        self.assertIn("data-exam-list", exams)
        store = (HTML_SITE / "exam-store.php").read_text(encoding="utf-8")
        for needle in ("password_hash(", "flock(", "EXAM_GRACE_SECONDS", "random_bytes("):
            self.assertIn(needle, store)
        exam = (HTML_SITE / "exam.php").read_text(encoding="utf-8")
        self.assertIn("student_csrf_ok()", exam)
        self.assertIn("exam_owned_attempt(", exam)
        layout = (HTML_SITE / "site-layout.php").read_text(encoding="utf-8")
        for needle in ("'httponly' => true", "session_regenerate_id(true)", "frame-ancestors 'none'", "hash_equals("):
            self.assertIn(needle, layout)
        # The public exam list never includes the answers.
        public = store[store.index("function exams_public()"):store.index("function exam_question_from_item(")]
        self.assertNotIn("'questions' => $exam['questions']", public)
        self.assertNotIn("answer", public)

    def test_contact_form_posts_to_php(self):
        html = (HTML_SITE / "contact.html").read_text(encoding="utf-8")
        self.assertIn('<form id="contact-form" method="post" action="contact.php">', html)
        self.assertIn('name="website"', html)  # the hidden box that catches robots
        for name in ("contact.php", "contact-messages.php", "contact-storage.php"):
            self.assertTrue((HTML_SITE / name).is_file())
        self.assertFalse((HTML_SITE / "contact-settings.php").exists(), "private settings must not be committed")
        denied = re.search(r'<FilesMatch "(.+)">', (HTML_SITE / ".htaccess").read_text()).group(1)
        for name in ("contact-settings.php", "contact-storage.php", "messages.csv", "ratelimit.json"):
            self.assertRegex(name, denied)
        for name in ("contact.php", "contact-messages.php", "admin.php"):
            self.assertNotRegex(name, denied)

    def test_admin_page(self):
        html = (HTML_SITE / "admin.html").read_text(encoding="utf-8")
        self.assertIn('<form method="post" action="admin.php">', html)
        self.assertIn('name="action" value="login"', html)
        self.assertIn('type="password"', html)
        self.assertIn('<meta name="robots" content="noindex, nofollow">', html)
        self.assertNotIn("exam.studentcartonline.in", html)
        php = (HTML_SITE / "admin.php").read_text(encoding="utf-8")
        for needle in ("contact_password_ok(", "session_regenerate_id(true)", "admin_csrf_ok()", "hash_equals(",
                       "'httponly' => true", "frame-ancestors 'none'", "form_rate_limited($dir, 'admin-login'",
                       "htmlspecialchars("):
            self.assertIn(needle, php)
        # Every change (answer, delete, sign out) checks the form token.
        self.assertLess(php.index("admin_csrf_ok()"), php.index("$action === 'logout'"))
        self.assertLess(php.index("admin_csrf_ok()"), php.index("admin_delete_row($files[$kind]"))
        # The private state file and the data files are never served directly.
        denied = re.search(r'<FilesMatch "(.+)">', (HTML_SITE / ".htaccess").read_text()).group(1)
        for name in ("admin-state.json", "registrations.csv", "messages.csv", "admin-tools.php", "CPANEL-SETUP.txt",
                     "website_public_html.zip", "students.json", "exams.json", "results.csv", "exam-store.php",
                     "site-layout.php", "admin-exams.php", "site-settings.json"):
            self.assertRegex(name, denied)
        self.assertIn("Disallow: /admin", (HTML_SITE / "robots.txt").read_text())
        self.assertNotIn("admin", (HTML_SITE / "sitemap.xml").read_text())
        old = (HTML_SITE / "contact-messages.php").read_text()
        self.assertIn("Location: admin.php", old)
        # Exam actions run only after the form token check, like every other change.
        self.assertLess(php.index("admin_csrf_ok()"), php.index("admin_exams_post($action, $settings)"))
        exams = (HTML_SITE / "admin-exams.php").read_text(encoding="utf-8")
        self.assertIn("'anthropic_key'", exams)
        self.assertIn("'anthropic_key'", (HTML_SITE / "admin-tools.php").read_text(encoding="utf-8"))

    def test_every_page_links_to_admin(self):
        for name in self.pages:
            if name != "admin.html":
                self.assertIn('href="admin.html"', (HTML_SITE / name).read_text(encoding="utf-8"), name)

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_php_files_are_valid(self):
        for path in sorted(HTML_SITE.glob("*.php")):
            result = subprocess.run(["php", "-l", str(path)], capture_output=True, text=True)
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_question_paper_reader_and_marking(self):
        """The website's PHP reads a pasted question paper and marks answers (no files are written)."""
        script = r"""
        require 'exam-store.php';
        list($items, $problems) = exam_parse_text("1. Capital of India?\n(a) Mumbai (b) New Delhi (c) Pune\nAnswer: b\n\n" .
            "2. The Sun is a star. (True/False)\nAns: True\n\n3. Water boils at ____ degrees Celsius.\nAnswer: 100\n\n" .
            "4. Explain photosynthesis.\nAnswer: Plants make food.\n");
        $out = [];
        foreach ($items as $item) {
            list($q, $why) = exam_question_from_item($item);
            $out[] = $q ? [$q['type'], $q['answer'], $q['options']] : ['not added', $why];
        }
        echo json_encode(['questions' => $out, 'blank' => [exam_text_answer_ok(' 100 ', '100'), exam_text_answer_ok('colour', 'color | colour'),
                          exam_text_answer_ok('99', '100')]]);
        """
        result = subprocess.run(["php", "-r", script], capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stderr)
        import json
        data = json.loads(result.stdout)
        self.assertEqual(data["questions"][0], ["mcq", 1, ["Mumbai", "New Delhi", "Pune"]])
        self.assertEqual(data["questions"][1], ["true_false", 0, ["True", "False"]])
        self.assertEqual(data["questions"][2][:2], ["fill_blank", "100"])
        self.assertEqual(data["questions"][3][0], "not added")
        self.assertEqual(data["blank"], [True, True, False])


class ProjectHtaccessTests(TestCase):
    """The top-level .htaccess, for when the whole project was uploaded into public_html."""

    def setUp(self):
        self.text = (HTML_SITE.parent / ".htaccess").read_text()

    def test_website_served_at_the_domain(self):
        self.assertIn("DirectoryIndex index.html", self.text)
        self.assertIn("RewriteRule ^$ html_site/ [L]", self.text)
        pattern = re.search(r"RewriteRule \^\((.+)\)\$ html_site/\$1 \[L\]", self.text).group(1)
        public = [f.relative_to(HTML_SITE).as_posix() for f in HTML_SITE.rglob("*")
                  if f.is_file() and f.name not in {".htaccess", "UPLOAD-INSTRUCTIONS.txt", "contact-storage.php", "admin-tools.php",
                                                    "admin-exams.php", "exam-store.php", "site-layout.php"}]
        self.assertIn("index.html", public)
        for path in public:
            self.assertRegex(path, rf"^({pattern})$")

    def test_code_and_settings_stay_private(self):
        self.assertIn("RewriteRule ^(exam_portal|deploy|app|api)(/|$) - [F,L]", self.text)
        for name in (".env", "db.sqlite3", "settings.py", "DEPLOY.md", "requirements.txt", "render.yaml"):
            self.assertRegex(name, re.search(r'<FilesMatch "(.+)">', self.text).group(1))
        self.assertNotRegex("robots.txt", re.search(r'<FilesMatch "(.+)">', self.text).group(1))

    def test_ssl_checks_and_old_links(self):
        self.assertIn(r"RewriteRule ^\.well-known/ - [L]", self.text)
        self.assertIn("%{ENV:REDIRECT_STATUS} ^$", self.text)  # error pages are not redirected


class AdminImportantPagesTests(TestCase):
    """The admin home page lists every important page, and each one opens."""

    def test_super_admin_sees_every_page_and_each_opens(self):
        from accounts.tests import set_auth_records

        admin_user = get_user_model().objects.create_superuser("boss", "boss@example.in", "pw-12345-long")
        self.client.force_login(admin_user)
        set_auth_records(self.client, admin_user, "password")
        html = self.client.get(reverse("admin:index")).content.decode()
        self.assertIn("All important pages", html)
        links = re.findall(r'<div class="dash-group"><h3>.*?</ul>', html, re.S)
        self.assertGreaterEqual(len(links), 6)
        hrefs = re.findall(r'href="([^"]+)"', "".join(links))
        self.assertGreaterEqual(len(hrefs), 30)
        for href in hrefs:
            with self.subTest(href=href):
                # Some pages pass you on (site settings opens its one record), so follow redirects.
                response = self.client.get(href.replace("&amp;", "&"), follow=True)
                self.assertEqual(response.status_code, 200)

    def test_staff_only_see_what_they_may_open(self):
        from django.contrib.auth.models import Permission

        from accounts.tests import set_auth_records

        staff = get_user_model().objects.create_user("teacher", password="pw-12345-long", is_staff=True)
        staff.user_permissions.add(Permission.objects.get(codename="view_exam"))
        self.client.force_login(staff)
        set_auth_records(self.client, staff, "password")
        html = self.client.get(reverse("admin:index")).content.decode()
        self.assertIn(reverse("admin:exams_exam_changelist"), html)
        self.assertNotIn(reverse("admin:portal_sitesettings_changelist"), html)
        self.assertNotIn(reverse("admin:payments_wallet_changelist"), html)
