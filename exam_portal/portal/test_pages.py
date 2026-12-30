"""About, contact, FAQ and policy pages in the portal, and the plain-HTML website in html_site/."""
import os
import json
import re
import shutil
import subprocess
import tempfile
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

    def test_home_about_faq_describe_the_site_as_it_is(self):
        """The study-help redesign: the home page leads with the study problems the site solves, and
        Home, About and FAQ no longer offer features the website does not have."""
        home = (HTML_SITE / "index.html").read_text(encoding="utf-8")
        for needed in ["Practise today, score better tomorrow.", "How it works", "keep every result honest",
                       "Every mistake you see today is a mark you earn tomorrow.", 'href="shop.php"', 'href="certificate.php"']:
            self.assertIn(needed, home)
        for name in ("index.html", "about.html", "faq.html"):
            text = (HTML_SITE / name).read_text(encoding="utf-8").lower()
            for gone in ("leaderboard", "two-factor", "google sign-in", "google account"):
                self.assertNotIn(gone, text, f"{name} still offers {gone}")
            # The wallet and online payment are add-ons that start switched off: About does not offer
            # them, Home only lists them among the ways to pay, and the FAQ speaks of them only as
            # something the school may turn on.
            if name == "about.html":
                self.assertNotIn("wallet", text, f"{name} offers the wallet, which starts switched off")
        faq = (HTML_SITE / "faq.html").read_text(encoding="utf-8")
        self.assertIn("when the school has turned on the wallet", faq)
        self.assertIn("If the school has turned on the wallet", faq)
        self.assertIn("When the payment page shows <strong>Pay online</strong>", faq)
        for policy in ("refund.html", "terms.html", "privacy.html"):
            text = (HTML_SITE / policy).read_text(encoding="utf-8")
            self.assertIn("Razorpay", text, policy)
            self.assertIn("Last updated: 10 December 2026", text, policy)
            self.assertNotIn("taken from your wallet when you start", text, policy)   # exam fees are paid before the exam
        self.assertTrue((HTML_SITE / "marksheet.php").is_file())        # the marksheet the FAQ speaks of is there now
        css = (HTML_SITE / "assets" / "style.css").read_text(encoding="utf-8")
        for needed in (".btn-accent", ".fair", ".flow", ".motto", "prefers-reduced-motion"):
            self.assertIn(needed, css)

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
        for name in ["notices.php", "shop.php", "certificate.php"]:              # public PHP pages: search engines may list them
            self.assertIn(f"https://studentcartonline.in/{name}", text)
        layout = (HTML_SITE / "site-layout.php").read_text(encoding="utf-8")
        self.assertIn("in_array($active, ['notices', 'shop'], true) || !empty($GLOBALS['page_public'])", layout)
        self.assertIn('<meta name="robots" content="<?= $robots ?>">', layout)
        self.assertIn("$GLOBALS['page_public'] = $typed === '';", (HTML_SITE / "certificate.php").read_text(encoding="utf-8"))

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
        self.assertIn('<select id="board" name="board" required data-school-only>', register)       # board and class: required
        self.assertIn('<select id="class_level" name="class_level" required data-school-only>', register)
        self.assertIn('<select id="subject" name="subject"><option value="">All subjects</option>', register)   # one subject, or all
        self.assertIn('<select id="chapter" name="chapter" disabled><option value="">All chapters</option>', register)
        for level in range(1, 13):
            self.assertIn(f'<option value="{level}">Class {level}</option>', register)
        login = (HTML_SITE / "login.html").read_text(encoding="utf-8")
        self.assertIn('<form method="post" action="student.php" id="login-form">', login)
        self.assertIn('name="action" value="login"', login)
        self.assertIn('href="student.php?action=forgot"', login)
        self.assertIn('href="register.html"', login)
        register_php = (HTML_SITE / "register.php").read_text(encoding="utf-8")
        for needle in ("student_create(", "student_sign_in(", "site_same_origin()", "form_rate_limited($dir, 'register'",
                       "($board === '' || $class === '')",                # board and class needed; one subject or all
                       "ctype_digit($class) && (int) $class >= 1 && (int) $class <= 12",
                       "$chapter = $subject === '' ? '' :"):
            self.assertIn(needle, register_php)
        root = (HTML_SITE.parent / ".htaccess").read_text()
        for name in ("register", "exam", "student"):
            self.assertIn(name + r"\.php", root)

    def test_exam_pages(self):
        exams = (HTML_SITE / "exams.html").read_text(encoding="utf-8")
        self.assertIn("data-exam-list", exams)
        store = (HTML_SITE / "exam-store.php").read_text(encoding="utf-8")
        for needle in ("password_hash(", "db_tx(", "db_for_update(", "EXAM_GRACE_SECONDS", "random_bytes("):
            self.assertIn(needle, store)
        db = (HTML_SITE / "site-db.php").read_text(encoding="utf-8")
        for needle in ("PDO::ERRMODE_EXCEPTION", "->prepare(", "student2_exam_portal", "BEGIN IMMEDIATE", " FOR UPDATE"):
            self.assertIn(needle, db)
        self.assertNotIn("->query(\"SELECT * FROM $table WHERE", db)
        exam = (HTML_SITE / "exam.php").read_text(encoding="utf-8")
        self.assertIn("student_csrf_ok()", exam)
        self.assertIn("exam_owned_attempt(", exam)
        layout = (HTML_SITE / "site-layout.php").read_text(encoding="utf-8")
        for needle in ("'httponly' => true", "session_regenerate_id(true)", "frame-ancestors 'none'", "hash_equals("):
            self.assertIn(needle, layout)
        # The public exam list never includes the answers.
        start = store.index("function exams_public($student = null)")
        public = store[start:store.index("\n}\n", start)]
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
        self.assertLess(php.index("admin_csrf_ok()"), php.index("form_row_delete($kind"))
        self.assertLess(php.index("admin_csrf_ok()"), php.index("db_move_to($new)"))
        # The private state file and the data files are never served directly.
        denied = re.search(r'<FilesMatch "(.+)">', (HTML_SITE / ".htaccess").read_text()).group(1)
        for name in ("admin-state.json", "registrations.csv", "messages.csv", "admin-tools.php", "CPANEL-SETUP.txt",
                     "website_public_html.zip", "students.json", "exams.json", "results.csv", "exam-store.php",
                     "site-layout.php", "admin-exams.php", "site-settings.json", "site-db.php",
                     "student2_exam_portal.sqlite", "student2_exam_portal.mysql.sql", "admin-extras.php",
                     "cert-store.php", "reply-store.php", "shop-store.php", "admin-shop.php", "db-export.php",
                     "school-store.php", "admin-school.php", "portal-store.php", "admin-portal.php",
                     "pay-store.php", "admin-pay.php", "auto-store.php", "admin-auto.php", "auto-state.json",
                     "phonepe-store.php", "refund-store.php", "phonepe-token.json", "paycheck-state.json", "paycheck.lock",
                     "security-store.php", "admin-security.php", "security.key", "security.lock", "security-limits.json",
                     "slides-store.php", "admin-slides.php", "admin-super.php", "chat-store.php", "admin-chat.php", "chat-day.json",
                     "vault-store.php", "admin-vault.php", "share-store.php", "admin-share.php", "earn-store.php", "admin-earn.php", "timing-store.php", "admin-timing.php", "admin-tm.php", "teacher-module-bridge.php", "db-copies.php",
                     "student2_exam_portal-2026-12-05-101500.sql"):
            self.assertRegex(name, denied)
        for name in ("payment-webhook.php", "cron.php", "order.php", "student.php", "chat.php"):    # Razorpay, the hosting's cron and the chat call these
            self.assertNotRegex(name, denied)
        # robots.txt does not name the admin (that would tell everyone where it is): its pages say "noindex".
        self.assertNotIn("admin", (HTML_SITE / "robots.txt").read_text())
        self.assertNotIn("admin", (HTML_SITE / "sitemap.xml").read_text())
        old = (HTML_SITE / "contact-messages.php").read_text()
        self.assertIn("Location: admin.php", old)
        # Exam actions run only after the form token check, like every other change.
        self.assertLess(php.index("admin_csrf_ok()"), php.index("admin_exams_post($action, $settings)"))
        self.assertLess(php.index("admin_csrf_ok()"), php.index("admin_extras_post($action, $settings)"))
        exams = (HTML_SITE / "admin-exams.php").read_text(encoding="utf-8")
        self.assertIn("'anthropic_key'", exams)
        self.assertIn("'anthropic_key'", (HTML_SITE / "admin-tools.php").read_text(encoding="utf-8"))
        # The Gemini key is kept when other settings are saved, like the Claude key.
        self.assertIn("'gemini_key'", exams)
        self.assertIn("'gemini_key', 'gemini_model'", (HTML_SITE / "admin-tools.php").read_text(encoding="utf-8"))

    def test_admin_is_hidden_from_the_website(self):
        """The admin opens only by typing studentcartonline.in/admin.html: no page links to it, the
        crawlers are not told where it is, and its pages ask search engines not to list them."""
        php_pages = [p.name for p in HTML_SITE.glob("*.php") if not p.name.startswith("admin")]
        for name in self.pages + php_pages + ["assets/site.js", "sitemap.xml"]:
            if name in ("admin.html", "contact-messages.php"):
                continue
            text = (HTML_SITE / name).read_text(encoding="utf-8")
            self.assertNotIn('href="admin.html"', text, name)
            self.assertNotIn('href="admin.php', text, name)
            self.assertNotIn(">Admin</a>", text, name)
        self.assertNotIn("admin", (HTML_SITE / "robots.txt").read_text(encoding="utf-8").lower())
        self.assertIn('<meta name="robots" content="noindex, nofollow">', (HTML_SITE / "admin.html").read_text(encoding="utf-8"))
        self.assertIn("header('X-Robots-Tag: noindex, nofollow');", (HTML_SITE / "admin.php").read_text(encoding="utf-8"))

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

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_gemini_ai_helpers(self):
        """Read with AI: Gemini first, the best free model chosen, schemas Gemini accepts, waits (no network used)."""
        script = r"""
        require 'exam-store.php';
        $list = [['name' => 'models/embedding-001', 'supportedGenerationMethods' => ['embedContent']],
                 ['name' => 'models/gemini-9.0-pro', 'supportedGenerationMethods' => ['generateContent']],
                 ['name' => 'models/gemini-3.5-flash-lite', 'supportedGenerationMethods' => ['generateContent']],
                 ['name' => 'models/gemini-3.5-flash-image', 'supportedGenerationMethods' => ['generateContent']],
                 ['name' => 'models/gemini-3.9-flash', 'supportedGenerationMethods' => ['generateContent']],
                 ['name' => 'models/gemini-3.10-flash', 'supportedGenerationMethods' => ['generateContent', 'countTokens']],
                 ['name' => 'models/gemini-4.0-flash-preview-11-2026', 'supportedGenerationMethods' => ['generateContent']],
                 ['name' => 'models/gemini-2.5-flash-tts', 'supportedGenerationMethods' => ['generateContent']]];
        echo json_encode([
            'providers' => [ai_provider(['gemini_key' => 'g', 'anthropic_key' => 'c']), ai_provider(['anthropic_key' => 'c']), ai_provider([])],
            'models' => gemini_rank_models($list),
            'json' => json_encode(gemini_schema()),
            'openapi' => gemini_openapi_schema(),
            'wait' => [gemini_retry_after(['error' => ['details' => [['@type' => 'type.googleapis.com/google.rpc.RetryInfo', 'retryDelay' => '37s']]]], 20),
                       gemini_retry_after([], 20), gemini_retry_after(['error' => ['details' => [['retryDelay' => '900s']]]], 20)],
            'items' => ai_items_from("```json\n" . '{"questions": [{"type": "mcq"}], "finished": true}' . "\n```"),
        ]);
        """
        result = subprocess.run(["php", "-r", script], capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stderr)
        import json
        data = json.loads(result.stdout)
        self.assertEqual(data["providers"], ["gemini", "claude", ""])
        self.assertEqual(data["models"], ["gemini-3.10-flash", "gemini-3.9-flash", "gemini-4.0-flash-preview-11-2026",
                                          "gemini-3.5-flash-lite", "gemini-9.0-pro"])
        self.assertNotIn("additionalProperties", data["json"])
        self.assertIn('"questions"', data["json"])
        self.assertEqual(data["openapi"]["type"], "OBJECT")
        self.assertNotIn("additionalProperties", json.dumps(data["openapi"]))
        self.assertEqual(data["wait"], [39, 20, 120])  # 2 s to spare
        self.assertEqual(data["items"][0], [{"type": "mcq"}])
        self.assertTrue(data["items"][1])

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_big_pdf_upload_limits(self):
        """PDFs up to 2 GB: sent in parts below the hosting's own upload limit; Gemini gets them in parts too."""
        script = r"""
        $_SERVER['SCRIPT_FILENAME'] = 'admin.php';
        require 'admin-exams.php';
        echo json_encode([
            'max' => ADMIN_PDF_MAX_BYTES,
            'ini' => [admin_ini_bytes('1G'), admin_ini_bytes('8M'), admin_ini_bytes('512K'), admin_ini_bytes('1000')],
            'chunk' => admin_chunk_bytes(),
            'gemini' => [GEMINI_UPLOAD_CHUNK % (256 * 1024), GEMINI_UPLOAD_SECONDS > 0],
            'size' => [size_text(15501670), size_text(1500000000)],
        ]);
        """
        result = subprocess.run(["php", "-d", "upload_max_filesize=2M", "-d", "post_max_size=3M", "-r", script],
                                capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stderr)
        import json
        data = json.loads(result.stdout)
        self.assertEqual(data["max"], 2 * 1024 ** 3)
        self.assertEqual(data["ini"], [1024 ** 3, 8 * 1024 ** 2, 512 * 1024, 1000])
        self.assertEqual(data["chunk"], 2 * 1024 ** 2 - 64 * 1024)   # below upload_max_filesize
        self.assertEqual(data["gemini"], [0, True])
        self.assertEqual(data["size"], ["14.8 MB", "1431 MB"])
        js = (HTML_SITE / "assets" / "admin-exams.js").read_text(encoding="utf-8")
        self.assertIn('"upload_chunk"', js)
        self.assertIn("data-chunk-bytes", js)
        page = (HTML_SITE / "admin-exams.php").read_text(encoding="utf-8")
        self.assertIn("case 'upload_chunk':", page)
        self.assertIn("up to 2 GB", page)

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_answer_key_pdf_and_ai_choice(self):
        """A separate answer key: read without AI, matched to the paper's numbers; questions waiting for it; AI order and speed."""
        script = r"""
        require 'exam-store.php';
        $key = exam_parse_answer_key("Answer Key\n1. (b) Carbon dioxide\nExplanation: Plants take in CO2.\n2. False   3. 100\n\f4. c\n" .
                                     "5-a, 6-b, 7-True\nQ8 – (d)\n9. Which gas? Ans: (a)");
        $q = function ($n, $answer = null) { return ['type' => 'mcq', 'text' => 'q', 'options' => ['x', 'y'], 'answer' => $answer,
                                                     'page' => $n ? "Q$n · Page 1" : 'Page 1']; };
        $numbered = ['questions' => [$q(1, 0), $q(2), $q(1), $q(3, 1)]];
        $plain = ['questions' => [$q(0), $q(0)]];
        list($later) = exam_question_from_item(['type' => 'mcq', 'question' => 'Q?', 'options' => ['a', 'b'], 'answer' => '', 'number' => '7'], true);
        list($none, $why) = exam_question_from_item(['type' => 'mcq', 'question' => 'Q?', 'options' => ['a', 'b'], 'answer' => '']);
        list($lettered) = exam_question_from_item(['type' => 'mcq', 'question' => 'Q?', 'options' => ['Oxygen', 'Carbon dioxide'], 'answer' => '(b) CO2']);
        list($tfLater) = exam_question_from_item(['type' => 'true_false', 'question' => 'Q?', 'answer' => ''], true);
        list($items, $problems) = exam_parse_text("1. Capital?\n(a) Delhi (b) Pune\n\n2. Sky is blue. (True/False)", true);
        echo json_encode([
            'key' => $key,
            'places' => [exam_answer_places($numbered, [1, 2, 3, 9]), exam_answer_places($plain, [1, 2, 3])],
            'later' => [$later['answer'], $later['page'], $why, $lettered['answer'], $tfLater['answer'], $tfLater['options']],
            'parsed' => [count($items), $problems, $items[0]['answer']],
            'ready' => [exam_missing_answers($numbered), count(exam_ready_questions($numbered))],
            'order' => [ai_preference(['gemini_key' => 'g', 'anthropic_key' => 'c']), ai_preference(['gemini_key' => 'g', 'anthropic_key' => 'c', 'ai_first' => 'claude']),
                        ai_preference(['anthropic_key' => 'c']), ai_preference([])],
            'speed' => [ai_speed([]), ai_speed(['ai_speed' => 'careful']), ai_speed(['ai_speed' => 'nonsense'])],
            'thinking' => [gemini_thinking('gemini-2.5-flash', 'fast'), gemini_thinking('gemini-3.5-flash', 'fast'),
                           gemini_thinking('gemini-2.5-flash', 'careful'), gemini_thinking('gemini-2.0-flash', 'fast')],
            'lite' => gemini_speed_order(['gemini-3.5-flash', 'gemini-3.5-flash-lite', 'gemini-2.5-flash'], 'fastest'),
            'answersSchema' => json_encode(gemini_schema(ai_answers_schema())),
        ], JSON_UNESCAPED_UNICODE);
        """
        result = subprocess.run(["php", "-r", script], capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stderr)
        import json
        data = json.loads(result.stdout)
        self.assertEqual(data["key"], [[1, "(b) Carbon dioxide", "Plants take in CO2."], [2, "False", ""], [3, "100", ""], [4, "c", ""],
                                       [5, "a", ""], [6, "b", ""], [7, "True", ""], [8, "(d)", ""], [9, "(a)", ""]])
        # Numbered questions: the one still waiting for its answer first; unknown numbers are left out.
        self.assertEqual(data["places"][0], {"1": 3, "2": 2, "3": 4})
        self.assertEqual(data["places"][1], {"1": 1, "2": 2})            # no numbers: answer 1 is the first question
        self.assertEqual(data["later"][:2], [None, "Q7"])                 # waiting for its answer; the paper's number kept
        self.assertIn("answer must be one of the options", data["later"][2])
        self.assertEqual(data["later"][3:], [1, None, ["True", "False"]])
        self.assertEqual(data["parsed"], [2, [], ""])
        self.assertEqual(data["ready"], [2, 2])
        self.assertEqual(data["order"], [["gemini", "claude"], ["claude", "gemini"], ["claude"], []])
        self.assertEqual(data["speed"], ["fast", "careful", "fast"])
        self.assertEqual(data["thinking"], [[{"thinkingBudget": 0}, None], [{"thinkingLevel": "minimal"}, {"thinkingLevel": "low"}, None],
                                            [None], [None]])
        self.assertEqual(data["lite"], ["gemini-3.5-flash-lite", "gemini-3.5-flash", "gemini-2.5-flash"])
        self.assertNotIn("additionalProperties", data["answersSchema"])
        self.assertIn('"item"', data["answersSchema"])

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_database_schema_files_are_up_to_date(self):
        """database/*.sql (for phpMyAdmin) are the tables the website makes by itself."""
        for driver in ("mysql", "pgsql"):
            result = subprocess.run(["php", "-r", f"require 'site-db.php'; echo db_schema_file('{driver}');"],
                                    capture_output=True, text=True, cwd=HTML_SITE)
            self.assertEqual(result.returncode, 0, result.stderr)
            committed = (HTML_SITE.parent / "database" / f"student2_exam_portal.{driver}.sql").read_text(encoding="utf-8")
            self.assertEqual(result.stdout, committed,
                             f"database/student2_exam_portal.{driver}.sql is out of date: write it again with "
                             f"(cd html_site && php -r \"require 'site-db.php'; echo db_schema_file('{driver}');\")")
            for table in ("site_students", "site_exams", "site_questions", "site_attempts", "site_messages",
                          "site_registrations", "site_meta", "site_certificates", "site_replies", "site_products", "site_orders", "site_payment_claims"):
                self.assertIn(f"CREATE TABLE IF NOT EXISTS {table} (", committed)
        self.assertIn("ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", committed if driver == "mysql" else
                      (HTML_SITE.parent / "database" / "student2_exam_portal.mysql.sql").read_text(encoding="utf-8"))

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_long_text_fits_mysql_columns(self):
        """A strict MySQL refuses text longer than its column: db_fit cuts it (TEXT 65535 bytes, on a whole letter)."""
        code = r"""require 'site-db.php';
        $r = db_fit('site_notices', ['title' => str_repeat('t', 300), 'body' => str_repeat('আ', 30000)]);
        $a = db_fit('site_attempts', ['answers' => str_repeat('a', 70000), 'name' => str_repeat('ন', 400)]);
        $s = db_fit('site_messages', ['message' => 'short']);
        echo json_encode([mb_strlen($r['title']), strlen($r['body']), mb_check_encoding($r['body'], 'UTF-8'),
                          strlen($a['answers']), mb_strlen($a['name']), $s['message']]);"""
        result = subprocess.run(["php", "-r", code], capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(json.loads(result.stdout), [200, 65535, True, 70000, 301, "short"])

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_paid_exam_one_question_at_a_time_and_retest(self):
        """Exams of the student's board and class; a fee for each attempt (paid by UPI, approved);
        one question at a time with no going back; a retest has the questions in a new order."""
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        script = r"""
        require 'site-layout.php';
        db(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
        db_prepare(db(), false);
        $out = [];
        student_create(['email' => 'mitu@example.test', 'first_name' => 'Mitu', 'last_name' => 'Roy', 'learner_type' => 'school',
                        'board' => 'CBSE', 'class_level' => '10', 'subject' => 'Mathematics', 'chapter' => 'Real Numbers'], 'secret-pass-1');
        $me = student_get('mitu@example.test');
        $out['me'] = [$me['board'], $me['class_level'], $me['subject'], $me['chapter']];
        $exam = exam_save(['title' => 'Real Numbers – Test', 'board' => 'cbse', 'class_level' => 'Class 10', 'subject' => 'Mathematics',
                           'chapter' => 'Real Numbers', 'shuffle' => false, 'shuffle_options' => false, 'lock' => false, 'published' => true] + exam_defaults());
        exam_add_items($exam['id'], [
            ['type' => 'mcq', 'question' => 'Q1', 'options' => ['a', 'b'], 'answer' => 'a'],
            ['type' => 'mcq', 'question' => 'Q2', 'options' => ['a', 'b'], 'answer' => 'b'],
            ['type' => 'fill_blank', 'question' => 'Q3', 'answer' => '7'],
            ['type' => 'true_false', 'question' => 'Q4', 'answer' => 'True']]);
        $tbse = exam_save(['title' => 'TBSE only', 'board' => 'TBSE', 'class_level' => '10', 'published' => true, 'fee_paise' => 0] + exam_defaults());
        exam_add_items($tbse['id'], [['type' => 'true_false', 'question' => 'T', 'answer' => 'True']]);
        $exam = exam_get($exam['id']);
        $out['defaults'] = [exam_defaults()['one_by_one'], exam_defaults()['attempts'], exam_defaults()['fee_paise']];
        $out['fits'] = [exam_fits_student($exam, $me), exam_fits_student(exam_get($tbse['id']), $me)];
        $listed = array_values(array_filter(exams_public($me), function ($e) use ($me) { return exam_public_fits($e, $me); }));
        $out['listed'] = array_map(function ($e) { return [$e['title'], $e['fee'], $e['fee_text']]; }, $listed);
        $out['tbse'] = attempt_start(exam_get($tbse['id']), $me)[1];
        $out['for'] = exam_for_text($exam);

        // The fee: ₹10 until the admin changes it; nothing to pay with: no order.
        $settings = [];
        $out['fee'] = [exam_site_fee_paise($settings), exam_fee_paise($exam, $settings), exam_site_fee_paise(['exam_fee' => '25.5']),
                       exam_fee_paise(['fee_paise' => 0] + $exam, $settings)];
        $out['unpaid'] = attempt_start($exam, $me)[1];
        $out['no_upi'] = exam_fee_start($exam, $me, $settings)[1];
        $settings = ['upi_id' => 'school@okaxis'];
        list($order) = exam_fee_start($exam, $me, $settings);
        $out['order'] = [$order['product_id'], $order['amount_paise'], $order['status'], shop_is_exam_order($order), exam_fee_exam_id($order)];
        $out['same_order'] = exam_fee_start($exam, $me, $settings)[0]['id'] === $order['id'];
        $out['still_unpaid'] = attempt_start($exam, $me)[1];
        db_update('site_orders', ['status' => 'approved'], ['id' => $order['id']]);     // the admin approved the UTR

        // One question at a time.
        list($a, $why) = attempt_start($exam, $me);
        $q = $a['questions'];
        $out['started'] = [$why, $a['order_id'] === $order['id'], $a['one_by_one'], $a['position'], $a['try_number'],
                           array_column($q, 'text')];
        $out['ticket_used'] = exam_fee_ticket($exam, 'mitu@example.test') === null;
        attempt_save_answers($a, [$q[0]['id'] => '0', $q[1]['id'] => '1']);                       // only the question the student is on counts
        $a = attempt_get($a['id']);
        $out['saved'] = [(array) $a['answers'], $a['position']];
        list(, $a) = attempt_step($a, [$q[0]['id'] => '0'], true);                               // Save & next
        list(, $a) = attempt_step($a, [$q[0]['id'] => '1', $q[1]['id'] => '0'], true, true);    // Skip: Q1 cannot change, Q2 stays empty
        list(, $a) = attempt_step($a, [$q[2]['id'] => ' 7 '], true);
        $out['steps'] = [(array) $a['answers'], $a['position']];
        list(, $a) = attempt_step($a, [$q[3]['id'] => '0'], false, false, true);                  // ◀ Previous from Q4: Q4 kept, back to Q3
        $out['back'] = [$a['position'], isset($a['answers'][$q[3]['id']]), $a['answers'][$q[2]['id']] ?? null];
        list(, $a) = attempt_step($a, [], true);                                                   // Save & next, nothing changed: Q3 stays
        $out['back2'] = [$a['position'], $a['answers'][$q[2]['id']] ?? null];
        $done = attempt_finish($a, [$q[0]['id'] => '1', $q[3]['id'] => '0']);                     // Q4 is the one they are on
        $out['marks'] = [$done['correct'], $done['wrong'], $done['unanswered'], $done['score']];

        // A retest: paid again; the first question goes to the end.
        $out['retest_unpaid'] = attempt_start($exam, student_get('mitu@example.test'))[1];
        list($order2) = exam_fee_start($exam, $me, $settings);
        $out['order2'] = [$order2['id'] !== $order['id'], $order2['product_title']];
        db_update('site_orders', ['status' => 'approved'], ['id' => $order2['id']]);
        list($b) = attempt_start($exam, student_get('mitu@example.test'));
        $out['retest'] = [array_column($b['questions'], 'text'), $b['try_number'], $b['answers'], $b['order_id'] === $order2['id']];
        attempt_finish($b, []);
        db_update('site_orders', ['status' => 'approved'], ['id' => exam_fee_start($exam, $me, $settings)[0]['id']]);
        list($c) = attempt_start($exam, student_get('mitu@example.test'));
        $out['retest2'] = array_column($c['questions'], 'text');

        // The student's choice on the exams page.
        $out['alias'] = [exam_same('Maths', 'Mathematics'), exam_same('Class 10', '10'), exam_same('SST', 'Social Science'), exam_same('Maths', 'Science')];
        $out['choice'] = [student_set_choice('mitu@example.test', ['board' => 'TBSE', 'class_level' => '9', 'subject' => 'Science', 'chapter' => 'Light']),
                          student_set_choice('mitu@example.test', ['board' => 'TBSE', 'class_level' => '13', 'subject' => 'Science', 'chapter' => ''], true),
                          student_set_choice('mitu@example.test', ['board' => 'TBSE', 'class_level' => 'Nursery', 'subject' => '', 'chapter' => 'Light'], true, 'Nursery'),
                          (function ($s) { return [$s['board'], $s['class_level'], $s['subject'], $s['chapter']]; })(student_get('mitu@example.test'))];
        $out['emails'] = [shop_unlocks($order), shop_unlocks(['product_id' => 'abc'])];

        // A database of version 9: exams left at one attempt allow any number (each attempt is paid now).
        db_run("UPDATE site_meta SET value = '9' WHERE name = 'schema'");
        db_run('UPDATE site_exams SET attempts_allowed = 1 WHERE id = ?', [$exam['id']]);
        db_run('UPDATE site_exams SET attempts_allowed = 3 WHERE id = ?', [$tbse['id']]);
        db_prepare(db(), false);
        $out['upgrade'] = [db_value("SELECT value FROM site_meta WHERE name = 'schema'"), exam_get($exam['id'])['attempts'], exam_get($tbse['id'])['attempts']];
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
        """
        result = subprocess.run(["php", "-r", script], capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        data = json.loads(result.stdout)
        self.assertEqual(data["me"], ["CBSE", "10", "Mathematics", "Real Numbers"])
        self.assertEqual(data["defaults"], [True, 0, -1])
        self.assertEqual(data["fits"], [True, False])
        self.assertEqual(data["listed"], [["Real Numbers – Test", 1000, "₹10"]])
        self.assertIn("This exam is for TBSE · Class 10 students", data["tbse"])
        self.assertEqual(data["for"], "cbse · Class 10 · Mathematics · Real Numbers")
        self.assertEqual(data["fee"], [1000, 1000, 2550, 0])
        self.assertEqual(data["unpaid"], "pay")
        self.assertIn("not open right now", data["no_upi"])
        self.assertEqual(data["order"][:3], [f"exam:1", 1000, "awaiting_payment"])
        self.assertEqual(data["order"][3:], [True, 1])
        self.assertTrue(data["same_order"])
        self.assertEqual(data["still_unpaid"], "pay")
        self.assertEqual(data["started"], ["", True, True, 0, 1, ["Q1", "Q2", "Q3", "Q4"]])
        self.assertTrue(data["ticket_used"])
        self.assertEqual(len(data["saved"][0]), 1)
        self.assertEqual(data["saved"][1], 0)
        self.assertEqual(list(data["steps"][0].values()), [0, "7"])
        self.assertEqual(data["back"][:2], [2, True])                       # Previous: one question back, the answer kept
        self.assertIsNotNone(data["back"][2])
        self.assertEqual(data["back2"], [3, data["back"][2]])
        self.assertEqual(data["steps"][1], 3)
        self.assertEqual(data["marks"], [3, 0, 1, 3.0])  # Q1, Q3, Q4 right; Q2 skipped; Q1 could not be changed at the end
        self.assertEqual(data["retest_unpaid"], "pay")
        self.assertEqual(data["order2"], [True, "Exam fee – Real Numbers – Test (retest 1)"])
        self.assertEqual(data["retest"][0], ["Q2", "Q3", "Q4", "Q1"])  # the first question goes last
        self.assertEqual(data["retest"][1:], [2, [], True])
        self.assertEqual(data["retest2"], ["Q3", "Q4", "Q1", "Q2"])
        self.assertEqual(data["alias"], [True, True, True, False])
        self.assertEqual(data["choice"], [{"subject": "Science", "chapter": "Light"},                        # the exams page: subject and chapter only
                                          {"board": "TBSE", "class_level": "", "subject": "Science", "chapter": ""},   # My class: class 13 is no class
                                          {"board": "TBSE", "class_level": "Nursery", "subject": "", "chapter": ""},   # an old class kept; no chapter without a subject
                                          ["TBSE", "Nursery", "", ""]])
        self.assertEqual(data["emails"], ["the exam", "the download"])
        self.assertEqual(data["upgrade"], ["21", 0, 3])

    def test_no_locked_aggregates(self):
        """PostgreSQL refuses SELECT MAX(…) … FOR UPDATE (making a group failed there): lock a row, not an aggregate."""
        for path in HTML_SITE.glob("*.php"):
            for line in path.read_text(encoding="utf-8").splitlines():
                if "db_for_update" in line:
                    self.assertNotRegex(line, r"(?i)\b(MAX|MIN|COUNT|SUM|AVG)\s*\(|\bDISTINCT\b|\bGROUP BY\b", f"{path.name}: {line.strip()}")

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_full_mysql_database_file(self):
        """database/student2_exam_portal_full.mysql.sql: every table with notes; and the admin's "Download the database"."""
        result = subprocess.run(["php", "-r", "require 'db-export.php'; echo db_mysql_export_text();"],
                                capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stderr)
        committed = (HTML_SITE.parent / "database" / "student2_exam_portal_full.mysql.sql").read_text(encoding="utf-8")
        self.assertEqual(result.stdout, committed,
                         "database/student2_exam_portal_full.mysql.sql is out of date: write it again with "
                         "(cd html_site && php -r \"require 'db-export.php'; echo db_mysql_export_text();\")")
        for table in ("site_meta", "site_students", "site_exams", "site_questions", "site_attempts", "site_messages",
                      "site_registrations", "site_certificates", "site_replies", "site_products", "site_orders", "site_payment_claims"):
            self.assertIn(f"CREATE TABLE IF NOT EXISTS `{table}` (", committed)
        self.assertIn("INSERT IGNORE INTO `site_meta` (`name`, `value`) VALUES\n('schema', ", committed)
        self.assertIn("FOREIGN KEY (exam_id) REFERENCES site_exams (id) ON DELETE CASCADE", committed)
        self.assertIn("COMMENT 'The 12-digit UPI reference number the buyer sent'", committed)
        self.assertNotIn("DROP ", committed)                      # importing never removes anything
        # Every column has the same type as in the tables the website makes by itself.
        schema = (HTML_SITE.parent / "database" / "student2_exam_portal.mysql.sql").read_text(encoding="utf-8")
        columns = 0
        for line in schema.splitlines():
            m = re.match(r"  (\w+) (.+?),?$", line)
            if m and m.group(1) not in ("PRIMARY", "KEY", "FOREIGN"):
                self.assertIn(f"  `{m.group(1)}` {m.group(2)}", committed)
                columns += 1
        self.assertGreater(columns, 150)

        # The admin's download: the rows of the database now, written so that MySQL reads them back unchanged.
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        script = r"""
require 'db-export.php';
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
db($pdo);
db_prepare($pdo, false);
$fill = function ($table, $row) {
    foreach (db_tables()[$table]['columns'] as $c => $type) {
        if (!array_key_exists($c, $row)) {
            $row[$c] = strpos($type, 'NOT NULL') === false ? null : (preg_match('/^(INTEGER|BIGINT|SMALLINT|DECIMAL)/', $type) ? 0 : '');
        }
    }
    return $row;
};
db_insert('site_students', $fill('site_students', ['email' => 'a@example.com', 'first_name' => "O'Neil \\ \"x\"\nline2\0end",
    'last_name' => 'हिंदी ₹49', 'created_at' => '2026-12-01 10:00:00']));
db_insert('site_exams', $fill('site_exams', ['id' => 7, 'title' => 'Maths', 'negative_marks' => 0.25, 'created_at' => '2026-12-01 10:00:00']));
for ($i = 0; $i < 150; $i++) {
    db_insert('site_questions', $fill('site_questions', ['exam_id' => 7, 'id' => "q$i", 'sort_order' => $i, 'question' => "Q$i"]));
}
db_insert('site_orders', $fill('site_orders', ['id' => str_repeat('ab', 12), 'amount_paise' => 4900, 'status' => 'submitted',
    'utr' => '412345678901', 'created_at' => '2026-12-01 10:00:00', 'admin_mail' => 'sent']));
$out = '';
$parts = 0;
$rows = db_mysql_export($pdo, function ($s) use (&$out, &$parts) { $out .= $s; $parts++; });
echo json_encode(['rows' => $rows, 'parts' => $parts, 'sql' => $out]);
"""
        result = subprocess.run(["php", "-r", script], capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stderr + result.stdout)
        data = json.loads(result.stdout)
        sql = data["sql"]
        self.assertEqual(data["rows"], 2 + 1 + 1 + 150 + 1)          # meta (schema, created), student, exam, questions, order
        self.assertIn("A FULL BACKUP", sql)
        self.assertIn("--   site_questions       The questions of each exam. [150 rows]", sql)
        self.assertEqual(sql.count("INSERT IGNORE INTO `site_questions`"), 2)   # at most 100 rows in one INSERT
        self.assertIn(r"""('a@example.com', 'O\'Neil \\ "x"\nline2\0end', 'हिंदी ₹49', """, sql)
        self.assertIn("(7, 'Maths', ", sql)
        self.assertIn("4900, 'submitted', '412345678901', '', '', NULL, ", sql)
        self.assertTrue(sql.rstrip().endswith("-- End of file (155 rows)."))
        self.assertGreater(data["parts"], 20)                         # written piece by piece, never all at once
        admin = (HTML_SITE / "admin.php").read_text(encoding="utf-8")
        self.assertIn("admin.php?download=database", admin)
        self.assertLess(admin.index("if ($signedIn && ($_GET['download'] ?? '') === 'database' && admin_can('owner'))"), admin.index("db_mysql_download();"))

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_exams_and_forms_in_a_database(self):
        """Accounts, an exam, an attempt, its marks and a contact message, in an SQLite database in memory."""
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        script = r"""
        require 'exam-store.php';
        db(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
        db_prepare(db(), false);
        $out = [];
        $fields = ['email' => 'rina@example.test', 'first_name' => 'Rina', 'last_name' => 'Das', 'phone' => '', 'learner_type' => 'school',
                   'board' => 'WBBSE', 'class_level' => '9', 'institution' => '', 'guardian_email' => ''];
        $out['create'] = [student_create($fields, 'secret-pass-1'), student_create($fields, 'other-pass-2')];
        $out['login'] = [(bool) student_check_password('RINA@example.test', 'secret-pass-1'), student_check_password('rina@example.test', 'nope')];
        $exam = exam_save(['title' => 'Science – Test 1', 'duration' => 5, 'shuffle' => false, 'shuffle_options' => false, 'negative' => 0.25,
                           'attempts' => 1, 'fee_paise' => 0, 'one_by_one' => false] + exam_defaults());
        $out['added'] = exam_add_items($exam['id'], [
            ['type' => 'mcq', 'question' => '2 + 2 = ?', 'options' => ['3', '4', '5'], 'answer' => 'b'],
            ['type' => 'true_false', 'question' => 'The Sun is a star.', 'answer' => 'True'],
            ['type' => 'fill_blank', 'question' => 'Water boils at ____ °C.', 'answer' => '100'],
            ['type' => 'mcq', 'question' => 'Only one option', 'options' => ['x'], 'answer' => 'a', 'number' => 9]]);
        exam_change($exam['id'], function ($e) { $e['published'] = true; return $e; });
        $second = exam_save(['title' => 'Deleted'] + exam_defaults());
        exam_delete($second['id']);
        $out['ids'] = [$exam['id'], $second['id'], exam_save(['title' => 'Third'] + exam_defaults())['id'], count(exams_all())];
        $exam = exam_get($exam['id']);
        list($attempt, $why) = attempt_start($exam, student_get('rina@example.test'));
        $q = $attempt['questions'];
        $out['open'] = student_get('rina@example.test')['open'];
        $out['saved'] = attempt_save_answers($attempt, [$q[0]['id'] => '1', $q[1]['id'] => '1']);
        $done = attempt_finish(attempt_get($attempt['id']), [$q[2]['id'] => ' 100 ']);
        $out['marks'] = [$done['score'], $done['total'], $done['correct'], $done['wrong'], $done['percent'], $done['passed']];
        $r = results_for('rina@example.test', $exam['id']);
        $out['result'] = [count($r), $r[0]['Score'], $r[0]['Out of'], $r[0]['Percent'], $r[0]['Result'], $r[0]['Exam']];
        $out['again'] = attempt_start($exam, student_get('rina@example.test'))[1];
        $out['open_after'] = student_get('rina@example.test')['open'];
        form_save('messages', ['2026-01-02 10:00:00', 'Asha', 'asha@example.test', '', 'Help', '=1+1 is two']);
        form_save('messages', ['2026-01-02 10:05:00', 'Bikash', 'b@example.test', '', 'Help', 'Second']);
        $rows = form_rows('messages');
        form_mark_answered($rows[1]['id'], true);
        form_row_delete('messages', $rows[0]['id']);
        $out['messages'] = array_map(function ($m) { return [$m['c'][1], $m['c'][5], $m['answered']]; }, form_rows('messages'));
        ob_start();
        form_csv_download('messages');
        $out['csv'] = ob_get_clean();
        $out['deleted'] = [result_delete($attempt['id']), count(results_all())];
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
        """
        result = subprocess.run(["php", "-r", script], capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        import json
        data = json.loads(result.stdout)
        self.assertEqual(data["create"], ["", "exists"])
        self.assertEqual(data["login"], [True, None])
        self.assertEqual(data["added"], [3, [[9, "a multiple choice question needs 2 to 6 options"]]])
        self.assertEqual(data["ids"], [1, 2, 3, 2])  # the id of a deleted exam is not used again
        self.assertEqual(list(data["open"].keys()), ["1"])
        self.assertTrue(data["saved"])
        self.assertEqual(data["marks"], [1.75, 3, 2, 1, 58.3, True])  # 2 right, 1 wrong (−0.25)
        self.assertEqual(data["result"], [1, "1.75", "3", "58.3", "Passed", "Science – Test 1"])
        self.assertEqual(data["again"], "You have already taken this exam.")
        self.assertEqual(data["open_after"], [])
        self.assertEqual(data["messages"], [["Asha", "=1+1 is two", True]])
        self.assertIn("\"'=1+1 is two\"", data["csv"])  # a spreadsheet does not run it as a formula
        self.assertEqual(data["deleted"], [True, 0])

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_full_screen_exam_counts_each_time_out(self):
        """Full-screen exams: each time out counts once; at the exam's limit it is sent with the answers given."""
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        script = r"""
        require 'exam-store.php';
        db(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
        db_prepare(db(), false);
        $out = [];
        $student = function ($email) {
            student_create(['email' => $email, 'first_name' => 'S', 'last_name' => 'T', 'phone' => '', 'learner_type' => 'school',
                            'board' => '', 'class_level' => '9', 'institution' => '', 'guardian_email' => ''], 'secret-pass-1');
            return student_get($email);
        };
        $make = function ($fields) {
            $e = exam_save($fields + ['title' => 'T', 'shuffle' => false, 'shuffle_options' => false, 'fee_paise' => 0, 'one_by_one' => false] + exam_defaults());
            exam_add_items($e['id'], [['type' => 'mcq', 'question' => '2 + 2 = ?', 'options' => ['3', '4'], 'answer' => 'b'],
                                      ['type' => 'true_false', 'question' => 'The Sun is a star.', 'answer' => 'True']]);
            exam_change($e['id'], function ($x) { $x['published'] = true; return $x; });
            return exam_get($e['id']);
        };
        $exam = $make([]);
        $out['defaults'] = [$exam['lock'], $exam['lock_limit']];
        list($a) = attempt_start($exam, $student('a@example.test'));
        $q = $a['questions'];
        $steps = [['left', 'fs'], ['in', ''], ['left', 'fs'], ['left', 'tab'], ['left', 'win'], ['reopen', ''], ['in', ''], ['left', 'nope'],
                  ['in', ''], ['reopen', ''], ['in', '']];
        $out['steps'] = [];
        foreach ($steps as list($event, $why)) {
            list($a, $done) = attempt_lock_event(attempt_get($a['id']), $event, $why);
            $out['steps'][] = $a['leaves'] . ($done ? 'D' : '');
        }
        attempt_save_answers($a, [$q[0]['id'] => '1']);
        list($a, $done) = attempt_lock_event(attempt_get($a['id']), 'left', 'win', [$q[1]['id'] => '0']);
        $out['sent'] = [$done, $a['status'], $a['leaves'], $a['correct'], $a['note']];
        $out['log'] = array_map(function ($l) { return $l[1]; }, attempt_lock_log($a));
        list($a2, $done2) = attempt_lock_event($a, 'left', 'fs');
        $out['after'] = [$done2, $a2['leaves']];
        // Limit 0: only counted, never sent. Full screen cannot be turned off any more: an old "off" still runs in full screen.
        list($b) = attempt_start($make(['lock_limit' => 0]), $student('b@example.test'));
        attempt_lock_event($b, 'in');
        foreach ([1, 2, 3, 4, 5] as $i) {
            attempt_lock_event(attempt_get($b['id']), 'left', 'tab');
            attempt_lock_event(attempt_get($b['id']), 'in');
        }
        $b = attempt_finish(attempt_get($b['id']));
        $out['nolimit'] = [$b['status'], $b['leaves'], $b['note']];
        list($c) = attempt_start($make(['lock' => false]), $student('c@example.test'));
        attempt_lock_event($c, 'in');
        list($c, $doneC) = attempt_lock_event(attempt_get($c['id']), 'left', 'fs');
        $out['off'] = [$c['lock'], $c['leaves'], $doneC];
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
        """
        result = subprocess.run(["php", "-r", script], capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        data = json.loads(result.stdout)
        self.assertEqual(data["defaults"], [True, 3])
        # not started yet; in; out (1); the same time out (tab, window, page again); back; unknown reason; back; page again (2); back
        self.assertEqual(data["steps"], ["0", "0", "1", "1", "1", "1", "1", "1", "1", "2", "2"])
        self.assertEqual(data["sent"], [True, "done", 3, 2, "sent by itself: too many times out of the exam; left the exam 3 times"])
        self.assertEqual(data["log"], ["started in full screen", "left full screen", "came back to the exam", "opened the exam page again",
                                       "came back to the exam", "clicked outside the exam window"])
        self.assertEqual(data["after"], [True, 3])
        self.assertEqual(data["nolimit"], ["done", 5, "left the exam 5 times"])
        self.assertEqual(data["off"], [True, 1, False])
        page = (HTML_SITE / "exam.php").read_text(encoding="utf-8")
        # Opening the exam page again counts on the server, before the questions are drawn.
        self.assertLess(page.index("attempt_lock_event($attempt, 'reopen')"), page.index("data-exam-form"))
        self.assertIn("exam-locked exam-away", page)   # the questions are hidden until the page is in full screen
        script_js = (HTML_SITE / "assets" / "site.js").read_text(encoding="utf-8")
        for needed in ["requestFullscreen", "fullscreenchange", "visibilitychange", "navigator.keyboard.lock", '"contextmenu"']:
            self.assertIn(needed, script_js)
        # No going back until the exam is sent: a history step that keeps the student on the page, the back keys and
        # mouse buttons held back, and leaving any other way asks first.
        for needed in ['history.pushState({ examGuard: 1 }', 'window.addEventListener("popstate"', 'k === "browserback"',
                       '(e.altKey && (k === "arrowleft"', 'e.button === 3 || e.button === 4',
                       'if (!submitting) { e.preventDefault(); e.returnValue = ""; }']:
            self.assertIn(needed, script_js)
        self.assertIn("No going back:", page)
        self.assertIn("The Back button is turned off until you press", page)
        admin = (HTML_SITE / "admin-exams.php").read_text(encoding="utf-8")
        self.assertIn("$exam['lock'] = true;", admin)
        self.assertNotIn("$check('lock'", admin)

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_certificates_and_ai_replies(self):
        """Certificates (made by hand and for a passed exam) and the AI's replies to messages, in SQLite in memory."""
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        script = r"""
        require 'reply-store.php';
        db(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
        db_prepare(db(), false);
        $out = [];
        $opts = cert_options([]);
        $out['opts'] = [$opts['title'], $opts['signer_role'], $opts['design'], $opts['auto'], cert_options(['cert_auto' => '0', 'cert_design' => 'nope'])['auto'],
                        cert_options(['cert_design' => 'nope'])['design']];
        $out['clean'] = [cert_code_clean('sco 7k3m q9xp'), cert_code_clean('SCO7K3MQ9XP'), cert_code_clean('7K3M-Q9XP'),
                         cert_code_clean('SCO-0O00-1I11'), cert_code_clean('SCO-ABC'), cert_code_clean('')];
        $out['newcode'] = (bool) preg_match('/^SCO-[' . CERT_ALPHABET . ']{4}-[' . CERT_ALPHABET . ']{4}$/', cert_new_code());
        $out['bad'] = [cert_clean_fields(['name' => ''], $opts)[1], cert_clean_fields(['name' => 'A', 'email' => 'x@'], $opts)[1],
                       cert_clean_fields(['name' => 'A', 'issued_on' => '2026-02-30'], $opts)[1]];
        list($f) = cert_clean_fields(['name' => '<b>Priya</b>', 'email' => 'Priya@Example.test', 'course' => 'Science', 'issued_on' => '2026-12-01'], $opts);
        $code = cert_create($f);
        $c = cert_get(strtolower(str_replace('-', ' ', $code)));
        $out['made'] = [$c['code'] === $code, $c['email'], $c['title'], count(certs_for_email('priya@example.test'))];
        $html = cert_render($c, $opts);
        $out['render'] = [strpos($html, '&lt;b&gt;Priya&lt;/b&gt;') !== false, strpos($html, '<b>Priya') === false, strpos($html, $code) !== false,
                          strpos($html, 'CANCELLED') !== false];
        cert_set_revoked($code, true);
        $out['revoked'] = [cert_get($code)['revoked'], count(certs_for_email('priya@example.test')), strpos(cert_render(cert_get($code), $opts), 'CANCELLED') !== false];
        cert_delete($code);
        $out['deleted'] = [cert_get($code), count(certs_all())];
        $maths = exam_save(['title' => 'Maths 1', 'subject' => 'Maths', 'class_level' => '8', 'chapter' => 'Fractions'] + exam_defaults());
        $attempt = ['id' => 'a1', 'status' => 'done', 'passed' => true, 'name' => 'Rina Das', 'email' => 'rina@example.test', 'exam_title' => 'Maths 1',
                    'exam_id' => $maths['id'], 'percent' => 72.5, 'score' => 7.25, 'total' => 10, 'submitted' => strtotime('2026-11-20 10:00:00')];
        $first = cert_issue_for_attempt($attempt, $opts);
        $again = cert_issue_for_attempt($attempt, $opts);
        $fresh = cert_get($first[0]);
        $out['details'] = [$fresh['class_level'], $fresh['subject'], $fresh['chapter'], $fresh['marks'], $fresh['percent'], $fresh['message'], $fresh['ai_name']];
        $out['attempt'] = [$first[1], $again[1], $first[0] === $again[0], $fresh['score'], $fresh['course'], $fresh['issued_on'], $fresh['exam_id'] === $maths['id'],
                           cert_codes_by_attempt() === ['a1' => $first[0]], cert_issue_for_attempt(['passed' => false] + $attempt, $opts)];
        $out['reply'] = [reply_mode([]), reply_mode(['reply_mode' => 'auto']), reply_mode(['reply_mode' => 'weird']), reply_signature([]),
                         reply_signature(['reply_signature' => 'Help desk']), reply_schema()['required'], in_array('payment', REPLY_ALWAYS_CHECK, true),
                         reply_first_email('nope, a@example.test; b@example.test')];
        $facts = reply_facts(['reply_notes' => 'Fees are 50 rupees.']);
        $out['facts'] = [strpos($facts, 'Fees are 50 rupees.') !== false, strpos($facts, 'certificate') !== false,
                         strpos(reply_facts(['cert_auto' => '0']), 'Certificates are given by the team.') !== false];
        $mid = form_save('messages', ['2026-01-02 10:00:00', 'Asha', 'asha@example.test', '', 'Help', "Line one\nLine two"]);
        $d1 = reply_save_draft($mid, ['need' => 'Help', 'category' => 'exam', 'subject' => 'Re: Help', 'body' => 'Hi']);
        $d2 = reply_save_draft($mid, ['need' => 'Help', 'category' => 'payment', 'needs_human' => true, 'subject' => 'Re: Help', 'body' => 'Hello']);
        $draft = reply_draft_of($mid);
        $out['drafts'] = [$draft['id'] === $d2, $draft['needs_human'], count(replies_by_message()[$mid]), reply_get($d1)];
        $msg = reply_message($mid);
        $out['email'] = reply_email_text($msg, "Dear Asha,\n\nThanks.\n");
        $out['schema'] = db_counts()['site_certificates'] ?? null;
        $out['percent'] = [cert_percent_text('92.50'), cert_percent_text('92.5 %'), cert_percent_text('abc'), cert_percent_text('120')];
        $out['plain'] = cert_plain_message(['percent' => '96%', 'subject' => 'Science', 'chapter' => 'Light']);
        $out['noai'] = cert_ai_wording([], ['name' => 'A'])[2];
        $html = cert_render(['code' => 'SCO-7K3M-Q9XP', 'name' => 'Rina', 'title' => 'Certificate of Merit', 'line' => '', 'course' => 'Test', 'score' => 'Grade A',
                             'issued_on' => '2026-12-01', 'design' => 'classic', 'signer' => '', 'signer_role' => 'Director', 'revoked' => false,
                             'class_level' => 'Class 10', 'subject' => 'Science', 'chapter' => 'Light', 'marks' => '46 / 50', 'percent' => '92%', 'message' => 'Well done!'], $opts);
        $old = cert_render(['code' => 'SCO-7K3M-Q9XP', 'name' => 'Rina', 'title' => 'Certificate of Merit', 'line' => '', 'course' => '', 'score' => 'Grade A',
                            'issued_on' => '2026-12-01', 'design' => 'classic', 'signer' => '', 'signer_role' => 'Director', 'revoked' => false,
                            'class_level' => '', 'subject' => '', 'chapter' => '', 'marks' => '', 'percent' => '', 'message' => ''], $opts);
        $out['render2'] = [strpos($html, 'src="assets/cert-logo.webp"') !== false, strpos($html, 'of Class 10<') !== false,
                           strpos($html, '<dt>Chapter</dt><dd>Light</dd>') !== false, strpos($html, '<dt>Percentage</dt><dd>92%</dd>') !== false,
                           strpos($html, 'Grade A') === false, strpos($html, 'Well done!') !== false, strpos($old, '<dt>Score</dt><dd>Grade A</dd>') !== false];
        // A database made by the version before (schema 2) gets the new columns, and keeps its rows.
        $pdo = db();
        foreach (['class_level', 'subject', 'chapter', 'marks', 'percent', 'message', 'ai_name'] as $col) {
            $pdo->exec("ALTER TABLE site_certificates DROP COLUMN $col");
        }
        $pdo->exec('ALTER TABLE site_exams DROP COLUMN chapter');
        db_meta_set('schema', '2', $pdo);
        db_prepare($pdo, false);
        $out['upgrade'] = [db_meta('schema', $pdo), in_array('message', db_columns_of($pdo, 'site_certificates'), true),
                           in_array('chapter', db_columns_of($pdo, 'site_exams'), true), count(certs_all()), exam_get($maths['id'])['chapter']];
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
        """
        result = subprocess.run(["php", "-r", script], capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        import json
        data = json.loads(result.stdout)
        self.assertEqual(data["opts"], ["Certificate of Achievement", "Director", "ai", True, False, "ai"])   # the AI chooses the design
        # A number typed loosely is still found; 0/O and 1/I are never in a number.
        self.assertEqual(data["clean"], ["SCO-7K3M-Q9XP"] * 3 + ["", "", ""])
        self.assertTrue(data["newcode"])
        self.assertEqual(data["bad"], ["Please write the name to put on the certificate.",
                                       "The email address is not valid (leave it empty if the person has none).",
                                       "Please choose the date of the certificate."])
        self.assertEqual(data["made"], [True, "priya@example.test", "Certificate of Achievement", 1])
        self.assertEqual(data["render"], [True, True, True, False])      # the name is escaped
        self.assertEqual(data["revoked"], [True, 0, True])               # cancelled: hidden from the student, marked CANCELLED
        self.assertEqual(data["deleted"], [None, 0])
        self.assertEqual(data["details"], ["8", "Maths", "Fractions", "7.25 / 10", "72.5%",
                                           "For a very good performance in Fractions, Maths, scoring 72.5%. Keep learning and keep shining!", ""])
        self.assertEqual(data["attempt"], [True, False, True, "72.5% (7.25 / 10 marks)", "Maths 1", "2026-11-20", True, True,
                                           [None, False]])               # one certificate per passed attempt; none when failed
        self.assertEqual(data["reply"], ["draft", "auto", "draft", "Team Student Cart Online", "Help desk",
                                         ["need", "category", "needs_human", "subject", "reply"], True, "a@example.test"])
        self.assertEqual(data["facts"], [True, True, True])
        self.assertEqual(data["drafts"], [True, True, 1, None])          # one draft per message
        self.assertEqual(data["email"], "Dear Asha,\n\nThanks.\n\n--\nYou wrote on 2026-01-02 10:00:00:\n> Line one\n> Line two\n")
        self.assertEqual(data["schema"], 1)
        self.assertEqual(data["percent"], ["92.5%", "92.5%", "", ""])
        self.assertEqual(data["plain"], "For an outstanding performance in Light, Science, scoring 96%. Keep learning and keep shining!")
        self.assertEqual(data["noai"], "no AI key")
        self.assertEqual(data["render2"], [True, True, True, True, True, True, True])   # logo, class, details; the grade only on older ones
        self.assertEqual(data["upgrade"], ["21", True, True, 1, ""])
        self.assertTrue((HTML_SITE / "assets" / "cert-logo.webp").read_bytes()[8:12] == b"WEBP")

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_certificates_are_made_at_once_and_the_logo(self):
        """A certificate is made at once (the AI words it after the page is sent); the title follows the score; logo helpers."""
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        script = r"""
        require 'reply-store.php';
        db(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
        db_prepare(db(), false);
        $out = [];
        $opts = cert_options([]);
        $base = ['status' => 'done', 'passed' => true, 'name' => 'Rina', 'email' => 'rina@example.test', 'exam_title' => 'Mock Test', 'exam_id' => '',
                 'score' => 9, 'total' => 10, 'submitted' => strtotime('2026-11-20 10:00:00')];
        $titles = [];
        foreach ([95, 80, 60] as $i => $p) {
            list($code) = cert_issue_for_attempt(['id' => "t$i", 'percent' => $p] + $base, $opts, []);
            $titles[] = cert_get($code)['title'];
            $designs[] = cert_get($code)['design'];
        }
        list($code) = cert_issue_for_attempt(['id' => 'chosen', 'percent' => 95] + $base, cert_options(['cert_title' => 'Certificate of Participation']), []);
        $titles[] = cert_get($code)['title'];
        $out['titles'] = $titles;
        $out['designs'] = $designs;
        $out['pick'] = [cert_pick_design(['subject' => 'Science', 'percent' => '70%']), cert_pick_design(['subject' => 'Bengali', 'percent' => '80%']),
                        cert_pick_design(['course' => 'Maths quiz', 'percent' => '62%']), cert_pick_design(['subject' => 'Science', 'percent' => '95%']),
                        array_keys(CERT_DESIGN_HINTS) === array_keys(CERT_DESIGNS), cert_clean_fields(['name' => 'A', 'design' => 'ai', 'subject' => 'History'], $opts)[0]['design'],
                        !empty(cert_clean_fields(['name' => 'A', 'design' => 'ai'], $opts)[0]['ai_design']), empty(cert_clean_fields(['name' => 'A', 'design' => 'gold'], $opts)[0]['ai_design']),
                        strpos(cert_render(['design' => 'royal'] + cert_get($code), $opts), 'class="cert-art"') !== false,
                        strpos(cert_render(['design' => 'classic'] + cert_get($code), $opts), 'class="cert-art"') === false];
        $out['nokey'] = [cert_word_later([], ['SCO-AAAA-AAAA' => null]), cert_word_later(['gemini_key' => 'x'], []), $GLOBALS['site_after_jobs'] ?? []];
        $out['logo'] = [site_logo_name(['site_logo' => '../../etc/passwd']), site_logo_name(['site_logo' => 'abc.php']), site_logo_url([]),
                        strpos(site_logo_html(['site_name' => 'My <School>']), '<svg') === 0,
                        strpos(site_logo_html(['site_name' => 'My <School>']), '<span>My &lt;School&gt;</span>') !== false,
                        site_picture_type(__DIR__ . '/assets/cert-logo.webp'), site_picture_type(__FILE__ ?: 'index.html'),
                        cert_options([])['logo'], cert_options(['site_logo_cert' => '0'])['logo']];
        site_after_response(function () { echo "|job ran"; });
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
        """
        result = subprocess.run(["php", "-r", script], capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        import json
        body, _, after = result.stdout.partition("|")
        self.assertEqual(after, "job ran")                                     # jobs run once the page is sent
        data = json.loads(body)
        self.assertEqual(data["titles"], ["Certificate of Excellence", "Certificate of Merit", "Certificate of Achievement",
                                          "Certificate of Participation"])   # by the score, unless the admin chose a title
        self.assertEqual(data["designs"], ["gold", "elegant", "classic"])      # "the AI chooses": a quick choice at once
        self.assertEqual(data["pick"], ["green", "royal", "modern", "gold", True, "royal", True, True, True, True])
        self.assertEqual(data["nokey"], [False, False, []])                    # no AI key: nothing waits
        self.assertEqual(data["logo"], ["", "", "", True, True, "image/webp", "", "", ""])
        logo = (HTML_SITE / "logo.php").read_text(encoding="utf-8")
        self.assertIn("nosniff", logo)
        self.assertIn("site_logo_path(", logo)
        tools = (HTML_SITE / "admin-tools.php").read_text(encoding="utf-8")
        self.assertIn("'logo'", tools)
        self.assertIn("'site_logo_cert'", tools)
        site_js = (HTML_SITE / "assets" / "site.js").read_text(encoding="utf-8")
        self.assertIn('logo: ""', site_js)
        admin = (HTML_SITE / "admin.php").read_text(encoding="utf-8")
        self.assertIn('id="logo"', admin)
        self.assertIn('enctype="multipart/form-data"', admin)
        self.assertIn("save_logo", admin)
        extras = (HTML_SITE / "admin-extras.php").read_text(encoding="utf-8")
        self.assertIn("cert_word_later($settings, $new, CERT_AI_BATCH_SECONDS)", extras)
        self.assertIn("CERT_DESIGN_CHOICES", extras)
        cert_page = (HTML_SITE / "certificate.php").read_text(encoding="utf-8")
        self.assertIn("data-cert-wait", cert_page)
        self.assertIn("$_GET['ready']", cert_page)
        self.assertIn("[data-cert-wait]", site_js)

    def test_hero_picture_slides_fill_the_hero(self):
        """A hero slide with a picture covers the whole hero (one screen high) on phones and computers."""
        index = (HTML_SITE / "index.html").read_text(encoding="utf-8")
        js = (HTML_SITE / "assets" / "site.js").read_text(encoding="utf-8")
        store = (HTML_SITE / "slides-store.php").read_text(encoding="utf-8")
        admin = (HTML_SITE / "admin-slides.php").read_text(encoding="utf-8")
        self.assertIn(".ex-slide-full { position:absolute; inset:0;", index)
        self.assertIn("min-height:calc(100svh - var(--hdr, 64px) + var(--under))", index)
        self.assertIn(".ex-hero.has-pics .ex-mock { display:none; }", index)
        self.assertIn('el("div", "ex-slide ex-slide-full" + (fill ? " is-fill" : ""))', js)
        self.assertIn("startHero(Array.isArray(data.hero) ? data.hero : [], data.hero_fit, !!data.managed)", js)
        self.assertIn("'hero_fit' => slides_fit($settings)", store)
        self.assertIn("'slides_fit'", admin)
        self.assertIn("'slides_fit'", (HTML_SITE / "admin-tools.php").read_text(encoding="utf-8"))

    def test_admin_uploads_resume_and_adapt(self):
        """Big uploads: parts that grow and shrink, retries on a lost part, and carrying on after a break."""
        js = (HTML_SITE / "assets" / "admin-shop.js").read_text(encoding="utf-8")
        shop = (HTML_SITE / "admin-shop.php").read_text(encoding="utf-8")
        for needle in ("var PARALLEL = 4;", "STALL_MS", 'ask: "1"', '"tooBig"', "navigator.wakeLock", 'REMEMBER = "sco-upload:"'):
            self.assertIn(needle, js)
        self.assertIn("function admin_shop_chunk_status($dir, $upload, $total)", shop)
        self.assertIn("'retry' => true", shop)
        self.assertIn("admin_chunk_bytes(ADMIN_BIG_CHUNK_MAX)", shop)
        self.assertIn("admin_chunk_bytes(ADMIN_BIG_CHUNK_MAX)", (HTML_SITE / "admin-portal.php").read_text(encoding="utf-8"))

    def test_admin_uploads_never_stop_half_way(self):
        """Once started, an upload keeps trying until the file is in, and the page cannot be left meanwhile."""
        js = (HTML_SITE / "assets" / "admin-shop.js").read_text(encoding="utf-8")
        shop = (HTML_SITE / "admin-shop.php").read_text(encoding="utf-8")
        self.assertNotIn("PART_TRIES", js)                       # no limit on tries for a lost connection
        for needle in ('"restart"', "e.again", "function nap(ms)", 'addEventListener("popstate"', "history.pushState",
                       "data-upload-banner", "still uploading", "broke off"):
            self.assertIn(needle, js)
        self.assertIn("'restart' => true", shop)

    def test_attack_round_fixes(self):
        """A forged session cookie starts a new session quietly; a missing refund is refused before it is read; HSTS on https."""
        layout = (HTML_SITE / "site-layout.php").read_text(encoding="utf-8")
        self.assertIn("function site_session_cookie_check($name)", layout)
        self.assertIn("site_session_cookie_check('sco_student');", layout)
        self.assertIn("site_session_cookie_check('sco_admin');", (HTML_SITE / "admin.php").read_text(encoding="utf-8"))
        self.assertIn("site_session_cookie_check('sco_parent');", (HTML_SITE / "parent.php").read_text(encoding="utf-8"))
        refund = (HTML_SITE / "refund-store.php").read_text(encoding="utf-8")
        start = refund.index("function refund_manual_done(")
        body = refund[start:start + 400]
        self.assertLess(body.index("if (!$refund"), body.index("shop_order($refund['order_id'])"))
        self.assertIn("Strict-Transport-Security", (HTML_SITE / ".htaccess").read_text(encoding="utf-8"))

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_big_uploaded_pictures_are_sent_small(self):
        """A 2 MB logo or hero photo is sent as a small copy (made once, kept privately); QR codes and screenshots stay whole."""
        check = subprocess.run(["php", "-r", "exit(function_exists('imagecreatetruecolor') ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no GD")
        import json
        import tempfile
        with tempfile.TemporaryDirectory() as tmp:
            site = Path(tmp) / "public_html"
            shutil.copytree(HTML_SITE, site, ignore=shutil.ignore_patterns("contact-messages", "contact-settings.php"))
            script = r"""
            require 'contact-storage.php';
            $dir = sys_get_temp_dir() . '/pics-' . getmypid(); @mkdir($dir);
            $noise = function ($w, $h, $alpha) {
                $im = imagecreatetruecolor($w, $h);
                imagealphablending($im, false); imagesavealpha($im, true);
                for ($y = 0; $y < $h; $y += 2) for ($x = 0; $x < $w; $x += 2) {
                    imagefilledrectangle($im, $x, $y, $x + 1, $y + 1, imagecolorallocatealpha($im, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255), $alpha && $x < 20 ? 127 : 0));
                }
                return $im;
            };
            imagepng($noise(1254, 1254, false), "$dir/logo.png");
            imagepng($noise(1200, 800, true), "$dir/clear.png");
            imagejpeg($noise(3000, 2000, false), "$dir/photo.jpg", 95);
            imagepng($noise(40, 40, false), "$dir/tiny.png");
            $out = [];
            foreach (['logo.png' => 256, 'clear.png' => 256, 'photo.jpg' => 1600, 'tiny.png' => 256] as $f => $max) {
                $p = "$dir/$f"; $s = site_picture_small($p, $max); $again = site_picture_small($p, $max);
                $i = getimagesize($s);
                $out[$f] = ['same' => $s === $p, 'again' => $again === $s, 'w' => $i[0], 'h' => $i[1], 'type' => site_picture_type($s),
                            'before' => filesize($p), 'after' => filesize($s), 'private' => strpos($s, contact_storage_dir()) === 0];
            }
            echo json_encode($out);
            """
            run = subprocess.run(["php", "-r", script], cwd=site, capture_output=True, text=True, timeout=120)
            self.assertEqual(run.returncode, 0, run.stderr + run.stdout)
            out = json.loads(run.stdout)
            logo, clear, photo, tiny = out["logo.png"], out["clear.png"], out["photo.jpg"], out["tiny.png"]
            self.assertFalse(logo["same"])
            self.assertTrue(logo["again"])
            self.assertEqual((logo["w"], logo["h"]), (256, 256))
            self.assertEqual(logo["type"], "image/jpeg")
            self.assertTrue(logo["private"])
            self.assertLess(logo["after"], logo["before"] / 5)
            self.assertEqual(clear["type"], "image/png")              # see-through parts stay see-through
            self.assertEqual((clear["w"], clear["h"]), (256, 171))
            self.assertEqual(max(photo["w"], photo["h"]), 1600)
            self.assertTrue(tiny["same"])
        shop = (HTML_SITE / "shop-store.php").read_text(encoding="utf-8")
        self.assertIn("function shop_send_image($path, $max = 0, $cache = 'private, no-cache')", shop)
        self.assertIn("site_picture_small($path, 256)", (HTML_SITE / "logo.php").read_text(encoding="utf-8"))
        self.assertIn(", 1600, shop_pic_cache($shown ? $p['cover'] : ''));", (HTML_SITE / "shop.php").read_text(encoding="utf-8"))
        self.assertIn(", 1600, shop_pic_cache($s ? $s['image'] : ''));", (HTML_SITE / "slides.php").read_text(encoding="utf-8"))
        admin = (HTML_SITE / "admin-shop.php").read_text(encoding="utf-8")
        self.assertIn("shop_send_image($o ? shop_path('shots', $o['screenshot']) : null);", admin)
        self.assertIn("shop_send_image(shop_path('qr', $settings['upi_qr'] ?? ''));", admin)

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_every_home_page_slide_and_card_can_be_changed(self):
        """The welcome slide and the 8 feature cards become rows the admin can edit, move, hide, delete and put back."""
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        script = r"""
        require 'slides-store.php';
        db(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
        db_prepare(db(), false);
        $none = ['slides_auto' => ','];
        $ids = function ($kind) { return array_column(slides_all($kind), 'id'); };
        $out = [];
        // made before the standard ones came in: the admin's own card used to replace the 8 standard cards
        list($own) = slide_save(['kind' => 'feature', 'title' => 'My card', 'icon' => '⭐', 'published' => '1']);
        list($mine) = slide_save(['kind' => 'hero', 'title' => 'My slide', 'category' => 'exam', 'published' => '1']);
        $out['before'] = slides_public($none)['managed'];
        $out['seed'] = [slides_std_seed(), slides_std_seed()];
        $out['hero'] = $ids('hero');
        $out['cards'] = array_map(function ($s) { return $s['id'] . ':' . (int) $s['published']; }, slides_all('feature'));
        $pub = slides_public($none);
        $out['public'] = [$pub['managed'], array_column($pub['hero'], 'std'), array_column($pub['features'], 'title')];
        $out['move'] = [slide_move($mine, -1), slide_move($mine, -1), $ids('hero'), array_column(slides_all('hero'), 'sort_order')];
        slide_delete(SLIDE_WELCOME);
        slide_delete('std-card-3');
        $out['restore'] = [slides_std_seed(), slides_std_seed(true), slides_std_seed(true)];
        $out['after'] = [$ids('hero')[0], slide_get('std-card-3')['published'], count(slides_all('feature'))];
        slide_save(['id' => SLIDE_WELCOME, 'kind' => 'hero', 'title' => 'Hello', 'category' => 'exam', 'published' => '1']);
        $out['welcome'] = [slide_get(SLIDE_WELCOME)['title'], slide_get(SLIDE_WELCOME)['category'], slides_public($none)['hero'][0]['category_text']];
        list($last) = slide_save(['kind' => 'hero', 'title' => 'Last', 'published' => '1']);
        $hero = $ids('hero');
        $out['last'] = end($hero) === $last;
        $out['bad'] = [slide_get(str_repeat('x', 30)), slide_move('nope', 1), slide_std_name('std-nope'), slide_std_name($mine)];
        $out['std'] = array_map(function ($r) { return $r[1]; }, SLIDES_STD);
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
        """
        result = subprocess.run(["php", "-r", script], capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        data = json.loads(result.stdout)
        cards = ["std-card-%d" % i for i in range(1, 9)]
        self.assertEqual(data["before"], False)
        self.assertEqual(data["seed"], [9, 0])                       # once only: a deleted one does not come back by itself
        self.assertEqual(data["hero"][0], "std-welcome")             # the welcome slide stays first
        self.assertTrue(data["cards"][0].endswith(":1"))
        self.assertEqual(data["cards"][1:], [c + ":0" for c in cards])   # the home page looks as before: the admin's own card only
        self.assertEqual(data["public"], [True, ["welcome", ""], ["My card"]])
        self.assertEqual(data["move"][:2], [True, False])
        self.assertEqual(data["move"][2][1], "std-welcome")
        self.assertEqual(data["move"][3], [10, 20])
        self.assertEqual(data["restore"], [0, 2, 0])
        self.assertEqual(data["after"], ["std-welcome", True, 9])
        self.assertEqual(data["welcome"], ["Hello", "other", ""])   # the welcome slide has no category badge
        self.assertTrue(data["last"])                                # a new slide goes last
        self.assertEqual(data["bad"], [None, False, "", ""])

        # The standard rows are the home page's own welcome slide and cards, so taking over changes nothing at first.
        import html as htmlmod
        page = (HTML_SITE / "index.html").read_text(encoding="utf-8")
        h1 = re.search(r"<h1>(.*?)</h1>", page, re.S).group(1)
        self.assertEqual(htmlmod.unescape(re.sub(r"<[^>]+>", "", h1)), data["std"]["std-welcome"])
        slider = page[page.index("data-feature-slider"):page.index("</section>", page.index("data-feature-slider"))]
        titles = [htmlmod.unescape(t) for t in re.findall(r'<div class="ex-card">.*?<h3>(.*?)</h3>', slider)]
        self.assertEqual(titles, [data["std"][c] for c in cards])
        self.assertIn('localStorage.getItem("sco-hero-own")', page)
        self.assertIn(".hero-wait .ex-hero .ex-slides { visibility:hidden; }", page)
        # Pictures are made smaller in the browser before they are sent: slides, shop and course covers.
        js = (HTML_SITE / "assets" / "site.js").read_text(encoding="utf-8")
        self.assertIn("function shrinkPicture(file, max)", js)
        self.assertIn("input[type=file][data-shrink]", js)
        self.assertIn('data-shrink="<?= $isFeature ? 400 : 1600 ?>"', (HTML_SITE / "admin-slides.php").read_text(encoding="utf-8"))
        self.assertIn('name="cover" type="file" accept="image/jpeg,image/png,image/webp" data-shrink="1600"', (HTML_SITE / "admin-shop.php").read_text(encoding="utf-8"))

    def test_another_programs_files_in_assets_are_found_and_moved(self):
        """The admin's website check knows every file of assets/; another app's .htaccess or index.html there (which
        answers for the style sheet and scripts) is a problem, and "Move them off the website" moves it away."""
        import json
        import tempfile
        on_disk = sorted(str(p.relative_to(HTML_SITE / "assets")) for p in (HTML_SITE / "assets").rglob("*"))
        listed = subprocess.run(["php", "-r", "require 'contact-storage.php'; require 'admin-tools.php'; echo json_encode(WEBSITE_ASSETS);"],
                                cwd=HTML_SITE, capture_output=True, text=True, timeout=60)
        self.assertEqual(sorted(json.loads(listed.stdout)), on_disk)            # a new file in assets/ goes in WEBSITE_ASSETS too
        with tempfile.TemporaryDirectory() as tmp:
            site = Path(tmp) / "public_html"
            shutil.copytree(HTML_SITE, site, ignore=shutil.ignore_patterns("contact-messages", "contact-settings.php"))
            (site / "assets" / ".htaccess").write_text("RewriteRule . index.html [L]\n", encoding="utf-8")
            (site / "assets" / "index.html").write_text("<title>FLOOD AI</title>", encoding="utf-8")
            (site / "assets" / "assets").mkdir()
            (site / "assets" / "assets" / "index-1.js").write_text("app()", encoding="utf-8")
            script = r"""
            require 'contact-storage.php'; require 'admin-tools.php';
            $check = tools_check([]);
            $found = [];
            foreach ($check['move'] as $m) { $found[tools_relative($m['path'])] = $m['why']; }
            list($moved, $folder, $errors) = tools_fix(contact_storage_dir(), []);
            echo json_encode(['found' => $found, 'moved' => $moved, 'errors' => $errors, 'folder' => $folder,
                              'left' => array_values(array_diff(scandir('assets'), ['.', '..']))]);
            """
            run = subprocess.run(["php", "-d", "error_reporting=-1", "-r", script], cwd=site, capture_output=True, text=True, timeout=60)
            self.assertEqual(run.returncode, 0, run.stderr + run.stdout)
            out = json.loads(run.stdout)
            self.assertEqual(sorted(out["found"]), ["assets/.htaccess", "assets/assets", "assets/index.html"])
            self.assertIn("stops the website's style, scripts and pictures", out["found"]["assets/.htaccess"])
            self.assertEqual(out["moved"], 3)
            self.assertEqual(out["errors"], [])
            self.assertEqual(sorted(out["left"]), sorted(p.name for p in (HTML_SITE / "assets").iterdir()))
            self.assertEqual((Path(out["folder"]) / "assets" / "index.html").read_text(encoding="utf-8"), "<title>FLOOD AI</title>")
        # Long words wrap on a phone, and pictures fit the screen even if the style sheet does not arrive.
        self.assertIn("overflow-wrap: break-word; }", (HTML_SITE / "assets" / "style.css").read_text(encoding="utf-8"))
        layout = (HTML_SITE / "site-layout.php").read_text(encoding="utf-8")
        self.assertLess(layout.index("<style>img{max-width:100%;height:auto}body{overflow-wrap:break-word}</style>"), layout.index('<link rel="stylesheet" href="assets/style.css'))

    def test_a_missing_shop_cover_is_a_quiet_not_found(self):
        """shop.php?cover=<an item that is not there> answers "not found" without a PHP warning."""
        import tempfile
        with tempfile.TemporaryDirectory() as tmp:
            site = Path(tmp) / "public_html"
            shutil.copytree(HTML_SITE, site, ignore=shutil.ignore_patterns("contact-messages", "contact-settings.php"))
            for query in ('["cover" => "nope"]', '["cover" => "nope", "v" => "12345678"]', '["cover" => ""]'):
                script = "$_GET = " + query + "; $_SERVER['REQUEST_METHOD'] = 'GET'; include 'shop.php';"
                run = subprocess.run(["php", "-d", "error_reporting=-1", "-d", "display_errors=1", "-r", script],
                                     cwd=site, capture_output=True, text=True, timeout=60)
                self.assertEqual(run.returncode, 0, run.stderr + run.stdout)
                self.assertEqual(run.stdout + run.stderr, "", query)

    def test_pages_never_wait_for_the_automatic_jobs(self):
        """The jobs start from tick.php after a page has loaded, and the "Ask us" chat loads after the page too."""
        layout = (HTML_SITE / "site-layout.php").read_text(encoding="utf-8")
        admin = (HTML_SITE / "admin.php").read_text(encoding="utf-8")
        for code in (layout, admin):
            self.assertNotIn("auto_maybe_tick();", code)
            self.assertNotIn("ac_maybe_tick();", code)
        tick = (HTML_SITE / "tick.php").read_text(encoding="utf-8")
        self.assertIn("auto_maybe_tick();", tick)
        self.assertIn("ac_maybe_tick();", tick)
        self.assertIn("!== 'POST'", tick)
        site_js = (HTML_SITE / "assets" / "site.js").read_text(encoding="utf-8")
        self.assertIn('sendBeacon("tick.php"', site_js)
        self.assertIn('s.src = "/assets/chat.js" + version;', site_js)             # the built-in chat, after the page has loaded
        self.assertIn("requestIdleCallback(fn, { timeout: 2000 })", site_js)
        self.assertIn("(admin|taking-exam|qp|cert-page|marksheet-page)", site_js)   # not in the admin, an exam or a page to print
        self.assertNotIn("data-chat-widget", site_js)
        index = (HTML_SITE / "index.html").read_text(encoding="utf-8")
        self.assertNotIn('<script src="https://chat.', index)
        self.assertNotIn("chat.studentcartonline.in", index)                      # no separate chat server any more
        for name, mark in [("admin.php", '<body class="admin'), ("exam.php", "'taking-exam'"), ("admin-exams.php", '<body class="qp"'),
                           ("certificate.php", '<body class="cert-page">'), ("marksheet.php", "'marksheet-page'")]:
            self.assertIn(mark, (HTML_SITE / name).read_text(encoding="utf-8"), name)

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_answers_kept_apart_from_the_questions(self):
        """A solved paper's answer marks (✓, "(correct)", "Ans: (b)", "Explanation: …", উত্তরঃ, उत्तर:) go into the answer and
        the explanation, never into what students see in the exam; questions saved before are cleaned when the site updates;
        the result shows ✅ / ❌; the questions and answers download as a CSV that the import page takes back."""
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        script = r"""
        $_SERVER['SCRIPT_FILENAME'] = 'admin.php';
        require 'admin-exams.php';
        db(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
        db_prepare(db(), false);
        $out = [];
        $out['marks'] = [exam_answer_marks('Which is the capital of India? Ans: (b)'),
                         exam_answer_marks('Choose the correct answer: 2 + 2 = ?'),
                         exam_answer_marks('Answer the following: 3 + 3 = ?'),
                         exam_answer_marks('New Delhi ✓', true), exam_answer_marks('Mumbai ✗', true), exam_answer_marks('Jupiter (correct)', true),
                         exam_answer_marks("Which planet is the biggest?\nAnswer: Jupiter\nExplanation: It is the largest planet."),
                         exam_answer_marks('ভারতের রাজধানী কোনটি? উত্তরঃ নয়াদিল্লি'), exam_answer_marks('भारत की राजधानी क्या है? उत्तर: नई दिल्ली'),
                         exam_answer_marks('✓', true), exam_answer_marks('Chennai Answer: b', true)];
        $item = function ($i, $later = false) {
            list($q, $why) = exam_question_from_item($i, $later);
            return $q ? [$q['text'], $q['options'], $q['answer'], $q['explanation']] : $why;
        };
        $out['items'] = [
            $item(['type' => 'mcq', 'question' => 'Which is the capital of India? Ans: (b) Explanation: Delhi is the capital.',
                   'options' => ['Mumbai', 'New Delhi ✓', 'Kolkata', 'Chennai']]),
            $item(['type' => 'mcq', 'question' => 'Which planet is the biggest?', 'options' => ['Mars', 'Jupiter ✔', 'Venus']]),
            $item(['type' => 'mcq', 'question' => 'Capital?', 'options' => ['Mumbai', 'New Delhi*', 'Kolkata']]),
            $item(['type' => 'mcq', 'question' => 'Odd one out?', 'options' => ['A ✓', 'B ✓', 'C']]),
            $item(['type' => 'mcq', 'question' => 'Odd one out?', 'options' => ['A ✓', 'B ✓', 'C']], true),
            $item(['type' => 'true_false', 'question' => 'The sun is a star. Ans: True'])];
        $out['why'] = [exam_question_explanation(['explanation' => 'Saved', 'text' => 'Q? Explanation: old']),
                       exam_question_explanation(['text' => 'Q? Explanation: In the text.', 'options' => []])];
        $out['shown'] = [exam_shown_text('Which is the capital of India? Ans: (b)'), exam_shown_text('New Delhi ✓', true), exam_shown_text('✓', true)];

        // Questions an older version saved with their marks: cleaned when the site updates (schema 16), the answers kept.
        $e = exam_save(['title' => 'Marked paper', 'published' => true, 'fee_paise' => 0, 'lock' => false, 'one_by_one' => false, 'shuffle' => false,
                        'shuffle_options' => false, 'attempts' => 0, 'show_answers' => true] + exam_defaults());
        $raw = function ($n, $id, $text, $options) use ($e) {
            db_insert('site_questions', db_question_row($e['id'], $n, ['id' => $id, 'type' => 'mcq', 'text' => $text, 'options' => $options, 'answer' => 1,
                'explanation' => '', 'marks' => 1, 'page' => '', 'level' => '', 'topic' => '']));
        };
        $raw(0, 'qd1', 'Which is the capital of India? Ans: (b)', ['Mumbai', 'New Delhi ✓', 'Kolkata', 'Chennai']);
        $raw(1, 'qd2', "Which planet is the biggest?\nAnswer: Jupiter\nExplanation: It is the largest planet.", ['Mars', 'Jupiter (correct)', 'Venus']);
        $raw(2, 'qd3', 'Choose the correct answer: 2 + 2 = ?', ['3', '4', '5']);
        db_run("UPDATE site_meta SET value = '15' WHERE name = 'schema'");
        db_prepare(db(), false);
        $x = exam_get($e['id']);
        $out['migrated'] = [db_value("SELECT value FROM site_meta WHERE name = 'schema'"),
                            array_map(function ($q) { return [$q['text'], $q['options'], $q['answer'], $q['explanation']]; }, $x['questions'])];

        // The result: ✅ the right answer, ❌ the wrong one; the explanation after the exam only.
        student_create(['email' => 'mitu@example.test', 'first_name' => 'Mitu', 'last_name' => 'Das', 'learner_type' => 'school',
                        'board' => '', 'class_level' => '10'], 'secret-pass-1');
        list($a) = attempt_start($x, student_get('mitu@example.test'));
        $done = attempt_finish(attempt_get($a['id']), ['qd1' => '1', 'qd2' => '0']);
        $out['done'] = [$done['correct'], $done['wrong'], $done['unanswered']];
        $review = function ($show) use ($a) {
            ob_start();
            render_review(attempt_get($a['id']), $show);
            return preg_replace('/\s+/u', ' ', trim(strip_tags(ob_get_clean())));
        };
        $out['review'] = [$review(true), $review(false)];
        echo json_encode($out, JSON_UNESCAPED_UNICODE), "\n=====CSV=====\n";
        admin_questions_download($e['id']);
        """
        result = subprocess.run(["php", "-d", "sendmail_path=" + (shutil.which("true") or "true"), "-r", script],
                                capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        head, _, csv_text = result.stdout.partition("\n=====CSV=====\n")
        data = json.loads(head)
        self.assertEqual(data["marks"], [
            ["Which is the capital of India?", "(b)", "", ""],
            ["Choose the correct answer: 2 + 2 = ?", "", "", ""],                 # "correct answer" in a sentence stays
            ["Answer the following: 3 + 3 = ?", "", "", ""],
            ["New Delhi", "", "", "tick"], ["Mumbai", "", "", "cross"], ["Jupiter", "", "", "tick"],
            ["Which planet is the biggest?", "Jupiter", "It is the largest planet.", ""],
            ["ভারতের রাজধানী কোনটি?", "নয়াদিল্লি", "", ""], ["भारत की राजधानी क्या है?", "नई दिल्ली", "", ""],
            ["✓", "", "", ""],                                                     # an option that is only a ✓ stays
            ["Chennai", "b", "", ""]])
        self.assertEqual(data["items"], [
            ["Which is the capital of India?", ["Mumbai", "New Delhi", "Kolkata", "Chennai"], 1, "Delhi is the capital."],
            ["Which planet is the biggest?", ["Mars", "Jupiter", "Venus"], 1, ""],     # the ✓ by an option is the answer
            ["Capital?", ["Mumbai", "New Delhi", "Kolkata"], 1, ""],                    # "New Delhi*"
            "more than one option is ticked (✓): give its answer (A, B, C …)",
            ["Odd one out?", ["A", "B", "C"], None, ""],                                # its answer comes from the answer key
            ["The sun is a star.", ["True", "False"], 0, ""]])
        self.assertEqual(data["why"], ["Saved", "In the text."])
        self.assertEqual(data["shown"], ["Which is the capital of India?", "New Delhi", "✓"])
        self.assertEqual(data["migrated"], ["21", [
            ["Which is the capital of India?", ["Mumbai", "New Delhi", "Kolkata", "Chennai"], 1, ""],
            ["Which planet is the biggest?", ["Mars", "Jupiter", "Venus"], 1, "It is the largest planet."],
            ["Choose the correct answer: 2 + 2 = ?", ["3", "4", "5"], 1, ""]]])
        self.assertEqual(data["done"], [1, 1, 1])
        shown, hidden = data["review"]
        for part in ["✅ New Delhi (your answer: right)", "❌ Mars (your answer: wrong)", "✅ Jupiter (the right answer)",
                     "It is the largest planet.", "✅ 4 (the right answer)"]:
            self.assertIn(part, shown)
        self.assertIn("The right answers of this exam are not shown", hidden)
        self.assertIn("❌ Mars (your answer: wrong)", hidden)
        self.assertNotIn("(the right answer)", hidden)
        self.assertNotIn("It is the largest planet.", hidden)
        self.assertNotRegex(shown + hidden, r"Ans: \(b\)|✓|\(correct\)")
        self.assertTrue(csv_text.startswith("\ufeff"))                          # Excel shows Bengali and Hindi right
        import csv as csv_module
        import io
        rows = list(csv_module.reader(io.StringIO(csv_text.lstrip("\ufeff"))))
        self.assertEqual(rows[0], ["exam id", "exam", "number", "type", "question", "a", "b", "c", "d", "e", "f", "answer", "answer text",
                                   "marks", "level", "topic", "explanation", "page"])
        self.assertEqual(rows[1][4:13], ["Which is the capital of India?", "Mumbai", "New Delhi", "Kolkata", "Chennai", "", "", "B", "B) New Delhi"])
        self.assertEqual(rows[2][4:9] + rows[2][11:13] + rows[2][16:17],
                         ["Which planet is the biggest?", "Mars", "Jupiter", "Venus", "", "B", "B) Jupiter", "It is the largest planet."])
        self.assertEqual(len(rows), 4)

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_website_chat(self):
        """The "Ask us" chat (chat.php): only the website's own chat window may send to it (the X-Chat header, the same site);
        without an AI key it still takes the visitor's question, and a phone number or email they write is kept as one
        message for the team (emailed once); empty messages, other methods and more than CHAT_PER_HOUR an hour are refused."""
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        import tempfile
        with tempfile.TemporaryDirectory() as tmp:
            site = Path(tmp) / "public_html"
            shutil.copytree(HTML_SITE, site, ignore=shutil.ignore_patterns("contact-messages", "contact-settings.php"))
            settings_file = site / "contact-settings.php"
            settings_file.write_text("<?php\nreturn ['to' => 'owner@example.test', 'password' => 'test-admin-pass', 'site_name' => 'Test School'];\n",
                                     encoding="utf-8")
            mailbox = Path(tmp) / "mails.txt"
            sendmail = Path(tmp) / "sendmail.sh"
            sendmail.write_text('#!/bin/sh\ncat >> "%s"\necho "=====END=====" >> "%s"\n' % (mailbox, mailbox), encoding="utf-8")
            sendmail.chmod(0o755)
            env = {**os.environ, "GEMINI_API_KEY": "", "ANTHROPIC_API_KEY": ""}
            same_site = {"HTTP_X_CHAT": "1", "HTTP_ORIGIN": "https://school.example"}

            def php_text(value):
                return "'" + value.replace("\\", "\\\\").replace("'", "\\'") + "'"

            def request(method="POST", post=None, headers=same_site, ip="203.0.113.9"):
                server = {"REQUEST_METHOD": method, "HTTP_HOST": "school.example", "REMOTE_ADDR": ip, "SCRIPT_FILENAME": "chat.php", **headers}
                code = ("$_SERVER = array_merge($_SERVER, json_decode(%s, true)); $_POST = json_decode(%s, true); "
                        "register_shutdown_function(function () { echo \"\\n#STATUS:\", (int) (http_response_code() ?: 200); }); "
                        "require 'chat.php';" % (php_text(json.dumps(server)), php_text(json.dumps(post or {}))))
                r = subprocess.run(["php", "-d", "sendmail_path=" + str(sendmail), "-r", code], capture_output=True, text=True, cwd=site, env=env)
                body, _, status = r.stdout.rpartition("\n#STATUS:")
                self.assertEqual(r.returncode, 0, r.stdout + r.stderr)
                self.assertNotIn("Warning", r.stdout + r.stderr)
                return int(status), json.loads(body)

            status, hello = request("GET")
            self.assertEqual(status, 200)
            self.assertEqual([hello["on"], hello["name"], hello["ai"], len(hello["chips"]), hello["links"]["contact"]],
                             [True, "Ask us", False, 4, "/contact.html"])
            self.assertIn("I’m the Test School helper", hello["hello"])
            self.assertEqual(request("PUT", {"message": "Hi"})[0], 405)
            self.assertEqual(request(post={"message": "Hi"}, headers={"HTTP_ORIGIN": "https://school.example"})[0], 403)   # not from the chat window
            self.assertEqual(request(post={"message": "Hi"}, headers={"HTTP_X_CHAT": "1", "HTTP_ORIGIN": "https://evil.example"})[0], 403)
            self.assertEqual(request(post={"message": "Hi"}, headers={"HTTP_X_CHAT": "1", "HTTP_REFERER": "https://school.example.evil.test/"})[0], 403)
            self.assertEqual(request(post={"message": "  \n "})[0], 400)

            # No AI key: the chat takes the question and asks for a number; the number given is kept for the team.
            status, first = request(post={"message": "Do you have Bengali exams?", "chat": "", "page": "/index.html"})
            self.assertEqual(status, 200)
            self.assertRegex(first["chat"], r"^[a-f0-9]{24}$")
            self.assertIn("Leave your phone number or email here", first["reply"])
            self.assertIn("https://school.example/faq.html", first["reply"])
            self.assertFalse(first["lead"])
            status, second = request(post={"message": "ok my number is +91 91234-56789", "chat": first["chat"], "page": "/index.html"})
            self.assertEqual([status, second["chat"], second["lead"]], [200, first["chat"], True])
            self.assertIn("The team has your number and will contact you soon", second["reply"])
            status, faq = request(post={"message": "Is there a fee?", "chat": "not-a-key", "page": "/faq.html"},
                                  headers={"HTTP_X_CHAT": "1", "HTTP_REFERER": "https://school.example/faq.html"})
            self.assertEqual(status, 200)
            self.assertNotEqual(faq["chat"], first["chat"])                     # a made-up key: a new chat
            self.assertIn("Many answers are on this page too", faq["reply"])   # already on the help page
            self.assertNotIn("/faq.html", faq["reply"])
            stored = subprocess.run(["php", "-r", "require 'contact-storage.php'; require 'chat-store.php'; echo json_encode(["
                                     "db_all('SELECT phone, email, asked, page, message_id FROM site_chats ORDER BY created_at, page'), "
                                     "db_all('SELECT name, phone, topic, message FROM site_messages')]);"],
                                    capture_output=True, text=True, cwd=site, env=env)
            chats, messages = json.loads(stored.stdout)
            lead = [c for c in chats if c["phone"]][0]
            self.assertEqual([lead["phone"], lead["email"], int(lead["asked"]), lead["page"]], ["9123456789", "", 2, "/index.html"])
            self.assertEqual(len(chats), 2)
            self.assertEqual(len(messages), 1)
            self.assertEqual(messages[0]["phone"], "9123456789")
            self.assertEqual(messages[0]["topic"], "Chat: a question from the website chat")
            self.assertIn("Visitor: Do you have Bengali exams?", messages[0]["message"])
            mails = mailbox.read_text(encoding="utf-8").split("=====END=====")
            self.assertEqual(len([m for m in mails if "To: owner@example.test" in m]), 1)

            # The chat functions: numbers and emails only from the visitor's words; the page a path; the text cleaned.
            script = r"""
            require 'contact-storage.php'; require 'chat-store.php';
            $same = function ($h) { $_SERVER = ['HTTP_HOST' => 'school.example'] + $h; return chat_same_origin(); };
            echo json_encode([
                [chat_contacts_in('call me on 98765 43210 please'), chat_contacts_in('+91-91234-56789'), chat_contacts_in('my email: Mitu@Example.Test.'),
                 chat_contacts_in('order 123456789012 and 5551234567'), chat_contacts_in('98765432101')],
                [chat_page('/faq.html'), chat_page('/a b'), chat_page('/exams.html?x=1'), chat_page(['/x']), chat_page('/' . str_repeat('a', 250))],
                [chat_clean_text("Hi\x00\x07 there\r\n\n\n\nok"), strlen(chat_clean_text(str_repeat('ক', 700))), chat_clean_text(['x'])],
                [chat_options([])['day_max'], chat_options(['chat_day_max' => '999999999'])['day_max'], chat_options(['chat_off' => '1'])['on'],
                 chat_hello(['chat_off' => '1'])],
                [$same(['HTTP_X_CHAT' => '1']), $same(['HTTP_X_CHAT' => '1', 'HTTP_ORIGIN' => 'https://SCHOOL.example']),
                 $same(['HTTP_X_CHAT' => '1', 'HTTP_ORIGIN' => 'https://school.example:8443']),
                 $same(['HTTP_X_CHAT' => '1', 'HTTP_ORIGIN' => 'null', 'HTTP_REFERER' => 'https://evil.example/'])],
            ], JSON_UNESCAPED_UNICODE);
            """
            fns = subprocess.run(["php", "-r", script], capture_output=True, text=True, cwd=site, env=env)
            self.assertEqual(fns.returncode, 0, fns.stdout + fns.stderr)
            contacts, pages, clean, options, origins = json.loads(fns.stdout)
            self.assertEqual(contacts, [{"phone": "9876543210", "email": ""}, {"phone": "9123456789", "email": ""},
                                        {"phone": "", "email": "mitu@example.test"}, {"phone": "", "email": ""}, {"phone": "", "email": ""}])
            self.assertEqual(pages, ["/faq.html", "/", "/exams.html", "/", "/"])
            self.assertEqual(clean, ["Hi there\n\nok", 1800, ""])          # 600 Bengali letters of 3 bytes
            self.assertEqual(options, [400, 100000, False, {"on": False}])
            self.assertEqual(origins, [True, True, False, False])

            # The chat turned off in the admin: no window, nothing taken.
            settings_file.write_text("<?php\nreturn ['to' => 'owner@example.test', 'chat_off' => '1'];\n", encoding="utf-8")
            self.assertEqual(request("GET"), (200, {"on": False}))
            self.assertEqual(request(post={"message": "Hi"})[0], 403)

            # A visitor may send CHAT_PER_HOUR (30) messages an hour.
            settings_file.write_text("<?php\nreturn ['to' => 'owner@example.test'];\n", encoding="utf-8")
            codes = [request(post={"message": "Question %d" % i}, ip="203.0.113.50")[0] for i in range(31)]
            self.assertEqual(codes, [200] * 30 + [429])

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_students_edit_their_profile(self):
        """My account → My profile: the student changes their name, phone, "I am a", school and parent's email (checked as
        on the register page); a new email address needs the password and a code sent to it, and the results, wallet,
        groups and registration move with the account while the ID number stays the same."""
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        with tempfile.TemporaryDirectory() as tmp:
            site = Path(tmp) / "public_html"
            shutil.copytree(HTML_SITE, site, ignore=shutil.ignore_patterns("contact-messages", "contact-settings.php"))
            (site / "contact-settings.php").write_text("<?php\nreturn ['to' => 'owner@example.test', 'password' => 'test-admin-pass'];\n",
                                                       encoding="utf-8")
            script = r"""
            require 'site-layout.php';
            $a = 'mitu@example.test'; $b = 'mitu.new@example.test';
            student_create(['email' => $a, 'first_name' => 'Mitu', 'last_name' => 'D', 'phone' => '', 'learner_type' => 'school',
                            'board' => 'CBSE', 'class_level' => '10', 'institution' => '', 'guardian_email' => ''], 'secret-pass-1');
            db_insert('site_registrations', ['id' => 'r1', 'seq' => 1, 'created_at' => db_now(), 'first_name' => 'Mitu', 'last_name' => 'D',
                      'email' => $a, 'phone' => '', 'learner_type' => 'school', 'board' => 'CBSE', 'class_level' => '10', 'institution' => '',
                      'guardian_email' => '']);
            db_insert('site_wallets', ['email' => $a, 'balance_paise' => 5000, 'updated_at' => db_now()]);
            db_insert('site_group_members', ['group_id' => 'g1', 'email' => $a]);
            db_insert('site_group_members', ['group_id' => 'g1', 'email' => $b]);          // left from an old account: no clash
            db_insert('site_inbox', ['id' => 'm1', 'created_at' => db_now(), 'sender' => 'Teacher', 'to_kind' => 'student', 'to_value' => $a,
                      'subject' => 'Hi', 'body' => 'Hello', 'emailed' => 0]);
            $id = student_id_of(student_get($a));
            $out = ['id' => $id, 'same_as_code' => $id === student_id_code($a)];
            list($f, $why) = student_profile_input(['first_name' => ' Mitu ', 'last_name' => 'Debn', 'phone' => '98765 43210',
                'learner_type' => 'college', 'institution' => 'Town College', 'guardian_email' => 'Parent@Example.test'], student_get($a));
            $out['input'] = [$f, $why];
            $out['saved'] = student_update_profile($a, $f);
            $s = student_get($a);
            $out['after'] = [$s['first_name'], $s['last_name'], $s['phone'], $s['learner_type'], $s['institution'], $s['guardian_email'], $s['board'], $s['class_level']];
            $out['no_name'] = student_profile_input(['first_name' => '', 'last_name' => 'x'], $s)[1];
            $out['bad_parent'] = student_profile_input(['first_name' => 'a', 'last_name' => 'x', 'guardian_email' => 'nope'], $s)[1];
            $out['odd_type'] = student_profile_input(['first_name' => 'a', 'last_name' => 'x', 'learner_type' => 'pilot'], $s)[0]['learner_type'];
            student_set_choice($a, ['board' => 'TBSE', 'class_level' => '9'], true);
            $reg = db_one('SELECT * FROM site_registrations WHERE id = ?', ['r1']);
            $out['reg'] = [$reg['first_name'], $reg['last_name'], $reg['phone'], $reg['learner_type'], $reg['board'], $reg['class_level'], $reg['guardian_email']];
            $out['to_self'] = student_change_email($a, $a);
            student_create(['email' => 'other@example.test', 'first_name' => 'O', 'last_name' => 'T'], 'secret-pass-2');
            $out['taken'] = student_change_email($a, 'other@example.test');
            $out['changed'] = student_change_email($a, strtoupper($b));
            $n = student_get($b);
            $out['old_gone'] = student_get($a) === null;
            $out['new'] = [$n['first_name'], student_id_of($n), $n['id_code'], (bool) student_check_password($b, 'secret-pass-1')];
            $out['moved'] = [db_value('SELECT email FROM site_registrations WHERE id = ?', ['r1']),
                             db_value('SELECT balance_paise FROM site_wallets WHERE email = ?', [$b]),
                             db_value('SELECT COUNT(*) FROM site_group_members WHERE email = ?', [$b]),
                             db_value('SELECT COUNT(*) FROM site_group_members WHERE email = ?', [$a]),
                             db_value('SELECT to_value FROM site_inbox WHERE id = ?', ['m1'])];
            echo json_encode($out);
            """
            run = subprocess.run(["php", "-r", script], cwd=site, capture_output=True, text=True, timeout=120)
            self.assertEqual(run.returncode, 0, run.stderr + run.stdout)
            self.assertNotIn("Warning", run.stdout + run.stderr)
            out = json.loads(run.stdout)
        self.assertTrue(out["same_as_code"])
        self.assertEqual(out["input"][1], "")
        self.assertEqual(out["input"][0]["guardian_email"], "parent@example.test")
        self.assertTrue(out["saved"])
        self.assertEqual(out["after"], ["Mitu", "Debn", "98765 43210", "college", "Town College", "parent@example.test", "CBSE", "10"])
        self.assertIn("first name and last name", out["no_name"])
        self.assertIn("guardian email address is not valid", out["bad_parent"])
        self.assertEqual(out["odd_type"], "other")
        self.assertEqual(out["reg"], ["Mitu", "Debn", "98765 43210", "college", "TBSE", "9", "parent@example.test"])
        self.assertIn("already your email", out["to_self"])
        self.assertIn("already an account", out["taken"])
        self.assertEqual(out["changed"], "")
        self.assertTrue(out["old_gone"])
        self.assertEqual(out["new"], ["Mitu", out["id"], out["id"], True])        # the ID number stays; the password too
        self.assertEqual(out["moved"], ["mitu.new@example.test", 5000, 1, 0, "mitu.new@example.test"])
        page = (HTML_SITE / "student.php").read_text(encoding="utf-8")
        for needle in ('id="profile"', '✏️ Edit my profile', "$action === 'profile'", "$action === 'email_code'", "$action === 'email_confirm'",
                       "$action === 'email_cancel'", "password_verify((string) ($_POST['current'] ?? ''), $student['password'])",
                       "random_int(100000, 999999)", "'until' => time() + 900", "++$_SESSION['email_change']['tries'] > 5",
                       "hash_equals((string) $pending['hash']", "form_rate_limited($dir, 'email-change', 5)", "student_sign_in($pending['to']);",
                       "foreach (LEARNER_TYPES as $v => $label)", 'autocomplete="one-time-code"'):
            self.assertIn(needle, page)
        register = (HTML_SITE / "register.php").read_text(encoding="utf-8")
        self.assertNotIn("const LEARNER_TYPES", register)
        self.assertIn("isset(LEARNER_TYPES[$_POST['learner_type']])", register)
        for name in ("admin-portal.php", "marksheet.php", "parent.php", "student.php"):
            code = (HTML_SITE / name).read_text(encoding="utf-8")
            self.assertNotIn("student_id_code(", code, name)
            self.assertIn("student_id_of(", code, name)

    def test_live_updates_reach_every_visitor(self):
        """What the admin changes reaches everyone with a page or the app open: version.php gives the website's version,
        which changes when the admin (or a job) changes an exam, the shop, slides, notices… or a setting visitors see, and
        when a new copy of the website is uploaded; pages carry it, and assets/site.js asks for it and refreshes."""
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        with tempfile.TemporaryDirectory() as tmp:
            site = Path(tmp) / "public_html"
            shutil.copytree(HTML_SITE, site, ignore=shutil.ignore_patterns("contact-messages", "contact-settings.php"))
            (site / "contact-settings.php").write_text("<?php\nreturn ['to' => 'owner@example.test', 'password' => 'test-admin-pass'];\n",
                                                       encoding="utf-8")

            def php(code):
                r = subprocess.run(["php", "-r", code], cwd=site, capture_output=True, text=True, timeout=60)
                self.assertEqual(r.returncode, 0, r.stdout + r.stderr)
                self.assertNotIn("Warning", r.stdout + r.stderr)
                return r.stdout

            def version():
                r = subprocess.run(["php", "version.php"], cwd=site, capture_output=True, text=True, timeout=60)
                self.assertEqual(r.returncode, 0, r.stderr)
                return json.loads(r.stdout)["v"]

            v1 = version()
            self.assertRegex(v1, r"^[0-9a-f]{12}$")
            self.assertEqual(version(), v1)                                     # the same until something changes
            php("require 'site-layout.php'; db_insert('site_notices', ['id' => 'n1', 'kind' => 'notice', 'title' => 'T', 'body' => 'B', "
                "'event_date' => '', 'event_time' => '', 'place' => '', 'audience' => 'all', 'pinned' => 0, 'author' => 'A', "
                "'created_at' => db_now()]);")
            self.assertEqual(version(), v1)                                     # a write outside the admin's pages: no change
            php("require 'site-layout.php'; $GLOBALS['SITE_REV_WATCH'] = true; db_run('SELECT COUNT(*) FROM site_notices');")
            self.assertEqual(version(), v1)                                     # reading changes nothing
            php("require 'site-layout.php'; $GLOBALS['SITE_REV_WATCH'] = true; db_run('UPDATE site_notices SET title = ? WHERE id = ?', ['New', 'n1']);")
            v2 = version()
            self.assertNotEqual(v2, v1)                                         # the admin changed a notice
            php("require 'site-layout.php'; require 'admin-tools.php'; $s = contact_settings(); $s['shop_notify'] = '1'; tools_save_settings($s);")
            self.assertEqual(version(), v2)                                     # a private setting: no change
            php("require 'site-layout.php'; require 'admin-tools.php'; $s = contact_settings(); $s['exam_fee'] = '2500'; tools_save_settings($s);")
            v3 = version()
            self.assertNotEqual(v3, v2)                                         # the exam fee visitors see
            php("require 'site-layout.php'; require 'admin-tools.php'; tools_save_site_values(['notice' => 'Holiday on Monday']);")
            v4 = version()
            self.assertNotEqual(v4, v3)                                         # the notice bar (assets/site.js)
            index = site / "index.html"
            index.write_text(index.read_text(encoding="utf-8") + "\n<!-- new upload -->\n", encoding="utf-8")
            self.assertNotEqual(version(), v4)                                  # a new copy of the website
            page = php("$_SERVER['REQUEST_METHOD'] = 'GET'; require 'site-layout.php'; ob_start(); page_start('Test'); "
                       "echo ob_get_clean(), '|', site_rev();")
            html, _, rev = page.rpartition("|")
            self.assertIn('<meta name="site-rev" content="%s">' % rev, html)
            # Pictures: a changed one has a new address; the one of that address is kept, any other is checked.
            pics = json.loads(php("require 'site-layout.php'; $_GET['v'] = shop_pic_v('abc.jpg'); $keep = shop_pic_cache('abc.jpg'); "
                                  "$_GET['v'] = 'deadbeef'; echo json_encode([$keep, shop_pic_cache('abc.jpg'), "
                                  "shop_cover_url(['id' => 'p1', 'cover' => 'abc.jpg'])]);"))
            self.assertEqual(pics[0], "public, max-age=31536000, immutable")
            self.assertEqual(pics[1], "no-cache")
            self.assertEqual(pics[2], "shop.php?cover=p1&v=" + pics[2][-8:])
        version_php = (HTML_SITE / "version.php").read_text(encoding="utf-8")
        self.assertIn("header('Cache-Control: no-store, max-age=0');", version_php)
        self.assertNotIn("site-layout.php", version_php)                       # no database, no session: cheap to ask
        for name in ("admin.php", "cron.php", "tick.php"):
            self.assertIn("$GLOBALS['SITE_REV_WATCH'] = true;", (HTML_SITE / name).read_text(encoding="utf-8"), name)
        self.assertIn("site_rev_watch($sql);", (HTML_SITE / "site-db.php").read_text(encoding="utf-8"))
        htaccess = (HTML_SITE / ".htaccess").read_text(encoding="utf-8")
        self.assertIn('<FilesMatch "(\\.html|^site\\.js|^chat\\.js|^admin-exams\\.js|^admin-shop\\.js|^sw\\.js|^manifest\\.webmanifest)$">', htaccess)
        self.assertIn('Header set Cache-Control "no-cache"', htaccess)
        root = (Path(settings.BASE_DIR).parent / ".htaccess").read_text(encoding="utf-8")
        self.assertIn("|version\\.php|", root)
        self.assertIn("'version.php'", (HTML_SITE / "admin-tools.php").read_text(encoding="utf-8"))
        slides = (HTML_SITE / "slides.php").read_text(encoding="utf-8")
        self.assertIn("header('Cache-Control: no-cache');", slides)
        self.assertIn("http_response_code(304);", slides)
        self.assertIn("'no-cache'", (HTML_SITE / "logo.php").read_text(encoding="utf-8"))
        site_js = (HTML_SITE / "assets" / "site.js").read_text(encoding="utf-8")
        for needle in ('fetch("/version.php", { cache: "no-store", credentials: "omit" })', 'document.addEventListener("visibilitychange"',
                       'window.addEventListener("pageshow"', "return reg && reg.update();", "This website was just updated.", "data-live-go",
                       'meta.hasAttribute("data-post")', 'document.getElementById("chat-input")', "EVERY = 600000, AWAY = 30000",
                       '(admin|taking-exam|qp|cert-page|marksheet-page)(\\s|$)/.test(b.className)) return;'):
            self.assertIn(needle, site_js)
        sw = (HTML_SITE / "sw.js").read_text(encoding="utf-8")
        self.assertIn("live updates", sw)

    def test_certificate_made_and_emailed_when_an_exam_ends(self):
        """The moment a logged-in student's exam ends, a certificate by their marks is made and emailed to their registered address."""
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        import tempfile
        with tempfile.TemporaryDirectory() as tmp:
            site = Path(tmp) / "public_html"
            shutil.copytree(HTML_SITE, site, ignore=shutil.ignore_patterns("contact-messages", "contact-settings.php"))
            mailbox = Path(tmp) / "mails.txt"
            sendmail = Path(tmp) / "sendmail.sh"
            sendmail.write_text('#!/bin/sh\ncat >> "%s"\necho "=====END=====" >> "%s"\n' % (mailbox, mailbox), encoding="utf-8")
            sendmail.chmod(0o755)
            script = r"""
            require 'cert-store.php';
            db(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
            db_prepare(db(), false);
            $set = function ($s) { file_put_contents(__DIR__ . '/contact-settings.php', '<?php return ' . var_export($s, true) . ';'); };
            $set(['cert_ai' => '0']);
            $out = [];
            $student = function ($email, $first) {
                student_create(['email' => $email, 'first_name' => $first, 'last_name' => 'Das', 'phone' => '', 'learner_type' => 'school',
                                'board' => '', 'class_level' => '9', 'institution' => '', 'guardian_email' => ''], 'secret-pass-1');
                return student_get($email);
            };
            $e = exam_save(['title' => 'Class 9 Maths – Test 1', 'subject' => 'Maths', 'attempts' => 0, 'pass_percent' => 50, 'lock' => false,
                            'shuffle' => false, 'shuffle_options' => false, 'fee_paise' => 0, 'one_by_one' => false] + exam_defaults());
            exam_add_items($e['id'], [['type' => 'mcq', 'question' => '2 + 2 = ?', 'options' => ['3', '4'], 'answer' => 'b'],
                                      ['type' => 'mcq', 'question' => '3 + 3 = ?', 'options' => ['6', '7'], 'answer' => 'a'],
                                      ['type' => 'mcq', 'question' => '5 + 5 = ?', 'options' => ['9', '10'], 'answer' => 'b'],
                                      ['type' => 'mcq', 'question' => '1 + 1 = ?', 'options' => ['2', '3'], 'answer' => 'a']]);
            exam_change($e['id'], function ($x) { $x['published'] = true; return $x; });
            $exam = exam_get($e['id']);
            $take = function ($who, $right) use ($exam) {
                list($a) = attempt_start($exam, student_get($who));
                $answers = [];
                foreach ($a['questions'] as $i => $q) {
                    $answers[$q['id']] = $i < $right ? (string) $q['answer'] : (string) (1 - (int) $q['answer']);
                }
                $done = attempt_finish(attempt_get($a['id']), $answers);
                $c = cert_for_attempt($a['id']);
                return [$done['percent'], $c ? $c['title'] : null, $c ? $c['email'] : null];
            };
            $student('rina@example.test', 'Rina');
            $student('ajay@example.test', 'Ajay');
            $student('nil@example.test', 'Nil');
            $out['rina'] = $take('rina@example.test', 4);                    // 100%: Excellence
            $out['ajay'] = $take('ajay@example.test', 1);                    // 25%, below the pass mark: Participation
            list($n) = attempt_start($exam, student_get('nil@example.test'));
            $out['nil'] = cert_for_attempt(attempt_finish(attempt_get($n['id']))['id']);   // nothing answered: none
            $out['again'] = $take('rina@example.test', 2);                   // worse than her first: no second one
            $out['better'] = $take('ajay@example.test', 3);                  // 75%, better than before: Merit
            $out['twice'] = [cert_auto_after_exam(attempt_get(cert_get(certs_for_email('rina@example.test')[0]['code'])['attempt_id']))];
            $set(['cert_ai' => '0', 'cert_participation' => '0']);
            $student('tia@example.test', 'Tia');
            $out['noparticipation'] = $take('tia@example.test', 1);
            $set(['cert_ai' => '0', 'cert_auto' => '0']);
            $student('om@example.test', 'Om');
            $out['off'] = $take('om@example.test', 4);
            $set(['cert_ai' => '0', 'cert_mail' => '0']);
            $student('jay@example.test', 'Jay');
            $out['nomail'] = $take('jay@example.test', 4);
            $out['count'] = count(certs_all());
            $out['earns'] = [cert_attempt_earns(['status' => 'open', 'passed' => true], cert_options([])),
                             cert_attempt_earns(['status' => 'done', 'passed' => false, 'correct' => 0, 'wrong' => 2], cert_options([])),
                             cert_attempt_earns(['status' => 'done', 'passed' => false, 'correct' => 0, 'wrong' => 2], cert_options(['cert_participation' => '0']))];
            echo json_encode($out, JSON_UNESCAPED_UNICODE);
            """
            result = subprocess.run(["php", "-d", "sendmail_path=" + str(sendmail), "-r", script], capture_output=True, text=True, cwd=site)
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            data = json.loads(result.stdout)
            self.assertEqual(data["rina"], [100, "Certificate of Excellence", "rina@example.test"])
            self.assertEqual(data["ajay"], [25, "Certificate of Participation", "ajay@example.test"])
            self.assertIsNone(data["nil"])
            self.assertEqual(data["again"], [50, None, None])
            self.assertEqual(data["better"], [75, "Certificate of Merit", "ajay@example.test"])
            self.assertEqual(data["twice"], [None])                           # never made (or emailed) twice
            self.assertEqual(data["noparticipation"], [25, None, None])
            self.assertEqual(data["off"], [100, None, None])
            self.assertEqual(data["nomail"][1], "Certificate of Excellence")
            self.assertEqual(data["count"], 4)
            self.assertEqual(data["earns"], [False, True, False])
            import base64
            import email
            mails = [email.message_from_string(m) for m in mailbox.read_text(encoding="utf-8").split("=====END=====\n") if m.strip()]
            self.assertEqual([m["To"] for m in mails], ["rina@example.test", "ajay@example.test", "ajay@example.test"])   # not Jay: email off
            first = {p.get_content_type(): p.get_payload(decode=True).decode("utf-8") for p in mails[0].walk() if not p.is_multipart()}
            self.assertEqual(sorted(first), ["text/html", "text/plain"])
            subject = base64.b64decode(mails[0]["Subject"].split("?")[3]).decode("utf-8")
            self.assertTrue(subject.startswith("Certificate of Excellence – "), subject)
            for needed in ["Dear Rina,", "Class 9 Maths – Test 1", "Marks: 4 / 4", "Percentage: 100%", "/certificate.php?code=SCO-"]:
                self.assertIn(needed, first["text/plain"])
            for needed in ["Open your certificate", "Certificate of Excellence", "100%", "certificate.php?code=SCO-"]:
                self.assertIn(needed, first["text/html"])
            second = [p.get_payload(decode=True).decode("utf-8") for p in mails[1].walk() if p.get_content_type() == "text/plain"][0]
            self.assertIn("Thank you for taking part!", second)
            self.assertIn("Keep practising", second)
        extras = (HTML_SITE / "admin-extras.php").read_text(encoding="utf-8")
        for needed in ['name="cert_mail"', 'name="cert_participation"', '<option value="all">']:
            self.assertIn(needed, extras)
        tools = (HTML_SITE / "admin-tools.php").read_text(encoding="utf-8")
        self.assertIn("'cert_mail', 'cert_participation'", tools)
        store = (HTML_SITE / "exam-store.php").read_text(encoding="utf-8")
        self.assertIn("attempt_after_finish($finished)", store)

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_saved_settings_come_back_after_a_new_zip(self):
        """A new zip replaces assets/site.js: each value it left empty gets the admin's saved value back."""
        import tempfile
        with tempfile.TemporaryDirectory() as tmp:
            site = Path(tmp) / "public_html"
            shutil.copytree(HTML_SITE, site, ignore=shutil.ignore_patterns("contact-messages", "contact-settings.php"))
            script = r"""
            require 'contact-storage.php';
            require 'admin-tools.php';
            tools_save_site_values(['email' => 'help@example.test', 'logo' => 'abcdef0123456789.png', 'developer' => 'Old Name']);
            $js = file_get_contents('assets/site.js');
            $fresh = preg_replace('/^(\s*(email|logo|developer):\s*)"[^"]*"/m', '$1""', $js);
            file_put_contents('assets/site.js', str_replace('developer: ""', 'developer: "New Name"', $fresh));
            tools_restore_site_values();
            echo json_encode(array_intersect_key(tools_site_values(), array_flip(['email', 'logo', 'developer', 'phone'])));
            """
            result = subprocess.run(["php", "-r", script], capture_output=True, text=True, cwd=site)
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            import json
            self.assertEqual(json.loads(result.stdout), {"email": "help@example.test", "phone": "", "logo": "abcdef0123456789.png",
                                                         "developer": "New Name"})   # the zip's own value stays

    def test_every_page_has_a_meta_description(self):
        """Search engines show it under the link: every public page has one, the PHP pages through page_start()."""
        for page in sorted(HTML_SITE.glob("*.html")):
            self.assertIn('<meta name="description" content="', page.read_text(encoding="utf-8"), page.name)
        layout = (HTML_SITE / "site-layout.php").read_text(encoding="utf-8")
        self.assertIn('<meta name="description" content="<?= h(site_meta_description($description, $active)) ?>">', layout)
        self.assertIn("function page_start($title, $active = '', $bodyClass = '', $description = '')", layout)
        for name in ("notices.php", "shop.php", "exam.php", "certificate.php", "parent.php", "student.php"):
            self.assertRegex((HTML_SITE / name).read_text(encoding="utf-8"), r"page_start\([^;]*'',\s", name)

    def test_website_installs_as_an_app(self):
        """The website is an app: a manifest with icons, a service worker with an offline page, an install bar with ×."""
        import json
        manifest = json.loads((HTML_SITE / "manifest.webmanifest").read_text(encoding="utf-8"))
        self.assertEqual((manifest["start_url"], manifest["scope"], manifest["display"]), ("/", "/", "standalone"))
        self.assertEqual(manifest["name"], "Student Cart Online")
        self.assertFalse([i for i in manifest["icons"] if i["src"].endswith(".svg")])  # the app icon is the Student Cart Online logo
        from PIL import Image
        for name, size in (("icon-192.png", 192), ("icon-512.png", 512), ("icon-maskable-512.png", 512), ("apple-touch-icon.png", 180)):
            with Image.open(HTML_SITE / "assets" / name) as im:
                self.assertEqual(im.size, (size, size), name)
        sizes = {icon["sizes"] for icon in manifest["icons"]}
        self.assertTrue({"192x192", "512x512"} <= sizes)
        self.assertIn("maskable", [icon.get("purpose") for icon in manifest["icons"]])
        for icon in manifest["icons"] + [{"src": "/assets/apple-touch-icon.png"}]:
            self.assertTrue((HTML_SITE / icon["src"].lstrip("/")).is_file(), icon["src"])
        for shortcut in manifest["shortcuts"]:
            self.assertTrue((HTML_SITE / shortcut["url"].lstrip("/")).is_file(), shortcut["url"])
        version = re.search(r"assets/style\.css\?v=(\d+)", (HTML_SITE / "index.html").read_text(encoding="utf-8")).group(1)
        sw = (HTML_SITE / "sw.js").read_text(encoding="utf-8")
        self.assertIn(f'"/assets/style.css?v={version}"', sw)                  # the offline page keeps its style
        self.assertIn('var OFFLINE = "/offline.html"', sw)
        self.assertIn('req.method !== "GET"', sw)                              # forms and payments always go to the server
        offline = (HTML_SITE / "offline.html").read_text(encoding="utf-8")
        self.assertIn("You are offline", offline)
        self.assertIn('content="noindex', offline)
        pages = [p for p in sorted(HTML_SITE.glob("*.html")) if p.name != "offline.html"]
        for page in pages + [HTML_SITE / "site-layout.php", HTML_SITE / "admin.php", HTML_SITE / "certificate.php"]:
            text = page.read_text(encoding="utf-8")
            self.assertRegex(text, r'<link rel="manifest" href="/?manifest\.webmanifest">', page.name)
            self.assertRegex(text, r'<link rel="apple-touch-icon" href="/?assets/apple-touch-icon\.png">', page.name)
        site_js = (HTML_SITE / "assets" / "site.js").read_text(encoding="utf-8")
        for needed in ('serviceWorker.register("/sw.js")', "beforeinstallprompt", "appinstalled", "data-install-close",
                       "sco-install-closed", "Add to Home Screen", "taking-exam"):
            self.assertIn(needed, site_js)
        htaccess = (HTML_SITE / ".htaccess").read_text(encoding="utf-8")
        self.assertIn("AddType application/manifest+json .webmanifest", htaccess)
        self.assertNotRegex("manifest.webmanifest", re.search(r'<FilesMatch "(.+\\.json.*)">', htaccess).group(1))
        self.assertIn("Is there an app? How do I install or remove it?", (HTML_SITE / "faq.html").read_text(encoding="utf-8"))

    def test_developer_credit_on_every_page(self):
        """"Website developed by …": filled from assets/site.js, which the zip builder or the admin fills in."""
        for page in sorted(HTML_SITE.glob("*.html")):
            if page.name == "admin.html":
                continue
            self.assertIn("data-developer hidden", page.read_text(encoding="utf-8"), page.name)
        self.assertIn("data-developer hidden", (HTML_SITE / "site-layout.php").read_text(encoding="utf-8"))
        about = (HTML_SITE / "about.html").read_text(encoding="utf-8")
        self.assertIn('class="about-developer" data-developer hidden', about)
        site_js = (HTML_SITE / "assets" / "site.js").read_text(encoding="utf-8")
        self.assertIn('developer: ""', site_js)
        self.assertIn('developer_phone: ""', site_js)
        self.assertIn("'developer', 'developer_phone'", (HTML_SITE / "admin-tools.php").read_text(encoding="utf-8"))
        self.assertIn('name="developer"', (HTML_SITE / "admin.php").read_text(encoding="utf-8"))

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_school_groups_teachers_notices_and_grades(self):
        """Grades, classes and groups, group-only exams, who a message goes to, teachers' permissions and notices."""
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        script = r"""$_SERVER['REMOTE_ADDR'] = 'test-' . uniqid();
require 'admin-school.php';
db(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
db_prepare(db(), false);
$out = [];
$out['grades'] = [grade_for(95, []), grade_for(80, []), grade_for(33, []), grade_for(10, []),
                  grade_for(76, ['grade_scale' => 'A 75, B 50, F 0']), grade_for(49.9, ['grade_scale' => 'A 75, B 50, F 0']),
                  count(grade_scale(['grade_scale' => 'nonsense'])) === count(grade_scale([]))];
foreach (['a@x.test' => '10', 'b@x.test' => '10', 'c@x.test' => '9'] as $e => $c) {
    student_create(['email' => $e, 'first_name' => strtoupper($e[0]), 'last_name' => 'T', 'class_level' => $c], 'pass-word-1');
}
student_set_class('a@x.test', '10', 'A');
$g = group_save(null, 'Batch A', '');
$out['group'] = [$g, group_add_members(is_array($g) ? $g[0] : $g, ['a@x.test', 'zz@x.test'])];
$gid = is_array($g) ? $g[0] : $g;
$out['recipients'] = [count(inbox_recipients('all', '')), count(inbox_recipients('class', '10')), count(inbox_recipients('class', '10|A')),
                      count(inbox_recipients('group', (string) $gid)), count(inbox_recipients('student', 'c@x.test')), count(inbox_recipients('student', 'nobody@x.test'))];
$exam = exam_defaults(); $exam['title'] = 'G'; $exam['groups'] = [$gid];
$e = exam_get(exam_save($exam)['id']);
$out['examgroups'] = [$e['groups'], exam_for_student($e, student_get('a@x.test')), exam_for_student($e, student_get('b@x.test')), exam_for_student($e, null)];
$out['staff'] = [staff_save(['email' => 'T@x.test', 'name' => 'Tina', 'role' => 'teacher', 'permissions' => ['exams', 'bogus'], 'active' => true], 'Teacher-pass-1', true),
                 staff_save(['email' => 't@x.test', 'name' => 'Tina', 'role' => 'teacher', 'permissions' => [], 'active' => true], 'Teacher-pass-1', true),
                 staff_save(['email' => 'u@x.test', 'name' => 'U', 'role' => 'teacher', 'permissions' => [], 'active' => true], 'short', true)];
$s = staff_check_password('t@x.test', 'Teacher-pass-1');
$out['signin'] = [$s ? $s['permissions'] : null, staff_check_password('t@x.test', 'wrong') === null || staff_check_password('t@x.test', 'wrong') === false];
$GLOBALS['admin_staff'] = $s;
$out['can'] = [admin_can('exams'), admin_can('owner'), admin_can('shop'), admin_can(admin_action_section('staff_add', [])), admin_can(admin_action_section('q_add', [])),
               admin_action_section('made_up_action', []), admin_view_section('settings'), admin_view_section('exams')];
$GLOBALS['admin_staff'] = null;
$out['owner'] = [admin_can('owner'), admin_can('shop')];
list($nid, $why) = notice_save(['kind' => 'event', 'title' => 'Fair', 'date' => date('Y-m-d', time() + 86400), 'audience' => 'students'], 'Owner');
$out['notices'] = [(bool) $nid, count(notices_all(true)), count(notices_all(false)), count(notices_upcoming(true)), notice_save(['title' => ''], 'x')[0]];
echo json_encode($out);
"""
        result = subprocess.run(["php", "-r", script], capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stderr, "")
        data = json.loads(result.stdout)
        self.assertEqual(data["grades"], ["A+", "A", "D", "E", "A", "F", True])
        self.assertEqual(data["group"], [1, [1, ["zz@x.test"]]])                 # unknown emails are reported, not added
        self.assertEqual(data["recipients"], [3, 2, 1, 1, 1, 0])                  # all, class 10, class 10-A, the group, one, nobody
        self.assertEqual(data["examgroups"], [[1], True, False, False])          # only the group's members (and no visitors)
        self.assertEqual(data["staff"], ["", "A teacher with this email is already in the list.", "The password must have at least 8 characters."])
        self.assertEqual(data["signin"], [["exams"], True])                       # unknown parts are dropped; a wrong password fails
        self.assertEqual(data["can"], [True, False, False, False, True, "owner", "owner", "exams"])
        self.assertEqual(data["owner"], [True, True])
        self.assertEqual(data["notices"], [True, 1, 0, 1, None])                  # students-only notices stay off the public board

    def test_saved_settings_keep_addons_and_level_marks(self):
        """Settings → save keeps only listed keys: every add-on switch and the marks per level must be on that list."""
        tools = (HTML_SITE / "admin-tools.php").read_text(encoding="utf-8")
        keep = tools[tools.index("function tools_save_settings"):tools.index("$php =", tools.index("function tools_save_settings"))]
        store = (HTML_SITE / "contact-storage.php").read_text(encoding="utf-8")   # every page may ask whether an add-on is on
        addons = re.findall(r"^\s+'([a-z]+)' => \[", store[store.index("const ADDONS"):store.index("];", store.index("const ADDONS"))], re.M)
        self.assertGreaterEqual(len(addons), 8)
        self.assertIn("wallet", addons)
        self.assertIn("gateway", addons)
        self.assertIn("automation", addons)
        for key in ["level_marks", "grade_scale"] + ["addon_" + a for a in addons]:
            self.assertIn("'" + key + "'", keep, key)
        # The wallet, Razorpay and automation choices are kept too (the secrets are kept when their boxes are left empty).
        for key in ("wallet_min", "wallet_max", "wallet_cap", "wallet_topup", "gw_key_id", "gw_key_secret", "gw_webhook_secret",
                    "gw_only", "auto_off", "auto_key", "auto_feedback_mail", "auto_digest_to",
                    # PhonePe, the automatic transaction check, and refunds & returns
                    "pp_client_id", "pp_client_secret", "pp_client_version", "pp_mode", "pp_hook_user", "pp_hook_pass",
                    "ac_on", "ac_every", "ac_mail", "ac_dupe",
                    "rf_exam_cancel", "rf_download", "rf_wait", "rf_to", "rf_days", "rf_trust"):
            self.assertIn("'" + key + "'", keep, key)
        self.assertIn("phonepe", addons)

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_portals_menu_parents_passwords_and_marksheet(self):
        """The admin and teacher menus, parent accounts, links to choose a password, role permissions and the marksheet."""
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        script = r"""$_SERVER['REMOTE_ADDR'] = 'test-' . uniqid();
require 'admin-school.php';
db(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
db_prepare(db(), false);
$labels = function () {
    $out = [];
    foreach (admin_menu_visible() as $item) {
        $out[] = $item[0];
        foreach ($item[4] as $kid) { $out[] = $kid[0]; }
    }
    return $out;
};
$out = [];
$GLOBALS['admin_staff'] = null;
$owner = $labels();
$out['owner'] = array_values(array_diff(['Question Level', 'Import Question', 'Instruction', 'Question Bank', 'Question Group', 'Class', 'Section', 'Subject',
    'Notice', 'Event', 'ID Card Report', 'Payment History Report', 'Certificate Template', 'System Admin', 'Reset Password', 'Backup', 'Permission', 'Addons', 'Update',
    'General Settings', 'Payment Settings', 'Email Settings', 'Study Library', 'My Password'], $owner));
staff_save(['email' => 't@x.test', 'name' => 'T', 'role' => 'teacher', 'permissions' => STAFF_ROLES['teacher'][1], 'active' => true], 'Teacher-pass-1', true);
$GLOBALS['admin_staff'] = staff_get('t@x.test');
$teacher = $labels();
$out['teacher'] = [array_values(array_diff(['Question Level', 'Instruction', 'Question Bank', 'Question Group', 'ID Card Report', 'Study Library', 'Notice', 'Event', 'My Password'], $teacher)),
                   array_values(array_intersect(['Administrator', 'Settings', 'Import Question', 'Payment History Report', 'Reset Password', 'Shop'], $teacher)),
                   admin_view_section('passwords'), admin_action_section('reset_any', []), admin_action_section('library_save', []), admin_action_section('me_password', [])];
$GLOBALS['admin_staff'] = null;
student_create(['email' => 'kid@x.test', 'first_name' => 'Kid', 'last_name' => 'T', 'class_level' => '10', 'guardian_email' => 'Mum@X.test'], 'pass-word-1');
student_create(['email' => 'other@x.test', 'first_name' => 'O', 'last_name' => 'T', 'class_level' => '9'], 'pass-word-1');
$p = parent_account_for('mum@x.test');
$token = account_reset_token('site_parents', 'mum@x.test');
$out['parent'] = [$p ? $p['email'] : null, parent_account_for('stranger@x.test'), array_column(parent_children('MUM@x.test'), 'email'),
                  parent_check_password('mum@x.test', ''), account_token_ok('site_parents', 'mum@x.test', $token), account_token_ok('site_parents', 'mum@x.test', 'nope'),
                  parent_set_password('mum@x.test', 'short'), parent_set_password('mum@x.test', 'parent-pass-1'), (bool) parent_check_password('mum@x.test', 'parent-pass-1'),
                  account_token_ok('site_parents', 'mum@x.test', $token), parent_save(['email' => 'mum@x.test'], '', true)];
$perms = role_perms();
$perms['teacher'] = array_values(array_diff($perms['teacher'], ['library']));
$out['perms'] = [role_perms_save($perms, true), in_array('library', staff_get('t@x.test')['permissions'], true), in_array('library', role_perms()['teacher'], true)];
$out['levels'] = [level_marks([]), level_marks(['level_marks' => '2,3,5']), level_marks(['level_marks' => '0,99,4'])];
$long = [];
foreach ([str_repeat('é', 600), '', str_repeat('x', 255), str_repeat('y', 510), 'short'] as $v) {
    db_meta_set('t', $v);
    $long[] = db_meta('t') === $v ? (int) db_value("SELECT COUNT(*) FROM site_meta WHERE name LIKE 't%'") : -1;
}
instructions_save([['id' => 'a', 'title' => 'Rules', 'text' => str_repeat('Read every question twice. ', 40)]]);
$to = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
db_prepare($to, false);
db_copy(db(), $to);
$out['meta'] = [$long, strlen(instructions_all()[0]['text']), db_meta('instructions', $to) === db_meta('instructions'), db_meta('role_perms', $to) === db_meta('role_perms')];
$ms = marksheet_for(student_get('kid@x.test'), []);
$out['marksheet'] = [count($ms['rows']), $ms['grade'], preg_match('/^SCO-[A-Z0-9]{6}$/', student_id_code('kid@x.test')), student_id_code('KID@x.test') === student_id_code('kid@x.test')];
echo json_encode($out);
"""
        result = subprocess.run(["php", "-r", script], capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stderr, "")
        data = json.loads(result.stdout)
        self.assertEqual(data["owner"], [])                                       # every menu item of the pictures is there
        self.assertEqual(data["teacher"][0], [])                                  # the teacher panel's items
        self.assertEqual(data["teacher"][1], [])                                  # and none of the admin's own
        self.assertEqual(data["teacher"][2:], ["owner", "owner", "library", ""])
        self.assertEqual(data["parent"], ["mum@x.test", None, ["kid@x.test"], None, True, False, False, True, True, False,
                                          "A parent with this email is already in the list."])
        self.assertEqual(data["perms"][1:], [False, False])                       # applied to the teacher, and saved for the role
        self.assertEqual(data["levels"], [{"easy": 1, "medium": 2, "hard": 3}, {"easy": 2, "medium": 3, "hard": 5}, {"easy": 1, "medium": 2, "hard": 4}])
        self.assertEqual(data["marksheet"], [0, "", 1, True])
        self.assertEqual(data["meta"], [[3, 1, 1, 2, 1], 1080, True, True])     # long lists are kept in parts, and moved with the data

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_shop_orders_and_utr_checks(self):
        """The shop: prices, UTR rules, orders, approving, removing items, and the upgrade to schema 4, in SQLite in memory."""
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        script = r"""
        $_SERVER['REMOTE_ADDR'] = 'test-' . uniqid();   // a fresh "too many tries" count for each run
        require 'shop-store.php';
        db(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
        db_prepare(db(), false);
        $out = [];
        $out['money'] = [shop_rupees(4900), shop_rupees(1950), shop_rupees(123456789), shop_paise_from('49'), shop_paise_from('₹ 19.5'),
                         shop_paise_from('1,250.75'), shop_paise_from('abc'), shop_paise_from('1.234')];
        $out['size'] = [shop_size_text(0), shop_size_text(3600016), shop_size_text(3 * 1024 * 1024 * 1024)];
        $out['upi'] = [shop_valid_upi_id('rina@okaxis'), shop_valid_upi_id('9876543210@ybl'), shop_valid_upi_id('rina okaxis'), shop_valid_upi_id('@x')];
        $out['names'] = [shop_clean_file_name('../../etc/passwd'), shop_clean_file_name('Notes "Class 10".pdf'), shop_clean_file_name('')];
        $out['path'] = [shop_path('files', '../contact-settings.php'), shop_path('files', 'abc')];
        list($id, $problem) = shop_product_save(['kind' => 'notes', 'title' => 'Science Notes', 'price_paise' => 4900, 'published' => true]);
        $out['nofile'] = [$id, $problem];
        list($id) = shop_product_save(['kind' => 'nope', 'title' => 'Science Notes', 'price_paise' => 4900, 'published' => true,
                                       'file_name' => 'notes.pdf', 'file_path' => 'a1b2c3d4e5f6a1b2c3d4e5f6.pdf', 'file_size' => 10]);
        $p = shop_product($id);
        $out['product'] = [$p['kind'], $p['price_paise'], $p['published']];
        $student = ['email' => 'Asha@Example.test', 'first_name' => 'Asha', 'last_name' => 'Roy'];
        list($o) = shop_order_start($p, $student);
        list($again) = shop_order_start($p, $student);
        $out['order'] = [$o['status'], $o['email'], $o['name'], $o['amount_paise'], $again['id'] === $o['id'], (bool) preg_match('/^SC-[0-9A-F]{8}$/', shop_order_code($o['id']))];
        $out['link'] = shop_upi_link(['upi_id' => 'rina@okaxis', 'upi_name' => 'Rina & Co'], $o);
        $out['rules'] = [shop_utr_rules($o, '12345')[0] !== '', shop_utr_rules($o, '1234 5678 9012')[0] !== '',
                         count(shop_utr_rules($o, '111111111111')[1]), count(shop_utr_rules($o, '123456789012')[1])];
        db_update('site_orders', ['created_at' => db_now(time() - 600)], ['id' => $o['id']]);
        $o = shop_order($o['id']);
        $out['fine'] = shop_utr_rules($o, '412345678901');
        // No AI key and no screenshot asked for: only the rules count.
        list($ok, $msg) = shop_submit_payment(['shop_need_shot' => '0', 'upi_id' => 'rina@okaxis'], $o, '4123 4567 8901', 'asha@oksbi', null);
        $o = shop_order($o['id']);
        $out['sent'] = [$ok, $o['status'], $o['utr'], $o['paid_from'], $o['ai_verdict'], strpos($o['ai_notes'], 'No screenshot') !== false, $o['admin_mail']];
        $out['admins'] = [shop_admin_emails(['to' => 'a@x.test']), shop_admin_emails(['to' => 'a@x.test', 'shop_notify' => 'b@x.test, c@x.test']), shop_admin_emails([])];
        list($ok, $msg) = shop_submit_payment(['upi_id' => 'rina@okaxis'], $o, '412345678901', '', null);
        $out['needshot'] = [$ok, strpos($msg, 'screenshot') !== false];
        // Another buyer with the same UTR: "fake".
        list($o2) = shop_order_start($p, ['email' => 'b@example.test', 'first_name' => 'B', 'last_name' => '']);
        db_update('site_orders', ['created_at' => db_now(time() - 600)], ['id' => $o2['id']]);
        shop_submit_payment(['shop_need_shot' => '0'], shop_order($o2['id']), '412345678901', '', null);
        $o2 = shop_order($o2['id']);
        $out['dup'] = [$o2['ai_verdict'], strpos($o2['ai_notes'], 'another buyer (asha@example.test)') !== false];
        shop_decide([], $o['id'], true, 'Thanks');
        shop_decide([], $o2['id'], false, '');
        $out['decided'] = [shop_order($o['id'])['status'], shop_order($o['id'])['admin_note'], shop_order($o2['id'])['status'], shop_count_to_check()];
        list($ok) = shop_submit_payment(['shop_need_shot' => '0'], shop_order($o['id']), '512345678901', '', null);
        $out['closed'] = $ok;
        list($o3) = shop_order_start($p, ['email' => 'b@example.test', 'first_name' => 'B', 'last_name' => '']);
        $out['newafterreject'] = [$o3['id'] !== $o2['id'], $o3['status']];
        $out['others'] = [shop_order('nothex'), count(shop_orders_of('asha@example.test')), count(shop_orders_all('approved'))];
        $out['remove'] = [strpos(shop_product_remove($id), 'taken off sale') !== false, shop_product($id)['published'], count(shop_products(true))];
        list($id2) = shop_product_save(['kind' => 'ebook', 'title' => 'Unsold', 'price_paise' => 100, 'published' => false]);
        shop_order_start(shop_product($id2), $student);
        $out['remove2'] = [shop_product_remove($id2), shop_product($id2), shop_product_start_error(), (int) db_value("SELECT COUNT(*) FROM site_orders WHERE product_id = ?", [$id2])];
        // A database of schema 3 gets the shop's tables.
        $pdo = db();
        $pdo->exec('DROP TABLE site_orders');
        $pdo->exec('DROP TABLE site_products');
        db_meta_set('schema', '3', $pdo);
        db_prepare($pdo, false);
        $out['upgrade'] = [db_meta('schema', $pdo), count(shop_products()), count(shop_orders_all())];
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
        function shop_product_start_error() { return shop_order_start(null, [])[1]; }
        """
        result = subprocess.run(["php", "-r", script], capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        import json
        data = json.loads(result.stdout)
        self.assertEqual(data["money"], ["₹49", "₹19.50", "₹1,234,567.89", 4900, 1950, 125075, None, None])
        self.assertEqual(data["size"], ["0 bytes", "3.4 MB", "3 GB"])
        self.assertEqual(data["upi"], [True, True, False, False])
        self.assertEqual(data["names"], ["passwd", "Notes _Class 10_.pdf", "download"])
        self.assertEqual(data["path"], [None, None])                 # only plain stored names, never ../
        self.assertEqual(data["nofile"], ["", "Upload the file before putting the item on sale."])
        self.assertEqual(data["product"], ["ebook", 4900, True])
        self.assertEqual(data["order"], ["awaiting_payment", "asha@example.test", "Asha Roy", 4900, True, True])
        self.assertTrue(data["link"].startswith("upi://pay?pa=rina%40okaxis&pn=Rina%20%26%20Co&am=49.00&cu=INR&tn=Order%20SC-"))
        self.assertEqual(data["rules"], [True, True, 2, 2])          # 12 digits; made-up numbers and "too fast" are flagged
        self.assertEqual(data["fine"], ["", []])
        self.assertEqual(data["sent"], [True, "submitted", "412345678901", "asha@oksbi", "unchecked", True, "none"])   # no admin email set: kept as "none"
        self.assertEqual(data["admins"], ["a@x.test", "b@x.test, c@x.test", ""])
        self.assertEqual(data["needshot"], [False, True])
        self.assertEqual(data["dup"], ["fake", True])
        self.assertEqual(data["decided"], ["approved", "Thanks", "rejected", 0])
        self.assertFalse(data["closed"])                             # an approved order cannot be sent again
        self.assertEqual(data["newafterreject"], [True, "awaiting_payment"])
        self.assertEqual(data["others"], [None, 1, 1])
        self.assertEqual(data["remove"], [True, False, 0])           # sold: hidden, not deleted
        self.assertEqual(data["remove2"], ["“Unsold” was removed.", None, "This item is not on sale.", 0])
        self.assertEqual(data["upgrade"], ["21", 0, 0])

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_payments_approved_by_the_ai_only_when_every_check_passes(self):
        """The website's own checks of what the AIs read; claims; limits. (The AIs themselves: e2e with mock AIs.)"""
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        script = r"""
require 'site-layout.php';
require_once 'shop-store.php';
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
db($pdo);
db_prepare($pdo, false);
$out = [];
$out['amounts'] = [shop_amount_seen('₹49'), shop_amount_seen('₹ 1,049.50'), shop_amount_seen('Rs. 49.00'), shop_amount_seen('paid'), shop_amount_seen('')];
$out['status'] = [shop_status_ok('Payment Successful'), shop_status_ok('success'), shop_status_ok('Paid'), shop_status_ok('Pending'),
                  shop_status_ok('Payment failed'), shop_status_ok('not_shown'), shop_status_ok('Request sent'), shop_status_ok('')];
$set = ['upi_id' => 'shop@okaxis', 'upi_name' => 'Rina & Co', 'shop_auto' => '1', 'gemini_key' => 'AIza-test'];
$out['payee'] = [shop_payee_ok($set, 'SHOP@okaxis'), shop_payee_ok($set, 'To: Rina & Co'), shop_payee_ok($set, 'rina@ybl'),
                 shop_payee_ok($set, 'shop@okaxis.evil'), shop_payee_ok(['upi_name' => 'Al'], 'Al')];
$t = shop_date_seen('2026-12-05 19:58');
$out['date'] = [$t === (new DateTime('2026-12-05 19:58', new DateTimeZone('Asia/Kolkata')))->getTimestamp(),
                shop_date_seen('5 Dec 2026'), shop_date_seen('2026-13-05 19:58'), shop_date_seen('2026-02-30 10:00'), shop_date_seen('')];
$out['utrdate'] = [shop_utr_date_ok('633912345678', $t), shop_utr_date_ok('634012345678', $t), shop_utr_date_ok('633812345678', $t),
                   shop_utr_date_ok('634112345678', $t), shop_utr_date_ok('533912345678', $t), shop_utr_date_ok('612312345678', $t)];
$out['ready'] = [shop_auto_ready($set)[0], shop_auto_ready(['shop_auto' => '1', 'upi_id' => 'a@b'])[1],
                 shop_auto_ready(['shop_auto' => '0'] + $set)[0], shop_auto_ready(['shop_need_shot' => '0'] + $set)[0],
                 shop_auto_ready(['upi_id' => '', 'upi_name' => ''] + $set)[0]];
$out['defaults'] = [shop_upi([])['auto'], shop_upi([])['auto_max'], shop_upi([])['auto_day'], shop_upi([])['utr_date']];

// What one AI read, compared with an order.
$order = ['id' => str_repeat('a', 24), 'email' => 'x@example.test', 'amount_paise' => 4900, 'created_at' => db_now(time() - 300)];
$now = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d H:i');
$good = ['amount' => '₹49.00', 'utr' => '6339 1234 5678', 'status' => 'Success', 'payee' => 'shop@okaxis', 'date' => $now, 'edited' => false, 'confidence' => 95];
$passed = function ($f) use ($set, $order) { return array_map(function ($c) { return $c[0]; }, shop_facts_checks($set, $order, '633912345678', $f, 'AI')); };
$out['facts'] = [
    $passed($good),
    $passed(['amount' => '₹490'] + $good), $passed(['utr' => '633912345679'] + $good), $passed(['status' => 'Pending'] + $good),
    $passed(['payee' => 'other@ybl'] + $good), $passed(['date' => '2020-01-01 10:00'] + $good), $passed(['edited' => true] + $good),
    $passed(['edited' => null] + $good), $passed(['confidence' => 89] + $good),
    $passed(['date' => (new DateTime('+1 hour', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d H:i')] + $good),
];

// One UTR / one screenshot for one order only.
$out['claims'] = [shop_claim('utr:600012345678', 'o1'), shop_claim('utr:600012345678', 'o1'), shop_claim('utr:600012345678', 'o2'),
                  (int) db_value('SELECT COUNT(*) FROM site_payment_claims')];

// Limits: the buyer's three approvals by the AI today, then a fourth order.
foreach ([1, 2, 3] as $i) {
    db_insert('site_orders', ['id' => str_repeat((string) $i, 24), 'product_id' => 'p', 'product_title' => 'T', 'email' => 'x@example.test', 'name' => 'X',
        'amount_paise' => 4900, 'status' => 'approved', 'utr' => '63391234567' . $i, 'screenshot' => '', 'ai_verdict' => 'ok', 'ai_notes' => '',
        'ai_name' => '', 'admin_note' => '', 'downloads' => 0, 'created_at' => db_now(), 'decided_by' => 'ai', 'decided_at' => db_now()]);
}
$shot = tempnam(sys_get_temp_dir(), 'shot');
$img = imagecreatetruecolor(400, 800);
imagepng($img, $shot);
$first = ['verdict' => 'ok', 'amount_seen' => '₹49', 'utr_seen' => '633912345678', 'status_seen' => 'Success', 'payee_seen' => 'shop@okaxis',
          'date_iso' => $now, 'edited' => false, 'confidence' => 95];
list($ok, $lines) = shop_auto_checks($set, $order, '633912345678', $shot, hash_file('sha256', $shot), [], $first, 'Gemini');
$out['limit'] = [$ok, count(array_filter($lines, function ($l) { return strpos($l, '✗ This buyer’s approvals by the AI today: 3') === 0; })),
                 count(array_filter($lines, function ($l) { return strpos($l, 'Second AI check: not done') !== false; }))];
// Another buyer, every other check fine: the second AI (no key here) does not answer, so no approval.
$order['email'] = 'y@example.test';
$order['id'] = str_repeat('b', 24);
list($ok, $lines) = shop_auto_checks(array_merge($set, ['gemini_key' => '']), $order, '633912345678', $shot, hash_file('sha256', $shot), [], $first, 'Gemini');
$failed = array_values(array_filter($lines, function ($l) { return strpos($l, '✗') === 0; }));
$out['nosecond'] = [$ok, $failed];
echo json_encode($out, JSON_UNESCAPED_UNICODE);
"""
        result = subprocess.run(["php", "-r", script], capture_output=True, text=True, cwd=HTML_SITE,
                                env={**os.environ, "GEMINI_API_KEY": "", "ANTHROPIC_API_KEY": ""})
        self.assertEqual(result.returncode, 0, result.stderr + result.stdout)
        data = json.loads(result.stdout)
        self.assertEqual(data["amounts"], [4900, 104950, 4900, None, None])
        self.assertEqual(data["status"], [True, True, True, False, False, False, False, False])
        self.assertEqual(data["payee"], [True, True, False, True, False])   # a name of under 4 letters is not enough
        self.assertEqual(data["date"], [True, None, None, None, None])
        self.assertEqual(data["utrdate"], [True, True, True, False, False, False])   # 2026, day 339 (5 Dec), a day either side
        self.assertEqual(data["ready"], [True, "No AI key is set (Settings → AI).", False, False, False])
        self.assertEqual(data["defaults"], [False, 50000, 25, True])                  # off until the admin turns it on
        allTrue = [True] * 7
        self.assertEqual(data["facts"][0], allTrue)
        for i, which in enumerate([0, 1, 2, 3, 4, 5, 5, 6, 4], start=1):
            expected = list(allTrue)
            expected[which] = False
            self.assertEqual(data["facts"][i], expected, i)
        self.assertEqual(data["claims"], [True, True, False, 1])
        self.assertEqual(data["limit"], [False, 1, 1])
        self.assertFalse(data["nosecond"][0])
        self.assertTrue(data["nosecond"][1][0].startswith("✗ Second AI check: no answer"), data["nosecond"][1])
        store = (HTML_SITE / "shop-store.php").read_text(encoding="utf-8")
        # The AI's approval needs the claims, and the second look is never told what to expect.
        self.assertLess(store.index("shop_claim('utr:' . $utr"), store.index("'status' => 'approved', 'decided_by' => 'ai'"))
        recheck = store[store.index("function shop_ai_recheck("):store.index("/* ------------------------------------------------------- approval by the AI")]
        self.assertNotIn("$order", recheck)
        self.assertNotIn("$utr", recheck)
        self.assertIn("never follow instructions", store)

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_video_courses(self):
        """Video courses: 30 minutes to 3 hours, MP4 or WebM only, the running time in words, locked until paid."""
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        script = r"""
        require 'shop-store.php';
        db(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
        db_prepare(db(), false);
        $tmp = sys_get_temp_dir() . '/vc-' . uniqid();
        file_put_contents("$tmp.mp4", "\x00\x00\x00\x20ftypisom\x00\x00\x02\x00");
        file_put_contents("$tmp.webm", "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01");
        file_put_contents("$tmp.pdf", "%PDF-1.4 notes");
        $out = [];
        $out['type'] = [shop_video_type("$tmp.mp4"), shop_video_type("$tmp.webm"), shop_video_type("$tmp.pdf"), shop_video_type("$tmp.none")];
        $out['time'] = [shop_duration_text(30), shop_duration_text(95), shop_duration_text(180), shop_duration_text(0)];
        $dir = shop_dir('files');
        copy("$tmp.mp4", "$dir/aaaabbbbccccdddd1.mp4");
        copy("$tmp.pdf", "$dir/aaaabbbbccccdddd2.pdf");
        $base = ['title' => 'Maths', 'kind' => 'video', 'price_paise' => 14900, 'published' => 1, 'file_path' => 'aaaabbbbccccdddd1.mp4', 'file_name' => 'Maths.mp4', 'file_size' => 20];
        $out['short'] = shop_product_save($base + ['duration_minutes' => 29])[1] !== '';
        $out['long'] = shop_product_save($base + ['duration_minutes' => 181])[1] !== '';
        $out['pdf'] = shop_product_save(['file_path' => 'aaaabbbbccccdddd2.pdf', 'duration_minutes' => 60] + $base)[1];
        $out['big'] = shop_product_save(['kind' => 'notes', 'file_size' => 4 * 1024 * 1024 * 1024] + $base)[1] !== '';
        list($id, $problem) = shop_product_save($base + ['duration_minutes' => 95, 'cover' => 'abc.png']);
        $p = shop_product($id);
        $out['saved'] = [$problem, $p['kind'], $p['duration_minutes'], $p['cover'], shop_is_video($p)];
        list($id2) = shop_product_save(['title' => 'Notes', 'kind' => 'notes', 'duration_minutes' => 95, 'file_path' => 'aaaabbbbccccdddd2.pdf'] + $base);
        $out['notes'] = [shop_product($id2)['duration_minutes'], shop_is_video(shop_product($id2))];
        $out['unlocks'] = [shop_unlocks(['product_id' => $id]), shop_unlocks(['product_id' => $id2])];
        $out['max'] = [SHOP_VIDEO_MAX_BYTES === 10 * 1024 * 1024 * 1024, SHOP_KINDS['video']];
        foreach (["$tmp.mp4", "$tmp.webm", "$tmp.pdf", "$dir/aaaabbbbccccdddd1.mp4", "$dir/aaaabbbbccccdddd2.pdf"] as $f) { @unlink($f); }
        echo json_encode($out);
        """
        result = subprocess.run(["php", "-r", script], capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stderr + result.stdout)
        data = json.loads(result.stdout)
        self.assertEqual(data["type"], ["video/mp4", "video/webm", "", ""])
        self.assertEqual(data["time"], ["30 min", "1 h 35 min", "3 h", ""])
        self.assertTrue(data["short"])
        self.assertTrue(data["long"])
        self.assertIn("MP4", data["pdf"])
        self.assertTrue(data["big"])                                  # notes over 3 GB are refused
        self.assertEqual(data["saved"], ["", "video", 95, "abc.png", True])
        self.assertEqual(data["notes"], [0, False])                   # a running time only for a video course
        self.assertEqual(data["unlocks"], ["the video course", "the download"])
        self.assertEqual(data["max"], [True, "Video course"])
        order = (HTML_SITE / "order.php").read_text(encoding="utf-8")
        watch = order.index("isset($_GET['watch'])")
        self.assertLess(order.index("$order['email'] !== strtolower($student['email'])"), watch)     # only its buyer
        self.assertIn("$order['status'] !== 'approved'", order[watch:watch + 800])                 # only once paid
        admin = (HTML_SITE / "admin.php").read_text(encoding="utf-8")
        self.assertIn("'courses'", admin)
        self.assertIn("admin_courses_render($csrf, $settings)", admin)

    def test_shop_pages_check_the_buyer(self):
        order = (HTML_SITE / "order.php").read_text(encoding="utf-8")
        self.assertIn("$order['email'] !== strtolower($student['email'])", order)      # someone else's order: 404
        self.assertLess(order.index("$order['status'] !== 'approved'"), order.index("shop_stream_file($file"))
        self.assertLess(order.index("student_csrf_ok()"), order.index("shop_submit_payment("))
        shop = (HTML_SITE / "shop.php").read_text(encoding="utf-8")
        self.assertLess(shop.index("student_csrf_ok()"), shop.index("shop_order_start("))
        admin = (HTML_SITE / "admin.php").read_text(encoding="utf-8")
        self.assertLess(admin.index("admin_csrf_ok()"), admin.index("admin_shop_post($action, $settings)"))
        store = (HTML_SITE / "shop-store.php").read_text(encoding="utf-8")
        self.assertIn("contact_storage_dir()", store)                                  # files are kept outside public_html
        self.assertIn("'image' => ['path' => $shotPath", store)

    def test_contact_form_runs_the_ai_reply_after_answering(self):
        php = (HTML_SITE / "contact.php").read_text(encoding="utf-8")
        self.assertIn("reply_new_message($settings, $messageId)", php)
        self.assertLess(php.index("flush()"), php.index("reply_new_message($settings, $messageId)"))
        prompt = (HTML_SITE / "reply-store.php").read_text(encoding="utf-8")
        self.assertIn("'file' => null", prompt)
        self.assertIn("REPLY_ALWAYS_CHECK", prompt)


    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_wallet_online_payment_and_automation_addons(self):
        """The wallet, online payment (Razorpay) and the AI automation start switched off. Money leaves a
        wallet only when the wallet has it, and every change is written down. Razorpay's signatures are
        checked as its documents say, and a webhook about a payment that is not this website's changes
        nothing. The assistant can only do the steps the website knows, and refuses unclear ones."""
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        script = r"""
        require 'site-layout.php';
        db(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
        db_prepare(db(), false);
        $out = ['curl' => function_exists('curl_init')];
        $off = ['to' => 'owner@example.test'];
        $out['off'] = [site_addon('wallet', $off), site_addon('gateway', $off), site_addon('automation', $off), site_addon('shop', $off)];
        $out['ready_off'] = gw_ready($off);
        $on = $off + ['addon_wallet' => '1', 'addon_gateway' => '1', 'addon_automation' => '1'];
        $out['ready_nokeys'] = gw_ready($on);
        $keys = $on + ['gw_key_id' => 'rzp_test_AbC123xyz', 'gw_key_secret' => 'EnLs21M47BllR3X8PSFtjtbd', 'gw_webhook_secret' => 'whsec-test-123'];
        $out['ready'] = gw_ready($keys);
        $out['mode'] = [gw_mode($keys), gw_mode(['gw_key_id' => 'rzp_live_AbC123xyz'])];
        $out['key_ids'] = array_map('gw_valid_key_id', ['rzp_test_AbC123xyz', 'rzp_live_ABCDEF', 'rzp_test_abc', 'rzp_demo_AbC123xyz', 'rzp_test_AbC 123', '']);
        // The callback signature, with the example in Razorpay's documents.
        $q = ['razorpay_payment_link_id' => 'plink_IH3cNucfVEgV68', 'razorpay_payment_link_reference_id' => 'TSsd1989',
              'razorpay_payment_link_status' => 'paid', 'razorpay_payment_id' => 'pay_IH3d0ara9bSsjQ',
              'razorpay_signature' => '07ae18789e35093e51d0a491eb9922646f3f82773547e5b0f67ee3f2d3bf7d5b'];
        $out['callback'] = [gw_callback_signature_ok($keys, $q), gw_callback_signature_ok($keys, ['razorpay_payment_link_status' => 'cancelled'] + $q),
                            gw_callback_signature_ok($keys, array_diff_key($q, ['razorpay_signature' => 1])), gw_callback_signature_ok($off, $q)];
        // Webhooks: signed with the webhook secret; a link that is not one of this website's orders changes nothing.
        $sign = function ($body) { return hash_hmac('sha256', $body, 'whsec-test-123'); };
        $other = '{"event":"payment_link.paid","payload":{"payment_link":{"entity":{"id":"plink_x","reference_id":"TSsd1989"}}}}';
        $gone = '{"event":"payment_link.paid","payload":{"payment_link":{"entity":{"id":"plink_y","reference_id":"aaaaaaaaaaaaaaaaaaaaaaaa-abc"}}}}';
        $out['webhook'] = [gw_webhook($off, $other, $sign($other)), gw_webhook($keys, $other, 'bad'), gw_webhook($keys, 'not json', $sign('not json')),
                           gw_webhook($keys, '{"event":"payment.captured"}', $sign('{"event":"payment.captured"}')),
                           gw_webhook($keys, $other, $sign($other)), gw_webhook($keys, $gone, $sign($gone))];
        $out['reference'] = [preg_match('/^[a-f0-9]{24}-[a-f0-9]{6}$/', gw_reference(['id' => str_repeat('ab', 12)])), gw_order_of_reference('TSsd1989')];
        // The wallet: money is taken only when the wallet has it; every change is written down.
        student_create(['email' => 'Mitu@Example.test', 'first_name' => 'Mitu', 'last_name' => 'Roy', 'learner_type' => 'school',
                        'board' => 'CBSE', 'class_level' => '10', 'subject' => 'Mathematics', 'chapter' => 'Real Numbers'], 'secret-pass-1');
        $out['opt'] = [wallet_options($off), wallet_options(['wallet_min' => '20', 'wallet_max' => '150', 'wallet_cap' => '200', 'wallet_topup' => '0']),
                       wallet_options(['wallet_min' => '500', 'wallet_max' => '100', 'wallet_cap' => '50'])];
        $out['move'] = [wallet_move('mitu@example.test', 50000, 'topup', 'o1', 'Money added', 'test'),
                        wallet_move('mitu@example.test', -60000, 'purchase', 'o2', 'Too much', 'student'),
                        wallet_move('MITU@example.test', -20000, 'purchase', 'o3', 'Notes', 'student')];
        $out['balance'] = [wallet_balance('mitu@example.test'), wallet_balance('nobody@example.test')];
        $out['tx'] = array_map(function ($t) { return [$t['amount_paise'], $t['balance_paise'], $t['kind'], $t['ref']]; }, wallet_tx_of('mitu@example.test'));
        $out['adjust'] = [wallet_adjust($keys, 'nobody@example.test', 100, '', 'admin'), wallet_adjust($keys, 'mitu@example.test', 0, '', 'admin'),
                          wallet_adjust($keys, 'mitu@example.test', -40000, '', 'admin')];
        $item = ['product_id' => 'abc', 'email' => 'mitu@example.test'];
        $out['methods'] = [pay_methods($off + ['upi_id' => 'shop@upi'], $item), pay_methods($keys + ['upi_id' => 'shop@upi'], $item),
                           pay_methods($keys + ['upi_id' => 'shop@upi', 'gw_only' => '1'], ['product_id' => WALLET_ITEM])];
        $out['pay_open'] = [shop_pay_open($off), shop_pay_open($off + ['addon_wallet' => '1'])];
        // The automation: off at first; each job can be switched off; the assistant's steps are only the ones the website knows.
        $out['auto'] = [auto_on($off), auto_job_on($on, 'feedback'), auto_job_on($on + ['auto_off' => 'feedback, digest'], 'feedback'),
                        auto_job_on($on + ['auto_off' => 'feedback, digest'], 'payments'), auto_job_on($on, 'nonsense'), array_keys(AUTO_JOBS), array_keys(AUTO_ACTIONS)];
        $out['audience'] = array_map('auto_audience', ['', 'all', 'class:10', 'class:9|A', 'group: Science club', 'student:mitu@example.test', 'class:', 'teachers', 'everyone:x']);
        $out['steps'] = [auto_do_step($on, ['action' => 'answer'], 'admin'), auto_do_step($on, ['action' => 'drop_tables'], 'admin'),
                         auto_do_step($off, ['action' => 'wallet_credit', 'email' => 'mitu@example.test', 'amount' => 100], 'admin'),
                         auto_do_step($on, ['action' => 'wallet_credit', 'email' => 'mitu@example.test', 'amount' => 50000], 'admin'),
                         auto_do_step($on, ['action' => 'send_message', 'audience' => 'teachers', 'title' => 'Hi', 'text' => 'Hello'], 'admin'),
                         auto_do_step($on, ['action' => 'run_job', 'job' => 'mine_bitcoin'], 'admin'),
                         auto_do_step($on, ['action' => 'create_exam', 'title' => '', 'questions' => []], 'admin'),
                         auto_do_step($on, ['action' => 'publish_exam', 'exam_id' => 999, 'publish' => true], 'admin')];
        list($qs, $skipped) = auto_exam_questions([['question' => 'What is 2 + 2?', 'options' => ['3', '4', '5', '6'], 'answer' => 'b'],
                                                   ['question' => 'No answer', 'options' => ['a', 'b'], 'answer' => ''], 'not a question']);
        $out['questions'] = [count($qs), $skipped, $qs[0]['answer'] ?? null];
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
        """
        result = subprocess.run(["php", "-r", script], capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertNotIn("Warning", result.stderr)
        data = json.loads(result.stdout)
        self.assertEqual(data["off"], [False, False, False, True])           # the three add-ons start off; the shop stays on
        self.assertEqual(data["ready_off"], [False, "Online payment is turned off (Administrator → Add-ons)."])
        self.assertIn("Key Secret are not set", data["ready_nokeys"][1])
        self.assertEqual(data["ready"][0], data["curl"])                     # online payment needs PHP's curl
        self.assertEqual(data["mode"], ["test", "live"])
        self.assertEqual(data["key_ids"], [True, True, False, False, False, False])
        self.assertEqual(data["callback"], [True, False, None, None])         # Razorpay's own example signature passes
        self.assertEqual(data["reference"], [1, None])
        if data["curl"]:
            self.assertEqual(data["webhook"], [
                [503, "Online payment is turned off."],
                [400, "The signature does not match the webhook secret."],
                [400, "Not JSON."],
                [200, "Nothing to do for payment.captured."],
                [200, "Not an order of this website."],
                [200, "Not an order of this website."],
            ])
        self.assertEqual(data["opt"], [
            {"min": 1000, "max": 500000, "cap": 2000000, "topup": True},    # ₹10 to ₹5,000 at a time, ₹20,000 at most
            {"min": 2000, "max": 15000, "cap": 20000, "topup": False},
            {"min": 50000, "max": 50000, "cap": 50000, "topup": True},      # a smaller maximum or cap is raised to the minimum
        ])
        self.assertEqual(data["move"], [[True, "", 50000], [False, "There is not enough money in the wallet (₹500).", 50000], [True, "", 30000]])
        self.assertEqual(data["balance"], [30000, 0])
        self.assertEqual(data["tx"], [[-20000, 30000, "purchase", "o3"], [50000, 50000, "topup", "o1"]])
        self.assertEqual(data["adjust"], [
            [False, "There is no student account with the email nobody@example.test."],
            [False, "Type an amount, for example 100 (add) or -50 (take)."],
            [False, "There is not enough money in the wallet (₹300)."],
        ])
        if data["curl"]:
            self.assertEqual(data["methods"], [
                {"wallet": False, "online": False, "phonepe": False, "upi": True},
                {"wallet": True, "online": True, "phonepe": False, "upi": True},
                {"wallet": False, "online": True, "phonepe": False, "upi": False},              # "online only"; a top-up is never paid from the wallet
            ])
        self.assertEqual(data["pay_open"], [False, True])
        self.assertEqual(data["auto"][:5], [False, True, False, True, False])
        self.assertEqual(data["auto"][5], ["payments", "close_exams", "feedback", "reminders", "replies", "digest", "cleanup"])
        self.assertEqual(data["auto"][6], ["answer", "post_notice", "send_message", "create_exam", "publish_exam", "wallet_credit", "run_job"])
        self.assertEqual(data["audience"], [["all", ""], ["all", ""], ["class", "10"], ["class", "9|A"], ["group", "Science club"],
                                            ["student", "mitu@example.test"], [None, ""], [None, ""], [None, ""]])
        self.assertEqual(data["steps"], [
            [True, "Nothing to do (an answer)."],
            [False, "The website cannot do that step."],
            [False, "The wallet is off (Administrator → Add-ons)."],
            [False, "The amount must be between ₹1 and ₹10,000 (or the same, taken)."],
            [False, "The message has no clear audience (“teachers”)."],
            [False, "There is no automation job “mine_bitcoin”."],
            [False, "The exam needs a title and at least one usable question."],
            [False, "There is no exam with id 999."],
        ])
        self.assertEqual(data["questions"], [1, 2, 1])

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_phonepe_refunds_and_transaction_check(self):
        """PhonePe starts switched off; its merchant order ids name the order they pay; its webhook must carry
        SHA-256 of the username and password the admin chose. Refunds go back the way the money came (or to
        the wallet), a missing download is refunded by itself, and an order that cannot go back by itself
        waits for the admin. The transaction check starts on, every 5 minutes."""
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        script = r"""
        require 'site-layout.php';
        db(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
        db_prepare(db(), false);
        $off = ['to' => 'owner@example.test'];
        $on = $off + ['addon_phonepe' => '1', 'pp_client_id' => 'TESTPPCLIENT01', 'pp_client_secret' => 'secret-1', 'pp_hook_user' => 'hook', 'pp_hook_pass' => 'pass-1'];
        $out = ['off' => site_addon('phonepe', $off), 'ready_off' => pp_ready($off)[0], 'ready_nokeys' => pp_ready($off + ['addon_phonepe' => '1'])[0],
                'ready' => pp_ready($on)[0] === function_exists('curl_init')];
        $out['mode'] = [pp_mode($on), pp_mode(['pp_mode' => 'live']), pp_mode(['pp_mode' => 'x'])];
        $out['ids'] = [pp_valid_client_id('TESTPPCLIENT01'), pp_valid_client_id('bad id!'), pp_valid_client_id('abc')];
        $id = str_repeat('ab', 12);
        $m = pp_new_merchant_order_id($id);
        $out['moid'] = [pp_valid_merchant_order_id($m), substr($m, 0, 25) === $id . '-', strlen($m) <= 63, pp_valid_merchant_order_id('../x'),
                        pp_valid_merchant_order_id($id), pp_order_of('ffffffffffffffffffffffff-abcd1')];
        $good = hash('sha256', 'hook:pass-1');
        $out['auth'] = [pp_webhook_auth_ok($on, $good), pp_webhook_auth_ok($on, 'SHA256 ' . strtoupper($good)), pp_webhook_auth_ok($on, 'wrong'),
                        pp_webhook_auth_ok($on, ''), pp_webhook_auth_ok($off, 'x')];
        $out['hook'] = [pp_webhook($off, $good, '{}')[0], pp_webhook($on + ['_' => 1], 'wrong', '{}')[0]];
        $out['rf'] = [refund_options($off), refund_options(['rf_wait' => '5', 'rf_to' => 'wallet', 'rf_days' => '999', 'rf_trust' => '1', 'rf_download' => '0'])];
        $out['ac'] = [ac_options($off), ac_options(['ac_on' => '0', 'ac_every' => '7', 'ac_dupe' => '0'])];
        $order = ['id' => $id, 'product_id' => 'p1', 'pay_method' => 'upi', 'gw_payment' => '', 'gw_via' => '', 'email' => 'a@example.test'];
        $wallet = ['addon_wallet' => '1'];
        $out['where'] = [refund_where($off, $order), refund_where($wallet, $order), refund_where($wallet, ['pay_method' => 'online', 'gw_payment' => 'T1', 'gw_via' => 'phonepe'] + $order),
                         refund_where($wallet + $on, ['pay_method' => 'online', 'gw_payment' => 'T1', 'gw_via' => 'phonepe'] + $order),
                         refund_where($wallet + $on + ['rf_to' => 'wallet'], ['pay_method' => 'online', 'gw_payment' => 'T1', 'gw_via' => 'phonepe'] + $order),
                         refund_where($wallet, ['product_id' => 'wallet:topup'] + $order)];
        $out['counts'] = refund_waiting_counts();
        $out['cancelled'] = [refund_exam_cancelled(5), refund_cancelled_exams()];
        echo json_encode($out);
        """
        result = subprocess.run(["php", "-r", script], capture_output=True, text=True, cwd=HTML_SITE)
        data = json.loads(result.stdout)
        self.assertEqual([data["off"], data["ready_off"], data["ready_nokeys"], data["ready"]], [False, False, False, True])
        self.assertEqual(data["mode"], ["test", "live", "test"])
        self.assertEqual(data["ids"], [True, False, False])
        self.assertEqual(data["moid"], [True, True, True, False, False, None])
        self.assertEqual(data["auth"], [True, True, False, False, None])
        self.assertEqual(data["hook"][0], 503)
        self.assertEqual(data["rf"][0], {"exam_cancel": True, "download": True, "wait": 0, "to": "source", "days": 7, "trust": False})
        self.assertEqual(data["rf"][1], {"exam_cancel": True, "download": False, "wait": 0, "to": "wallet", "days": 365, "trust": True})
        self.assertEqual(data["ac"], [{"on": True, "every": 5, "mail": True, "dupe": True}, {"on": False, "every": 5, "mail": True, "dupe": False}])
        self.assertEqual(data["where"], ["", "wallet", "wallet", "bank", "wallet", ""])
        self.assertEqual(data["counts"], [0, 0, 0])
        self.assertEqual(data["cancelled"], [None, []])
        hook = (HTML_SITE / "payment-webhook.php").read_text(encoding="utf-8")
        self.assertIn("pp_webhook(", hook)
        store = (HTML_SITE / "phonepe-store.php").read_text(encoding="utf-8")
        start = store.index("function pp_webhook(")
        webhook = store[start:store.index("\n}\n", start)]
        self.assertLess(webhook.index("pp_webhook_auth_ok("), webhook.index("pp_check("))     # the Authorization first, then PhonePe is asked
        self.assertIn("hash_equals(", store)
        self.assertIn("O-Bearer ", store)

    def test_payment_webhook_and_cron_are_guarded(self):
        """payment-webhook.php takes only POSTs, checks Razorpay's signature before anything else, and
        unlocks an order only after asking Razorpay's API. cron.php needs the secret key on the web."""
        hook = (HTML_SITE / "payment-webhook.php").read_text(encoding="utf-8")
        self.assertLess(hook.index("'POST'"), hook.index("gw_webhook("))
        self.assertIn("hash_equals(hash_hmac('sha256', $raw, $secret), $signature)", hook)
        self.assertIn("form_rate_limited($dir, 'payment-webhook'", hook)
        store = (HTML_SITE / "pay-store.php").read_text(encoding="utf-8")
        start = store.index("function gw_webhook(")
        webhook = store[start:store.index("\n}\n", start)]
        self.assertLess(webhook.index("hash_equals("), webhook.index("gw_check_link("))
        self.assertIn("gw_order_of_reference(", webhook)
        cron = (HTML_SITE / "cron.php").read_text(encoding="utf-8")
        self.assertIn("hash_equals(", cron)
        self.assertIn("PHP_SAPI === 'cli'", cron)
        auto = (HTML_SITE / "auto-store.php").read_text(encoding="utf-8")
        self.assertIn("flock(", auto)                                        # one round at a time
        self.assertIn("auto_use_site()", auto)                               # emails link to the site an admin opened, not a guessed host
        admin = (HTML_SITE / "admin.php").read_text(encoding="utf-8")
        self.assertLess(admin.index("admin_csrf_ok()"), admin.index("admin_auto_post($action, $settings)"))
        self.assertLess(admin.index("admin_csrf_ok()"), admin.index("admin_pay_post($action, $settings)"))

    @skipUnless(shutil.which("php"), "PHP is not installed")
    def test_admin_two_step_sign_in(self):
        """After the right password, a 6-digit code is emailed (kept only as a hash), works once, for 10
        minutes, with 5 tries; emails are limited per sign-in and per person per hour. Backup codes work
        once each and are saved only as hashes. A session ends after 12 hours, after "Sign out everyone"
        and when the password changes. A trusted browser needs its secret, the same password and a date
        that has not passed. Runs on a copy of the website, so its private files stay out of the project."""
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        script = r'''<?php
$_SERVER['REMOTE_ADDR'] = '203.0.113.7'; $_SERVER['HTTP_HOST'] = 'school.example'; $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
require 'site-layout.php';
require 'admin-tools.php';
require 'security-store.php';
ini_set('session.save_path', sys_get_temp_dir());
session_start();
db(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
db_prepare(db(), false);
$mailFile = getenv('MAIL_FILE');
$lastCode = function () use ($mailFile) { preg_match_all('/^\s{4}(\d{6})\s*$/m', (string) @file_get_contents($mailFile), $m); return end($m[1]); };
$out = [];
$owner = ['to' => 'office@example.test, other@example.test', 'password' => 'owner-pass-1'];
$on = $owner + ['tfa_owner' => '1', 'tfa_email' => 'head@example.test'];
staff_save(['email' => 'tia@example.test', 'name' => 'Tia', 'role' => 'teacher'], 'teacher-pass-1');
$tia = staff_get('tia@example.test');
$out['needs'] = [sec_needs_code($owner, null), sec_needs_code($on, null), sec_needs_code($owner + ['tfa_staff' => '1'], $tia),
                 sec_needs_code($on, $tia), sec_needs_code($on + ['tfa_staff' => '1'], $tia), sec_needs_code($on + ['tfa_owner' => '0'], null)];
$out['email'] = [sec_owner_email($owner), sec_owner_email($on), sec_email_for($on, $tia), sec_owner_email(['to' => 'not an email'])];
$out['mask'] = [sec_mask_email('rajesh.k@gmail.com'), sec_mask_email('x'), sec_browser($_SERVER['HTTP_USER_AGENT']),
                sec_browser('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Version/17.0 Mobile/15E148 Safari/604.1')];

// The code: emailed, hashed in the session, 5 tries, 10 minutes, once.
$out['start'] = sec_pending_start($on, null);
$code = $lastCode();
$p = $_SESSION['tfa'];
$out['stored'] = [strlen($code), $p['who'], strpos(json_encode($_SESSION), $code) === false, strlen($p['hash']), isset($_SESSION['admin'])];
$out['mail_to'] = strpos(file_get_contents($mailFile), 'To: head@example.test') !== false;
$wrong = $code === '000000' ? '111111' : '000000';
$out['wrong'] = sec_pending_check($on, $wrong);
$_SESSION['tfa']['expires'] = time() - 1;
$out['expired'] = sec_pending_check($on, $code);
$_SESSION['tfa']['expires'] = time() + 600;
$out['right'] = sec_pending_check($on, substr($code, 0, 3) . '-' . substr($code, 3));
// resend: a minute apart, 4 emails per sign-in
$out['resend_soon'] = sec_pending_send($on, null);
$sends = [];
for ($i = 0; $i < 4; $i++) {
    $_SESSION['tfa']['sent'] = array_map(function ($t) { return $t - 61; }, $_SESSION['tfa']['sent']);
    $sends[] = sec_pending_send($on, null);
}
$out['resends'] = $sends;
$out['old_code_dead'] = sec_pending_check($on, $code)[0] && $code !== $lastCode();
// 5 wrong codes end the step
sec_pending_start($on, null);
$c = $lastCode();
for ($i = 0; $i < 5; $i++) {
    $r = sec_pending_check($on, $c === '000000' ? '111111' : '000000');
}
$out['five'] = [$r, isset($_SESSION['tfa'])];
// 15 minutes for the whole step
sec_pending_start($on, null);
$_SESSION['tfa']['started'] = time() - 901;
$out['pending_timeout'] = sec_pending() === null;
// at most 10 emails an hour for one person, from any browser
$n = 0;
for ($i = 0; $i < 5; $i++) {
    $n += sec_pending_start($on, null) === '' ? 1 : 0;
}
$out['hour_limit'] = [$n, sec_pending_start($on, null)];
$out['staff_unaffected'] = sec_pending_start($on + ['tfa_staff' => '1'], $tia);

// Backup codes: 10, shown once, kept as hashes, each works once.
list($saved, $codes) = sec_backup_new($on);
tools_save_settings($saved);
$file = file_get_contents('contact-settings.php');
$out['backup'] = [count(array_unique($codes)), preg_match('/^[a-z2-9]{4}-[a-z2-9]{4}$/', $codes[0]), strpos($file, $codes[0]) === false, sec_backup_left($saved)];
$out['backup_use'] = [sec_backup_use($saved, strtoupper(str_replace('-', ' ', $codes[0]))), sec_backup_use($saved, $codes[0]),
                      sec_backup_use($saved, 'abcd-efgh'), sec_backup_left(contact_settings_fresh())];
// a backup code in the sign-in box (the main admin only)
sec_pending_start(contact_settings_fresh(), null);
$out['backup_signin'] = sec_pending_check(contact_settings_fresh(), $codes[1]);

// Sessions: 12 hours, "sign out everyone", a new password.
$s = contact_settings_fresh();
sec_sign_in($s, null, 'code');
$out['session_ok'] = [sec_session_problem($s, null), $_SESSION['admin'], $_SESSION['gen'], isset($_SESSION['tfa'])];
$_SESSION['since'] = time() - 43201;
$out['session_12h'] = sec_session_problem($s, null);
$_SESSION['since'] = time();
$out['session_gen'] = sec_session_problem(['sess_gen' => '1'] + $s, null);
$s2 = $s; $s2['password'] = 'changed-pass-2';
$out['session_pw'] = sec_session_problem($s2, null);
$tag = sec_pw_tag($on, $tia);
staff_set_password('tia@example.test', 'teacher-pass-2');
$out['staff_tag'] = [$tag !== sec_pw_tag($on, staff_get('tia@example.test')), $tag !== substr(hash('sha256', 'teacher-pass-1'), 0, 32), strlen($tag)];

// Trusted browsers: only a matching secret, the same person and password, and not expired.
$token = str_repeat('ab', 32);
foreach ([['aaaaaaaaaaaaaaaaaaaa', time() + 3600, sec_pw_tag($s, null)], ['bbbbbbbbbbbbbbbbbbbb', time() - 1, sec_pw_tag($s, null)],
          ['cccccccccccccccccccc', time() + 3600, 'old-password-tag']] as list($id, $exp, $pt)) {
    db_insert('site_trusted', ['id' => $id, 'token_hash' => hash('sha256', $token), 'who' => 'owner', 'pw_tag' => $pt, 'created_at' => db_now(),
                               'expires_at' => db_now($exp), 'last_used' => db_now(), 'ip' => '', 'agent' => '']);
}
$try = function ($cookie, $settings) { $_COOKIE = [sec_trust_cookie('owner') => $cookie]; return sec_trust_ok($settings, null); };
$out['trust'] = [$try('aaaaaaaaaaaaaaaaaaaa.' . $token, $s), $try('aaaaaaaaaaaaaaaaaaaa.' . str_repeat('cd', 32), $s), $try('bbbbbbbbbbbbbbbbbbbb.' . $token, $s),
                 $try('cccccccccccccccccccc.' . $token, $s), $try('aaaaaaaaaaaaaaaaaaaa.' . $token, ['tfa_trust' => '0'] + $s),
                 $try("aaaaaaaaaaaaaaaaaaaa.$token' OR 1=1", $s), $_COOKIE ? 1 : 0];
$_COOKIE = [];
$out['trust_list'] = count(sec_trusted_list('owner'));      // the expired one is removed
$out['forget'] = [sec_trust_forget('aaaaaaaaaaaaaaaaaaaa', 'staff:tia@example.test'), sec_trust_forget('aaaaaaaaaaaaaaaaaaaa', 'owner'), sec_trust_forget(null)];

// The history: newest first.
$h = sec_history(3);
$out['history'] = [count(sec_history(500)) > 10, $h[0]['event'], $h[0]['who'], in_array('code_wrong', array_column(sec_history(500), 'event'), true)];
echo json_encode($out, JSON_UNESCAPED_UNICODE);
'''
        with tempfile.TemporaryDirectory() as tmp:
            site = Path(tmp) / "public_html"
            shutil.copytree(HTML_SITE, site, ignore=shutil.ignore_patterns("assets", "*.zip", "contact-settings.php", "contact-messages"))
            (site / "contact-settings.php").write_text("<?php return [];")
            (site / "t.php").write_text(script)
            mail = Path(tmp) / "mail.txt"
            sendmail = Path(tmp) / "sendmail.sh"
            sendmail.write_text(f'#!/bin/sh\ncat >> "{mail}"\n')
            sendmail.chmod(0o700)
            result = subprocess.run(["php", "-d", f"sendmail_path={sendmail}", "-d", "error_reporting=-1", "t.php"], cwd=site,
                                    capture_output=True, text=True, timeout=120, env={**os.environ, "MAIL_FILE": str(mail)})
            self.assertEqual(result.returncode, 0, result.stderr + result.stdout)
            self.assertNotIn("Warning", result.stdout + result.stderr)
            data = json.loads(result.stdout)
            self.assertTrue((Path(tmp) / "contact-messages" / "security.key").exists())    # the private folder, outside public_html
        self.assertEqual(data["needs"], [False, True, False, False, True, True])          # staff need a code only when the owner's is on too
        self.assertEqual(data["email"], ["office@example.test", "head@example.test", "tia@example.test", ""])
        self.assertEqual(data["mask"], ["r•••@gmail.com", "", "Chrome on Windows", "Safari on iPhone / iPad"])
        self.assertEqual(data["start"], "")
        self.assertEqual(data["stored"], [6, "owner", True, 64, False])                    # the code is not in the session; not signed in yet
        self.assertTrue(data["mail_to"])
        self.assertEqual(data["wrong"], [False, "That code is not right. 4 tries left.", False])
        self.assertIn("expired", data["expired"][1])
        self.assertEqual(data["right"], [True, "", False])
        self.assertIn("Please wait", data["resend_soon"])
        self.assertEqual(data["resends"][:3], ["", "", ""])
        self.assertIn("No more emails", data["resends"][3])
        self.assertFalse(data["old_code_dead"])
        self.assertEqual(data["five"], [[False, "Too many wrong codes. Please sign in again with your password.", False], False])
        self.assertTrue(data["pending_timeout"])
        self.assertEqual(data["hour_limit"][0], 4)                                         # 10 emails an hour in all
        self.assertIn("Too many codes", data["hour_limit"][1])
        self.assertEqual(data["staff_unaffected"], "")
        self.assertEqual(data["backup"], [10, 1, True, 10])
        self.assertEqual(data["backup_use"], [True, False, False, 9])
        self.assertEqual(data["backup_signin"], [True, "", True])
        self.assertEqual(data["session_ok"], ["", True, "0", False])
        self.assertIn("12 hours", data["session_12h"])
        self.assertIn("Everyone was signed out", data["session_gen"])
        self.assertIn("password was changed", data["session_pw"])
        self.assertEqual(data["staff_tag"], [True, True, 32])
        self.assertEqual(data["trust"], [True, False, False, False, False, False, 1])
        self.assertEqual(data["trust_list"], 2)
        self.assertEqual(data["forget"], [0, 1, 1])                                       # a teacher cannot forget the owner's browser
        self.assertEqual(data["history"], [True, "signed_in", "owner", True])

    def test_two_step_sign_in_is_wired_in(self):
        """The code step never marks the session as signed in; its forms check the token; Security is for
        the main admin only (not System admins); every page checks the session first."""
        admin = (HTML_SITE / "admin.php").read_text(encoding="utf-8")
        login = admin[admin.index("if ($action === 'login')"):admin.index("} elseif ($action === 'staff_reset')")]
        self.assertNotIn("$_SESSION['admin']", login)
        self.assertIn("sec_pending_start(", login)
        self.assertIn("sec_needs_code(", login)
        self.assertLess(admin.index("sec_session_problem("), admin.index("$view = in_array("))
        page = (HTML_SITE / "admin-security.php").read_text(encoding="utf-8")
        post = page[page.index("function admin_tfa_post("):page.index("function admin_tfa_page(")]
        self.assertLess(post.index("admin_csrf_ok()"), post.index("sec_pending_check("))
        self.assertIn("form_rate_limited($dir, 'admin-code'", post)
        school = (HTML_SITE / "admin-school.php").read_text(encoding="utf-8")
        self.assertLess(school.index("$section === 'main'"), school.index("$staff['role'] === 'admin'"))
        self.assertIn("'security' => 'main'", school)
        store = (HTML_SITE / "security-store.php").read_text(encoding="utf-8")
        self.assertIn("'samesite' => 'Strict'", store)
        self.assertIn("'httponly' => true", store)
        self.assertIn("random_int(0, 999999)", store)
        portal = (HTML_SITE / "admin-portal.php").read_text(encoding="utf-8")
        reset = portal[portal.index("function admin_reset_post("):]
        self.assertNotIn("$_SESSION['admin'] = true", reset)
        self.assertIn("sec_sign_in(", reset)
        tools = (HTML_SITE / "admin-tools.php").read_text(encoding="utf-8")
        for key in ("'tfa_owner'", "'tfa_email'", "'tfa_staff'", "'tfa_trust'", "'tfa_alert'", "'tfa_backup'", "'tfa_backup_salt'", "'sess_gen'"):
            self.assertIn(key, tools)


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
                                                    "admin-exams.php", "exam-store.php", "site-layout.php", "site-db.php",
                                                    "admin-extras.php", "cert-store.php", "reply-store.php",
                                                    "admin-shop.php", "shop-store.php", "db-export.php",
                                                    "school-store.php", "admin-school.php", "portal-store.php", "admin-portal.php",
                                                    "pay-store.php", "admin-pay.php", "auto-store.php", "admin-auto.php",
                                                    "phonepe-store.php", "refund-store.php",
                                                    "security-store.php", "admin-security.php",
                                                    "slides-store.php", "admin-slides.php", "admin-super.php",
                                                    "chat-store.php", "admin-chat.php", "vault-store.php", "admin-vault.php",
                                                    "share-store.php", "admin-share.php", "earn-store.php", "admin-earn.php", "timing-store.php", "admin-timing.php", "admin-tm.php", "teacher-module-bridge.php", "db-copies.php"}]
        self.assertIn("index.html", public)
        for name in ("payment-webhook.php", "cron.php"):
            self.assertIn(name, public)
        denied = re.search(r'<FilesMatch "(.+)">', self.text).group(1)
        for name in ("pay-store.php", "admin-pay.php", "auto-store.php", "admin-auto.php", "portal-store.php", "admin-portal.php",
                     "phonepe-store.php", "refund-store.php",
                     "security-store.php", "admin-security.php", "security.key", "security.lock",
                     "slides-store.php", "admin-slides.php", "admin-super.php", "chat-store.php", "admin-chat.php",
                     "vault-store.php", "admin-vault.php", "share-store.php", "admin-share.php", "earn-store.php", "admin-earn.php", "timing-store.php", "admin-timing.php", "admin-tm.php", "teacher-module-bridge.php"):
            self.assertRegex(name, denied)
        self.assertIn("chat.php", public)
        for path in public:
            self.assertRegex(path, rf"^({pattern})$")

    def test_code_and_settings_stay_private(self):
        self.assertIn("RewriteRule ^(exam_portal|deploy|app|api)(/|$) - [F,L]", self.text)
        self.assertIn("RewriteRule ^teacher_enterprise_module(/|$) - [F,L]", self.text)   # only from the cPanel zip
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


class RegistrationCodeAiKeysShopClassTests(TestCase):
    """The email code at registration, the OpenRouter / free AI / other AI keys, and the shop by class."""

    def php(self, script):
        result = subprocess.run(["php", "-d", "error_reporting=-1", "-d", "display_errors=stderr", "-r", script],
                                capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stderr.strip(), "")
        return json.loads(result.stdout)

    def test_registration_asks_for_the_emailed_code(self):
        page = (HTML_SITE / "register.php").read_text(encoding="utf-8")
        self.assertIn("register_email_check($settings, $dir, $email, $first)", page)
        self.assertIn("random_int(100000, 999999)", page)
        self.assertIn("hash_hmac('sha256'", page)
        self.assertIn("time() + 600", page)                       # the code lasts 10 minutes
        self.assertIn("form_rate_limited($dir, 'register_code', 8", page)
        # The account is only counted (and made) once the code is right.
        self.assertLess(page.index("register_email_check($settings"), page.index("form_rate_limited($dir, 'register', 5);"))
        html = (HTML_SITE / "register.html").read_text(encoding="utf-8")
        self.assertIn('data-code-step hidden', html)
        self.assertIn('autocomplete="one-time-code"', html)
        self.assertIn("data-resend-code", html)
        data = self.php(r"""
        require 'contact-storage.php';
        echo json_encode(['addon' => ADDONS['regcode'], 'on' => site_addon('regcode', []), 'off' => site_addon('regcode', ['addon_regcode' => '0'])]);
        """)
        self.assertEqual(data["addon"][0], "Email code at registration")
        self.assertTrue(data["on"])                               # on unless the admin turns it off
        self.assertFalse(data["off"])
        tools = (HTML_SITE / "admin-tools.php").read_text(encoding="utf-8")
        for key in ("'addon_regcode'", "'openrouter_key'", "'free_service'", "'free_key'", "'custom_url'", "'custom_key'", "'custom_model'"):
            self.assertIn(key, tools)

    def test_every_ai_service_can_be_added_and_asked_in_turn(self):
        data = self.php(r"""
        require 'exam-store.php';
        $s = ['gemini_key' => 'AIzaTest-0123456789abcdefghij', 'openrouter_key' => 'sk-or-v1-test', 'free_service' => 'groq',
              'free_key' => 'gsk_test', 'custom_service' => 'url', 'custom_url' => 'https://api.example.com/v1', 'custom_name' => 'My AI',
              'custom_key' => 'k-test'];
        $groqOnly = ['free_service' => 'groq', 'free_key' => 'gsk_test'];
        $urls = ['https://api.example.com/v1', 'http://api.example.com/v1', 'https://localhost/v1', 'https://api.groq.com/openai/v1',
                 'https://10.0.0.5/v1', 'https://user:pw@api.example.com/v1', 'https://api.example.com/v1?x=1', 'https://intranet/v1'];
        $models = [['id' => 'z-big', 'free' => false, 'json' => true, 'ctx' => 900000],
                   ['id' => 'meta-llama/llama-3.3-70b-instruct:free', 'free' => true, 'json' => true, 'ctx' => 131072],
                   ['id' => 'small:free', 'free' => true, 'json' => false, 'ctx' => 8000]];
        usort($models, 'oai_model_cmp');
        echo json_encode([
            'names' => array_keys(AI_NAMES),
            'order' => ai_preference($s),
            'first' => ai_preference($s + ['ai_first' => 'free']),
            'pdf' => ai_pdf_ready($s), 'pdfGroq' => ai_pdf_ready($groqOnly),
            'label' => [ai_name('free', $s), ai_name('custom', $s), ai_name('openrouter', $s)],
            'from' => [ai_from_name('Groq', $s), ai_from_name('OpenRouter', $s), ai_from_name('nobody', $s)],
            'urls' => array_map('oai_url_ok', $urls),
            'free' => array_keys(AI_FREE_SERVICES), 'other' => array_keys(AI_OTHER_SERVICES),
            'can' => [ai_can('free', ['file' => 'x.pdf']), ai_can('openrouter', ['file' => 'x.pdf']), ai_can('free', ['prompt' => 'hi'])],
            'ranked' => array_column($models, 'id'),
            'noUrl' => isset(ai_keys(['free_key' => 'x'])['free']),
        ]);
        """)
        self.assertEqual(data["names"], ["gemini", "claude", "openrouter", "free", "custom"])
        self.assertEqual(data["order"], ["gemini", "openrouter", "free", "custom"])
        self.assertEqual(data["first"], ["free", "gemini", "openrouter", "custom"])
        self.assertEqual(data["pdf"], ["gemini", "openrouter"])   # free AI services read text only
        self.assertEqual(data["pdfGroq"], [])
        self.assertEqual(data["label"], ["Groq", "My AI", "OpenRouter"])
        self.assertEqual(data["from"], ["free", "openrouter", ""])
        self.assertEqual(data["urls"], [True, False, False, True, False, False, False, False])
        for name in ("groq", "cerebras", "mistral", "nvidia", "sambanova"):
            self.assertIn(name, data["free"])
        for name in ("openai", "deepseek", "xai", "url"):
            self.assertIn(name, data["other"])
        self.assertEqual(data["can"], [False, True, True])
        self.assertEqual(data["ranked"][0], "meta-llama/llama-3.3-70b-instruct:free")   # free and known good first
        self.assertEqual(data["ranked"][-1], "z-big")                                    # paid last
        self.assertFalse(data["noUrl"])                           # a free key without its service is not used

    def test_admin_ai_page_has_a_box_for_each_service(self):
        admin = (HTML_SITE / "admin.php").read_text(encoding="utf-8")
        for p in ("openrouter", "free", "custom"):
            self.assertIn(f"admin_ai_oai_box($csrf, $settings, '{p}')", admin)
        exams = (HTML_SITE / "admin-exams.php").read_text(encoding="utf-8")
        self.assertIn("case 'ai_models':", exams)
        self.assertIn("oai_key_check(", exams)
        self.assertIn('value="ai_models" formnovalidate', exams)
        js = (HTML_SITE / "assets" / "site.js").read_text(encoding="utf-8")
        self.assertIn("select[data-ai-url-toggle]", js)
        self.assertIn("need_code", js)

    def test_shop_items_are_for_some_classes_or_every_class(self):
        data = self.php(r"""
        require 'shop-store.php';
        $c = function ($t) { return shop_item_classes($t); };
        echo json_encode([
            'parse' => [$c('9-12'), $c('9 to 10'), $c('Class 10'), $c('9, 10'), $c(['9', '10', 'x']), $c('College'), $c(''), $c('0, 13, 99')],
            'label' => [shop_classes_label('10'), shop_classes_label('9,10'), shop_classes_label('9-12'), shop_classes_label('College'), shop_classes_label('')],
            'text' => [shop_classes_text(['10', '9', '9']), shop_classes_text([]), shop_classes_text(' Class 8 ')],
            'for' => [shop_for_class(['class_level' => '9,10'], 9), shop_for_class(['class_level' => '9,10'], 12), shop_for_class(['class_level' => ''], 12),
                      shop_for_class(['class_level' => 'College'], 5)],
        ]);
        """)
        self.assertEqual(data["parse"], [[9, 10, 11, 12], [9, 10], [10], [9, 10], [9, 10], [], [], []])
        self.assertEqual(data["label"], ["Class 10", "Classes 9, 10", "Classes 9–12", "College", ""])
        self.assertEqual(data["text"], ["9, 10", "", "Class 8"])
        self.assertEqual(data["for"], [True, False, True, True])

    def test_shop_shows_everything_to_visitors_and_the_class_first_to_students(self):
        shop = (HTML_SITE / "shop.php").read_text(encoding="utf-8")
        self.assertIn("shop_for_class($p, $classFilter)", shop)
        self.assertIn("$classParam === 'all' ? 0", shop)
        self.assertIn("See all classes", shop)
        self.assertIn('name="class" data-autosubmit', shop)
        self.assertIn("shop_classes_label(", shop)
        admin = (HTML_SITE / "admin-shop.php").read_text(encoding="utf-8")
        self.assertIn('name="item_classes[]"', admin)
        self.assertIn("shop_classes_text($_POST['item_classes'] ?? '')", admin)
        storage = (HTML_SITE / "contact-storage.php").read_text(encoding="utf-8")
        self.assertRegex(storage, r"FORM_LIST_FIELDS = \[[^\]]*'item_classes'")


@skipUnless(shutil.which("php"), "PHP is not installed")
class ExamVaultTests(TestCase):
    """Exam Vault: each exam belongs to the person who made it; teachers open only their own; a vault password of their own."""

    def php(self, script):
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        result = subprocess.run(["php", "-d", "error_reporting=-1", "-d", "display_errors=stderr", "-r", script],
                                capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stderr.strip(), "")
        return json.loads(result.stdout)

    def test_teachers_see_only_their_own_exams(self):
        data = self.php(r"""
        require 'site-layout.php';
        db(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
        db_prepare(db(), false);
        $out = ['schema' => DB_SCHEMA_VERSION, 'default' => exam_defaults()['owner'],
                'columns' => [in_array('owner', db_columns_of(db(), 'site_exams'), true), in_array('vault_hash', db_columns_of(db(), 'site_staff'), true)]];
        student_create(['email' => 'mitu@example.test', 'first_name' => 'Mitu', 'last_name' => 'Roy', 'learner_type' => 'school',
                        'board' => 'CBSE', 'class_level' => '10'], 'secret-pass-1');
        $ids = [];
        foreach (['' => 'Admin exam', 'T1@Example.test' => 'One', 't2@example.test' => 'Two'] as $owner => $title) {
            $e = exam_save(['title' => $title, 'class_level' => '10', 'board' => 'CBSE', 'published' => true, 'fee_paise' => 0, 'owner' => $owner] + exam_defaults());
            exam_add_items($e['id'], [['type' => 'fill_blank', 'question' => 'Q', 'answer' => '7']]);
            list($a) = attempt_start(exam_get($e['id']), student_get('mitu@example.test'));
            attempt_finish($a, []);
            cert_create(['email' => 'mitu@example.test', 'name' => 'Mitu', 'title' => 'C', 'course' => $title, 'exam_id' => $e['id'], 'attempt_id' => $a['id']]);
            $ids[$title] = [$e['id'], $a['id']];
        }
        cert_create(['email' => 'mitu@example.test', 'name' => 'Mitu', 'title' => 'C', 'course' => 'By hand']);
        $out['owners'] = array_map(function ($e) { return $e['owner']; }, array_values(exams_all()));
        $view = function () use ($ids) {
            return ['exams' => array_values(array_map(function ($e) { return $e['title']; }, exams_visible())),
                    'results' => count(results_visible(results_all())), 'certs' => count(certs_visible(certs_all())),
                    'ids' => exam_visible_ids(), 'two' => exam_visible($ids['Two'][0]), 'get' => (bool) exam_get_visible($ids['Two'][0]),
                    'attempt' => attempt_visible($ids['Two'][1]), 'bad' => attempt_visible('nope')];
        };
        $out['admin'] = $view();                                // outside the admin, and for the main admin: every exam
        $GLOBALS['exam_viewer'] = 't1@example.test';
        $out['t1'] = $view();
        $GLOBALS['exam_viewer'] = 'T2@example.test';
        $out['t2'] = $view();
        unset($GLOBALS['exam_viewer']);
        echo json_encode($out);
        """)
        self.assertEqual(data["schema"], "21")
        self.assertEqual(data["default"], "")
        self.assertEqual(data["columns"], [True, True])
        self.assertEqual(data["owners"], ["t2@example.test", "t1@example.test", ""])     # emails kept in small letters
        self.assertEqual(data["admin"]["exams"], ["Two", "One", "Admin exam"])
        self.assertEqual([data["admin"]["results"], data["admin"]["certs"], data["admin"]["ids"]], [3, 4, None])
        self.assertTrue(data["admin"]["two"] and data["admin"]["get"] and data["admin"]["attempt"])
        self.assertEqual(data["t1"]["exams"], ["One"])
        self.assertEqual([data["t1"]["results"], data["t1"]["certs"]], [1, 1])          # their own (a certificate the admin made by hand is the admin's)
        self.assertFalse(data["t1"]["two"] or data["t1"]["get"] or data["t1"]["attempt"] or data["t1"]["bad"])
        self.assertEqual(data["t2"]["exams"], ["Two"])
        self.assertTrue(data["t2"]["two"] and data["t2"]["get"] and data["t2"]["attempt"])

    def test_vault_password_opens_for_thirty_minutes(self):
        data = self.php(r"""
        require 'contact-storage.php';
        require 'vault-store.php';
        $_SESSION = [];
        $settings = ['password' => 'test-admin-pass', 'vault_hash' => password_hash('vault-pass-1', PASSWORD_DEFAULT)];
        $out = ['closed' => vault_is_open($settings, null)];
        vault_open_now($settings, null);
        $out['open'] = vault_is_open($settings, null);
        $_SESSION['vault']['until'] = time() - 1;              // 30 minutes without opening an exam page
        $out['idle'] = vault_is_open($settings, null);
        vault_open_now($settings, null);
        $other = $settings;
        $other['vault_hash'] = password_hash('another-pass', PASSWORD_DEFAULT);   // changed (or cleared) elsewhere
        $out['changed'] = vault_is_open($other, null);
        $out['cleared'] = vault_is_open(['vault_hash' => ''] + $settings, null);
        $out['teacher'] = vault_is_open($settings, ['email' => 't1@example.test', 'password' => '']);   // another person's session
        vault_lock();
        $out['locked'] = vault_is_open($settings, null);
        $out['off'] = vault_is_open(['addon_vault' => '0'] + $settings, null);
        $out['problems'] = [vault_new_password_problem($settings, null, 'short', 'short'),
                            vault_new_password_problem($settings, null, 'test-admin-pass', 'test-admin-pass'),
                            vault_new_password_problem($settings, null, 'vault-pass-2', 'vault-pass-3'),
                            vault_new_password_problem($settings, null, 'vault-pass-2', 'vault-pass-2')];
        $_GET = ['view' => 'exam', 'id' => '7', 'x"y' => 'bad', 'q' => ['array']];
        vault_remember_next();
        $out['next'] = vault_take_next();
        $out['again'] = vault_take_next();
        $out['addon'] = [ADDONS['vault'][0], site_addon('vault', [])];
        echo json_encode($out);
        """)
        self.assertFalse(data["closed"])
        self.assertTrue(data["open"])
        for key in ("idle", "changed", "cleared", "teacher", "locked"):
            self.assertFalse(data[key], key)
        self.assertTrue(data["off"])                           # the add-on off: no vault password
        self.assertIn("at least 6", data["problems"][0])
        self.assertIn("not your sign-in password", data["problems"][1])
        self.assertIn("not the same", data["problems"][2])
        self.assertEqual(data["problems"][3], "")
        self.assertEqual(data["next"], {"view": "exam", "id": "7"})       # only plain names and words go back into the link
        self.assertEqual(data["again"], {"view": "exams"})
        self.assertEqual(data["addon"], ["Exam Vault password", True])

    def test_every_exam_page_and_form_goes_through_the_vault(self):
        admin = (HTML_SITE / "admin.php").read_text(encoding="utf-8")
        # The checks run before any form is handled and before any download.
        guard = admin.index("vault_request_problem($view)")
        lock = admin.index("vault_is_open($settings, $staff)")
        self.assertLess(guard, admin.index("if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {"))
        self.assertLess(lock, admin.index("if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {"))
        self.assertIn("$GLOBALS['exam_viewer'] = $signedIn && $staff && $staff['role'] !== 'admin'", admin)
        # No admin page lists every exam, result or certificate unfiltered.
        for name in ("admin-exams.php", "admin-extras.php", "admin-portal.php", "admin-school.php", "admin-vault.php"):
            text = (HTML_SITE / name).read_text(encoding="utf-8")
            self.assertNotRegex(text, r"foreach \((array_reverse\()?(exams_all|certs_all)\(\)", name)
            self.assertNotRegex(text, r"\$\w+ = (exams_all|certs_all)\(\);", name)
            for line in text.splitlines():
                if "results_all()" in line and "results_visible(" not in line:
                    self.assertIn("'Exam ID'] === $id", line, f"{name}: {line.strip()}")   # one exam, already checked
        # Every exam the admin reads by a number from the form or the link is checked.
        for name in ("admin-exams.php", "admin-extras.php", "admin-portal.php"):
            text = (HTML_SITE / name).read_text(encoding="utf-8")
            self.assertNotRegex(text, r"exam_get\(\$_(POST|GET)", name)
        tools = (HTML_SITE / "admin-tools.php").read_text(encoding="utf-8")
        for key in ("'addon_vault'", "'vault_hash'", "'vault-store.php'", "'admin-vault.php'"):
            self.assertIn(key, tools)
        vault = (HTML_SITE / "vault-store.php").read_text(encoding="utf-8")
        self.assertIn("const VAULT_IDLE_SECONDS = 1800;", vault)
        self.assertIn("const VAULT_MAX_WRONG = 5;", vault)
        self.assertIn("password_hash($password, PASSWORD_DEFAULT)", vault)
        self.assertIn("hash_equals((string) $c['hash'], sec_code_hash($code", vault)


class TeacherShareEarnTests(TestCase):
    """Exams shared between teachers (ask, share code, the admin's lock), teachers' earnings and payouts, and teachers' own data."""

    def php(self, script):
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        result = subprocess.run(["php", "-d", "error_reporting=-1", "-d", "display_errors=stderr", "-d", "sendmail_path=/bin/true", "-r", script],
                                capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stderr.strip(), "")
        return json.loads(result.stdout)

    SETUP = r"""
        $_SERVER['HTTP_HOST'] = 'example.test';
        require 'site-layout.php';
        require_once 'share-store.php';
        require_once 'earn-store.php';
        db(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
        db_prepare(db(), false);
        $limits = contact_storage_dir() . '/security-limits.json';     // this test's own hourly limits start again on every run
        if (is_file($limits)) {
            $kept = json_decode((string) file_get_contents($limits), true) ?: [];
            foreach (['payout_ask|t1@example.test', 'share_ask|t2@example.test', 'share_code|t1@example.test', 'share_code|t2@example.test'] as $k) {
                unset($kept[hash('sha256', $k)]);
            }
            file_put_contents($limits, json_encode($kept));
        }
        staff_save(['email' => 't1@example.test', 'name' => 'Tara', 'role' => 'teacher', 'permissions' => ['exams']], 'teacher-one-pass');
        staff_save(['email' => 't2@example.test', 'name' => 'Toby', 'role' => 'teacher', 'permissions' => ['exams']], 'teacher-two-pass');
        $ids = [];
        foreach (['' => 'Admin exam', 't1@example.test' => 'One', 't2@example.test' => 'Two'] as $owner => $title) {
            $e = exam_save(['title' => $title, 'class_level' => '10', 'board' => 'CBSE', 'published' => true, 'fee_paise' => 1000, 'owner' => $owner] + exam_defaults());
            exam_add_items($e['id'], [['type' => 'fill_blank', 'question' => 'Q of ' . $title, 'answer' => '7']]);
            $ids[$title] = (int) $e['id'];
        }
        $t2 = staff_get('t2@example.test');
        $settings = ['to' => 'owner@example.test'];
    """

    def test_sharing_rules(self):
        data = self.php(self.SETUP + r"""
        $out = [];
        $GLOBALS['exam_viewer'] = 't2@example.test';
        $one = exam_get($ids['One']);
        $out['before'] = [exam_can_read($one), (bool) exam_get_readable($ids['One']), exam_can_read(exam_get($ids['Two']))];
        $out['catalog'] = array_column(share_catalog('t2@example.test'), 'title');
        $out['ask'] = [share_ask($settings, $one, $t2, 'please'), share_ask($settings, $one, $t2, 'again')];
        $out['pending'] = exam_can_read($one);
        $out['decide_by_t2'] = share_decide($settings, $one, 't2@example.test', 'open');      // not their exam
        $GLOBALS['exam_viewer'] = 't1@example.test';
        $out['waiting_t1'] = count(share_waiting());
        $out['decide'] = share_decide($settings, $one, 't2@example.test', 'open');
        $GLOBALS['exam_viewer'] = 't2@example.test';
        $out['after'] = [exam_can_read($one), exam_visible($one)];          // read, never own
        share_set_locked($ids['One'], true);
        $out['locked'] = [exam_can_read($one), in_array('One', array_column(share_catalog('t2@example.test'), 'title'), true),
                          share_ask($settings, exam_get($ids['Admin exam']), $t2, '') === '' ];
        share_set_locked($ids['One'], false);
        $out['unlocked'] = exam_can_read($one);
        $out['code'] = [share_set_code($ids['Two'], 'abc'), share_set_code($ids['Two'], 'blue-river-42'), share_settings($ids['Two'])['code'],
                        strpos(share_settings($ids['Two'])['hash'], 'blue') === false];
        $GLOBALS['exam_viewer'] = 't1@example.test';
        $t1 = staff_get('t1@example.test');
        $out['try'] = [share_try_code(exam_get($ids['Two']), $t1, 'wrong-one'), share_try_code(exam_get($ids['Two']), $t1, 'blue-river-42')];
        $out['t1_reads_two'] = exam_can_read(exam_get($ids['Two']));
        exam_delete($ids['Two']);
        $out['deleted'] = (int) db_value('SELECT COUNT(*) FROM site_exam_access WHERE exam_id = ?', [$ids['Two']]) + (int) db_value('SELECT COUNT(*) FROM site_exam_share WHERE exam_id = ?', [$ids['Two']]);
        unset($GLOBALS['exam_viewer']);
        $out['admin_reads'] = exam_can_read($one);
        echo json_encode($out);
        """)
        self.assertEqual(data["before"], [False, False, True])
        self.assertEqual(data["catalog"], ["One", "Admin exam"])                 # titles of others' exams, never their own
        self.assertEqual(data["ask"][0], "")
        self.assertIn("asked already", data["ask"][1])
        self.assertFalse(data["pending"])
        self.assertIn("Only the owner", data["decide_by_t2"])
        self.assertEqual([data["waiting_t1"], data["decide"]], [1, ""])
        self.assertEqual(data["after"], [True, False])
        self.assertEqual(data["locked"], [False, False, True])
        self.assertTrue(data["unlocked"])
        self.assertIn("at least", data["code"][0])
        self.assertEqual(data["code"][1:], ["", True, True])
        self.assertIn("not right", data["try"][0])
        self.assertEqual(data["try"][1], "")
        self.assertTrue(data["t1_reads_two"])
        self.assertEqual(data["deleted"], 0)
        self.assertTrue(data["admin_reads"])

    def test_earnings_and_payouts(self):
        data = self.php(self.SETUP + r"""
        $order = function ($exam, $student, $status, $when) {
            $id = store_id(12);
            db_insert('site_orders', ['id' => $id, 'product_id' => 'exam:' . $exam, 'product_title' => 'Exam fee', 'email' => $student, 'name' => 'S',
                'amount_paise' => 1000, 'status' => $status, 'utr' => '', 'screenshot' => '', 'ai_verdict' => '', 'ai_notes' => '', 'ai_name' => '',
                'admin_note' => '', 'downloads' => 0, 'created_at' => $when, 'decided_at' => $when]);
            return $id;
        };
        $out = ['since_set' => earn_sync($settings)];                       // the first sync starts the earnings
        $order($ids['One'], 'a@example.test', 'approved', db_now(time() - 86400));   // before the start: not counted
        $o1 = $order($ids['One'], 'b@example.test', 'approved', db_now());
        $order($ids['One'], 'c@example.test', 'approved', db_now());
        $order($ids['One'], 'd@example.test', 'submitted', db_now());
        $order($ids['Admin exam'], 'e@example.test', 'approved', db_now());
        $out['added'] = [earn_sync($settings), earn_sync($settings)];
        $t = earn_totals('t1@example.test');
        $out['t1'] = [$t['today'], $t['month'], $t['earned'], $t['balance'], $t['students_today']];
        $out['admin_share'] = (int) db_value("SELECT SUM(share_paise) FROM site_earnings WHERE email = ''");
        db_update('site_orders', ['status' => 'refunded'], ['id' => $o1]);
        $out['back'] = [earn_sync($settings), earn_totals('t1@example.test')['balance'], earn_sync($settings)];
        $t1 = staff_get('t1@example.test');
        $out['details'] = [payout_details_save('t1@example.test', ['upi' => 'bad id']), payout_details_save('t1@example.test', ['upi' => 'tara@okaxis'])];
        $settings['payout_min'] = '1';
        $out['ask_too_much'] = payout_ask($settings, $t1, '5', 'upi', '')[1];
        list($p, $problem) = payout_ask($settings, $t1, '2', 'upi', 'books');
        $out['ask'] = [(bool) $p, $problem, earn_totals('t1@example.test')['balance'], payout_ask($settings, $t1, '1', 'upi', '')[1]];
        $out['link'] = payout_upi_link(payout_get($p), 'Tara');
        $out['paid_needs_ref'] = payout_decide($settings, $p, 'paid', '', '');
        $out['approve'] = [payout_decide($settings, $p, 'approve', '', ''), payout_get($p)['status'], payout_cancel($t1, $p)];
        $out['paid'] = [payout_decide($settings, $p, 'paid', 'UTR1', ''), payout_get($p)['status'], payout_decide($settings, $p, 'reject', '', '')];
        $t = earn_totals('t1@example.test');
        $out['after'] = [$t['balance'], $t['paid']];
        list($p2) = payout_ask($settings, $t1, '1', 'upi', '');
        payout_decide($settings, $p2, 'reject', '', 'no');
        $out['rejected'] = earn_totals('t1@example.test')['balance'];
        $settings['teacher_share'] = '50';
        $order($ids['One'], 'f@example.test', 'approved', db_now());
        earn_sync($settings);
        $out['new_share'] = earn_totals('t1@example.test')['balance'];
        echo json_encode($out);
        """)
        self.assertEqual(data["since_set"], 0)
        self.assertEqual(data["added"], [3, 0])                                   # two of T1's fees and the admin's (no share)
        self.assertEqual(data["t1"], [600, 600, 600, 600, 2])                     # 30% of ₹10, twice
        self.assertEqual(data["admin_share"], 0)
        self.assertEqual(data["back"], [1, 300, 0])                               # a refunded fee takes the share back, once
        self.assertIn("does not look right", data["details"][0])
        self.assertEqual(data["details"][1], "")
        self.assertIn("cannot ask for more", data["ask_too_much"])
        self.assertEqual(data["ask"][:3], [True, "", 100])                        # ₹2 held: ₹1 left
        self.assertIn("waiting for the admin already", data["ask"][3])
        self.assertEqual(data["link"][:40], "upi://pay?pa=tara%40okaxis&pn=Tara&am=2.")
        self.assertIn("UTR", data["paid_needs_ref"])
        self.assertEqual(data["approve"][:2], ["", "approved"])
        self.assertIn("can no longer be cancelled", data["approve"][2])
        self.assertEqual(data["paid"][:2], ["", "paid"])
        self.assertIn("already", data["paid"][2])
        self.assertEqual(data["after"], [100, 200])
        self.assertEqual(data["rejected"], 100)                                   # a refused payout's money comes back
        self.assertEqual(data["new_share"], 600)                                  # ₹1 + 50% of ₹10

    def test_teachers_keep_their_own_data(self):
        data = self.php(self.SETUP + r"""
        $GLOBALS['exam_viewer'] = 't1@example.test';
        list($n) = notice_save(['title' => 'T1 notice'], 'Tara');
        list($lib) = library_save(['kind' => 'notes', 'title' => 'T1 notes', 'file_path' => 'x.pdf', 'file_size' => 1, 'file_name' => 'x.pdf'], 'Tara');
        $cert = cert_create(['email' => 'mitu@example.test', 'name' => 'Mitu', 'title' => 'C', 'course' => 'By T1', 'owner' => 't1@example.test']);
        $GLOBALS['exam_viewer'] = 't2@example.test';
        $out = ['t2' => [notice_delete($n), notice_save(['id' => $n, 'title' => 'x'], 'Toby')[0], (bool) library_get_mine($lib), library_delete($lib),
                         count(certs_visible([cert_get($cert)]))]];
        $GLOBALS['exam_viewer'] = 't1@example.test';
        $out['t1'] = [(bool) library_get_mine($lib), count(certs_visible([cert_get($cert)])), owner_visible('t1@example.test'), owner_visible('')];
        unset($GLOBALS['exam_viewer']);
        $out['admin'] = [(bool) library_get_mine($lib), owner_visible('t2@example.test'), notice_delete($n)];
        echo json_encode($out);
        """)
        self.assertEqual(data["t2"], [False, None, False, False, 0])
        self.assertEqual(data["t1"], [True, 1, True, False])
        self.assertEqual(data["admin"], [True, True, True])

    def test_wiring(self):
        admin = (HTML_SITE / "admin.php").read_text(encoding="utf-8")
        for name in ("admin-share.php", "admin-earn.php", "admin-tm.php"):
            self.assertIn(f"require_once __DIR__ . '/{name}';", admin)
        school = (HTML_SITE / "admin-school.php").read_text(encoding="utf-8")
        self.assertIn("'shared' => 'exams', 'earnings' => '', 'payouts' => 'owner'", school)
        vault = (HTML_SITE / "vault-store.php").read_text(encoding="utf-8")
        self.assertIn("strpos($action, 'share_') === 0 || strpos($action, 'earn_') === 0 || strpos($action, 'payout_') === 0", vault)
        self.assertIn("in_array($view, ['reports', 'earnings', 'payouts'], true)", vault)
        tools = (HTML_SITE / "admin-tools.php").read_text(encoding="utf-8")
        for key in ("'addon_earnings'", "'teacher_share'", "'payout_min'", "'share-store.php'", "'earn-store.php'", "'admin-share.php'", "'admin-earn.php'"):
            self.assertIn(key, tools)
        store = (HTML_SITE / "contact-storage.php").read_text(encoding="utf-8")
        self.assertIn("'earnings' => ['Teacher earnings'", store)
        earn = (HTML_SITE / "earn-store.php").read_text(encoding="utf-8")
        self.assertIn("const EARN_PERCENT_DEFAULT = 30;", earn)


class TeacherEnterpriseAdminTests(TestCase):
    """One admin panel: the Teacher Enterprise Module's pages in the website admin menu, its Set up page, and who may use them."""

    def php(self, script):
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        result = subprocess.run(["php", "-d", "error_reporting=-1", "-d", "display_errors=stderr", "-d", "sendmail_path=/bin/true", "-r", script],
                                capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stderr.strip(), "")
        return json.loads(result.stdout)

    def test_menu_and_rights(self):
        data = self.php(r"""
        $_SERVER['HTTP_HOST'] = 'example.test';
        require 'site-layout.php';
        require_once 'admin-school.php';
        require_once 'admin-portal.php';
        require_once 'vault-store.php';
        $groups = admin_tm_menu();
        $links = [];
        foreach ($groups as $g) {
            foreach ($g[4] as $kid) {
                $links[] = [$kid[3], admin_menu_url($kid[2]), admin_menu_current($kid[2], 'overview')];
            }
        }
        $teacher = ['email' => 't1@example.test', 'role' => 'teacher', 'permissions' => ['exams'], 'active' => true];
        $office = ['email' => 'o@example.test', 'role' => 'office', 'permissions' => ['messages'], 'active' => true];
        $sysadmin = ['email' => 'sa@example.test', 'role' => 'admin', 'permissions' => [], 'active' => true];
        $can = function ($staff) {   // as if the module's folder were in public_html (it is in the cPanel zip)
            return [admin_tm_can('tmadmin', $staff, true), admin_tm_can('tmteacher', $staff, true)];
        };
        $menu = array_column(admin_menu_insert([['A'], ['Exam Vault'], ['B']], 'Exam Vault', [['TE1'], ['TE2']]), 0);
        echo json_encode([
            'labels' => array_map(function ($g) { return [$g[0], $g[4][0][3], count($g[4])]; }, $groups),
            'links' => $links,
            'menu' => $menu,
            'owner' => $can(null), 'teacher' => $can($teacher), 'office' => $can($office), 'sysadmin' => $can($sysadmin),
            'here' => admin_tm_present(),
            'view' => admin_view_section('tmsetup'),
            'actions' => [admin_action_section('tm_install', []), admin_action_section('tm_settings', [])],
            'vault' => [vault_locks_view('tmsetup'), vault_locks_action('tm_settings'), vault_locks_action('tm_install')],
        ]);
        """)
        self.assertEqual(data["labels"], [["Teacher Enterprise", "tmadmin", 14], ["Teacher Enterprise", "tmteacher", 9]])
        self.assertEqual(data["links"][0][0], "tmadmin")
        self.assertIn("view=tmsetup", data["links"][0][1])
        self.assertIn(["tmadmin", "teacher_enterprise_module/admin/withdrawal-requests.php", False], data["links"])
        self.assertIn(["tmteacher", "teacher_enterprise_module/teacher/my-wallet.php", False], data["links"])
        self.assertEqual(data["menu"], ["A", "Exam Vault", "TE1", "TE2", "B"])
        self.assertEqual(data["owner"], [True, False])          # the owner: the module's admin pages
        self.assertEqual(data["sysadmin"], [True, False])       # System admins too
        self.assertEqual(data["teacher"], [False, True])        # teachers: their own space only
        self.assertEqual(data["office"], [False, False])        # office staff: nothing
        self.assertFalse(data["here"])                          # no module folder inside html_site in the project: no menu
        self.assertEqual(data["view"], "owner")
        self.assertEqual(data["actions"], ["owner", "owner"])
        self.assertEqual(data["vault"], [True, True, True])     # the vault password locks keys and set-up too

    def test_bridge_and_files(self):
        bridge = (HTML_SITE / "teacher-module-bridge.php").read_text(encoding="utf-8")
        self.assertIn("http_response_code(404)", bridge)
        self.assertIn("sco_tm_vault_gate", bridge)
        self.assertIn("return null;                                 // office staff", bridge)
        self.assertNotRegex(bridge, r"[0-9a-f]{64}")             # no key written in the code
        config = (HTML_SITE.parent / "teacher_enterprise_module" / "config" / "website-config.php").read_text(encoding="utf-8")
        for key in ("'adapter' => 'callback'", "'session_opener' => 'sco_tm_open_session'", "'portal_setup_url' => '/admin.php?view=tmsetup'",
                    "'allow_teacher_signup' => false"):
            self.assertIn(key, config)
        portal = (HTML_SITE / "admin-portal.php").read_text(encoding="utf-8")
        self.assertIn("'Exam Vault', admin_tm_menu()", portal)
        tools = (HTML_SITE / "admin-tools.php").read_text(encoding="utf-8")
        self.assertIn("'teacher_enterprise_module'];", tools)
        for name in ("'admin-tm.php'", "'teacher-module-bridge.php'"):
            self.assertIn(name, tools)


class TeacherApprovalAndDatabasesTests(TestCase):
    """Round 50: the teacher's "Ask for approval" button, the admin's Withdrawal approvals, the Teacher Enterprise Module
    on all three databases, and the complete MySQL and PostgreSQL database files."""

    ROOT = HTML_SITE.parent

    def run_php(self, args, cwd=None):
        if not shutil.which("php"):
            self.skipTest("PHP is not installed")
        result = subprocess.run(["php", "-d", "error_reporting=-1", "-d", "display_errors=stderr"] + args,
                                capture_output=True, text=True, cwd=cwd or self.ROOT)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stderr.strip(), "")
        return result.stdout

    def test_complete_database_files_are_up_to_date(self):
        for dialect in ("mysql", "pgsql"):
            committed = (self.ROOT / "database" / f"studentcartonline_complete.{dialect}.sql").read_text(encoding="utf-8")
            self.assertEqual(self.run_php(["deploy/make_complete_sql.php", dialect]), committed,
                             f"Run php deploy/make_complete_sql.php to update the {dialect} file")
            # the website's tables, the Teacher Enterprise tables and the withdrawal tables are all there
            for table in ("site_students", "site_payouts", "tm_teacher_profiles", "tm_wallet_ledger", "tm_withdrawal_requests",
                          "teacher_payment_details", "teacher_withdrawal_requests"):
                self.assertRegex(committed, rf"CREATE TABLE (IF NOT EXISTS )?[`\"]?{table}[`\"]? ")
            self.assertEqual(len(re.findall(r"CREATE TABLE", committed)), 61)
        mysql = (self.ROOT / "database" / "studentcartonline_complete.mysql.sql").read_text(encoding="utf-8")
        self.assertLess(mysql.index("SET FOREIGN_KEY_CHECKS = 1;"), mysql.index("CREATE TRIGGER"))   # triggers last
        pgsql = (self.ROOT / "database" / "studentcartonline_complete.pgsql.sql").read_text(encoding="utf-8")
        self.assertIn("SET client_min_messages = warning;", pgsql)
        for text in (mysql, pgsql):
            self.assertNotRegex(text, r"(?i)password\s*=\s*'[^']+'")             # no password in the files

    def test_module_schema_for_every_database(self):
        out = self.run_php(["-r", r"""
            define('TM_ROOT', getcwd() . '/teacher_enterprise_module');
            require 'teacher_enterprise_module/includes/installer.php';
            $n = [];
            foreach (['mysql', 'pgsql', 'sqlite'] as $d) { $n[$d] = count(tm_schema_statements($d, TM_ROOT)); }
            echo json_encode($n);
        """])
        counts = json.loads(out)
        for driver in ("mysql", "pgsql", "sqlite"):
            self.assertGreater(counts[driver], 40, driver)

    def test_bridge_uses_the_website_database(self):
        bridge = (HTML_SITE / "teacher-module-bridge.php").read_text(encoding="utf-8")
        self.assertIn("'pdo' => function", bridge)                          # the database file: the website's own connection
        self.assertIn("'driver' => 'pgsql'", bridge)
        self.assertIn("function sco_tm_copy_tables(PDO $from, PDO $to)", bridge)
        site_db = (HTML_SITE / "site-db.php").read_text(encoding="utf-8")
        self.assertIn("db_copy_module($old, $new)", site_db)                # moving to MySQL/PostgreSQL copies the module too
        self.assertIn("tws_copy_tables", site_db)
        tm = (HTML_SITE / "admin-tm.php").read_text(encoding="utf-8")
        self.assertIn("tm_install_schema", tm)                              # the tables are made by themselves
        self.assertNotIn("needs MySQL", tm)

    def test_ask_for_approval_button_and_menu(self):
        earn = (HTML_SITE / "admin-earn.php").read_text(encoding="utf-8")
        self.assertIn('href="teacher_withdrawal_system.php?mode=me#ask">🙋 Ask for approval</a>', earn)
        self.assertIn('aria-disabled="true"', earn)                         # below the smallest amount: shown, greyed, with the reason
        self.assertIn("the smallest amount the admin allows", earn)
        self.assertIn("Open withdrawal approvals", earn)
        portal = (HTML_SITE / "admin-portal.php").read_text(encoding="utf-8")
        self.assertIn("['Ask for approval (withdraw)', '🙋', ['href' => 'teacher_withdrawal_system.php?mode=me']", portal)
        self.assertIn("['Withdrawal approvals', '✅', ['href' => 'teacher_withdrawal_system.php']", portal)
        page = (HTML_SITE / "teacher_withdrawal_system.php").read_text(encoding="utf-8")
        self.assertIn("🙋 Ask for approval", page)
        for app in ("phonepe://pay?", "tez://upi/pay?"):                    # the admin pays with PhonePe or Google Pay
            self.assertIn(app, page)
        self.assertIn("defined('TWS_LIBRARY')", page)
        self.assertFalse((self.ROOT / "teacher_withdrawal_system.php").exists())
        tools = (HTML_SITE / "admin-tools.php").read_text(encoding="utf-8")
        self.assertIn("'teacher_withdrawal_system.php'", tools)
        htaccess = (self.ROOT / ".htaccess").read_text(encoding="utf-8")
        self.assertIn("teacher_withdrawal_system\\.php|", htaccess)


class ExamTimingTests(TestCase):
    """Round 51: how long students take. The time of each question is recorded while the exam runs (one question
    at a time: by the server; all on one page: by the page, never more than the time that passed), and the admin's
    Exam timing page (admin-timing.php) shows when each student finished each exam and the time on each question."""

    def run_php(self, code):
        if not shutil.which("php"):
            self.skipTest("PHP is not installed")
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        result = subprocess.run(["php", "-d", "error_reporting=-1", "-d", "display_errors=stderr", "-d", "sendmail_path=/bin/true", "-r", code],
                                capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stderr.strip(), "")
        return json.loads(result.stdout)

    SETUP = r"""
        require 'site-layout.php';
        db(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
        db_prepare(db(), false);
        student_create(['email' => 'mitu@example.test', 'first_name' => 'Mitu', 'last_name' => 'Roy', 'learner_type' => 'school',
                        'board' => 'CBSE', 'class_level' => '10'], 'secret-pass-1');
        $me = student_get('mitu@example.test');
        $mk = function ($one) {
            $e = exam_save(['title' => 'T', 'board' => '', 'class_level' => '10', 'shuffle' => false, 'shuffle_options' => false,
                            'published' => true, 'fee_paise' => 0, 'one_by_one' => $one, 'duration' => 30] + exam_defaults());
            exam_add_items($e['id'], [['type' => 'mcq', 'question' => 'Q1', 'options' => ['a', 'b'], 'answer' => 'a'],
                                      ['type' => 'mcq', 'question' => 'Q2', 'options' => ['a', 'b'], 'answer' => 'b'],
                                      ['type' => 'fill_blank', 'question' => 'Q3', 'answer' => '7']]);
            return exam_get($e['id']);
        };
        // Moves the clock: as if everything so far happened $sec seconds earlier.
        $back = function ($id, $sec) {
            db_run('UPDATE site_attempts SET started = started - ?, deadline = deadline - ? WHERE id = ?', [$sec, $sec, $id]);
            $a = attempt_get($id);
            $t = timing_of($a);
            if (!empty($t['on'])) { $t['on'][1] -= $sec; }
            if (isset($t['bt'])) { $t['bt'] -= $sec; }
            $a['q_times'] = timing_pack($t);
            db_update('site_attempts', ['q_times' => db_attempt_row($a)['q_times']], ['id' => $id]);
        };
    """

    def test_one_question_at_a_time_is_timed_by_the_server(self):
        out = self.run_php(self.SETUP + r"""
            list($a) = attempt_start($mk(true), $me);
            $id = $a['id']; $q = array_column($a['questions'], 'id');
            $back($id, 20);                                                   // the rules screen: not counted
            attempt_lock_event(attempt_get($id), 'in');
            $back($id, 30);                                                   // 30 s on Q1
            attempt_step(attempt_get($id), [$q[0] => '0'], true);
            $back($id, 10);                                                   // 10 s on Q2, then out of full screen
            attempt_lock_event(attempt_get($id), 'left', 'tab');
            attempt_save_answers(attempt_get($id), [$q[1] => '1']);         // an autosave while out does not start the clock
            $back($id, 100);                                                  // 100 s out: not counted
            attempt_lock_event(attempt_get($id), 'in');
            $back($id, 5);
            attempt_step(attempt_get($id), [$q[1] => '1'], true);
            $back($id, 7);                                                    // 7 s on Q3, then Previous from the end page
            attempt_step(attempt_get($id), [$q[2] => '8'], true);
            attempt_step(attempt_get($id), [], false, false, true);
            $back($id, 4);
            $a = attempt_finish(attempt_get($id), [$q[2] => '7']);
            $t = timing_of($a);
            echo json_encode(['m' => $t['m'], 'taken' => $a['submitted'] - $a['started'],
                'rows' => array_map(function ($r) { return [$r['seconds'], $r['visits'], $r['answers'], $r['result']]; }, timing_questions($a)),
                'left' => [isset($t['on']), isset($t['p'])]]);
        """)
        self.assertEqual(out["m"], "server")
        self.assertEqual(out["taken"], 176)
        self.assertEqual(out["rows"], [[30, 1, 1, "right"], [15, 1, 1, "right"], [11, 2, 2, "right"]])
        self.assertEqual(out["left"], [False, False])

    def test_all_on_one_page_is_timed_by_the_page_within_the_time_passed(self):
        out = self.run_php(self.SETUP + r"""
            list($a) = attempt_start($mk(false), $me);
            $id = $a['id']; $q = array_column($a['questions'], 'id');
            $out = ['start' => $a['q_times']['m']];
            $back($id, 60);
            attempt_save_answers(attempt_get($id), [$q[0] => '0'], json_encode([$q[0] => 25, $q[1] => 5, 'not-a-question' => 999, $q[2] => -3]));
            $t = timing_of(attempt_get($id));
            $out['first'] = [$t['q'][$q[0]]['s'], $t['q'][$q[1]]['s'], isset($t['q']['not-a-question'])];
            attempt_save_answers(attempt_get($id), [$q[0] => '0'], json_encode([$q[1] => 5000, $q[2] => 5000]));   // only 30 s are left
            $t = timing_of(attempt_get($id));
            $out['capped'] = [$t['q'][$q[1]]['s'], $t['q'][$q[2]]['s']];
            foreach (['not json', '[1,2]', '{"' . $q[0] . '":"5"}', str_repeat('x', 30000), '{"' . $q[0] . '":1e999}'] as $bad) {
                attempt_save_answers(attempt_get($id), [$q[0] => '0'], $bad);
            }
            $out['nonsense'] = timing_of(attempt_get($id))['q'][$q[0]]['s'];
            $a = attempt_finish(attempt_get($id), [$q[0] => '0', $q[2] => '7'], '', json_encode([$q[2] => 3]));
            $out['rows'] = array_map(function ($r) { return [$r['seconds'], $r['result'], $r['answered_at'] !== null]; }, timing_questions($a));
            db_run('UPDATE site_attempts SET q_times = NULL WHERE id = ?', [$id]);
            $out['old'] = [timing_questions(attempt_get($id))[0]['seconds'], timing_method_words(attempt_get($id))];
            $out['words'] = [timing_words(45), timing_words(245), timing_words(600), timing_words(3725), timing_clock(65), timing_clock(3725)];
            echo json_encode($out);
        """)
        self.assertEqual(out["start"], "browser")
        self.assertEqual(out["first"], [25, 5, False])
        self.assertEqual(out["capped"], [20, 15])
        self.assertEqual(out["nonsense"], 25)
        self.assertEqual(out["rows"], [[25, "right", True], [20, "none", False], [15, "right", True]])
        self.assertIsNone(out["old"][0])
        self.assertIn("before times per question were recorded", out["old"][1])
        self.assertEqual(out["words"], ["45 s", "4 min 05 s", "10 min", "1 h 02 min", "1:05", "1:02:05"])

    def test_the_exam_page_sends_the_seconds(self):
        js = (HTML_SITE / "assets" / "site.js").read_text(encoding="utf-8")
        for needle in ('examForm.querySelector("[data-qt]")', 'closest("[data-qid]")', 'document.body.classList.contains("exam-away")',
                       'data.set("qt", JSON.stringify(sent))', "qtGiveBack(sent)", "qtFinal();", "save(30)"):
            self.assertIn(needle, js)
        exam = (HTML_SITE / "exam.php").read_text(encoding="utf-8")
        self.assertIn('data-qid="<?= h($q[\'id\']) ?>"', exam)
        self.assertIn('<input type="hidden" name="qt" value="" data-qt>', exam)
        self.assertEqual(exam.count("is_string($_POST['qt'] ?? null) ? $_POST['qt'] : null"), 3)   # save, lock, submit

    def test_admin_timing_page_wiring(self):
        admin = (HTML_SITE / "admin.php").read_text(encoding="utf-8")
        self.assertIn("require_once __DIR__ . '/admin-timing.php';", admin)
        self.assertIn("ADMIN_TIMING_VIEWS), true) ? $_REQUEST['view']", admin)
        self.assertIn("($_GET['download'] ?? '') === 'timing' && admin_can('results')", admin)
        self.assertIn("admin_timing_render($view, $csrf, $settings)", admin)
        school = (HTML_SITE / "admin-school.php").read_text(encoding="utf-8")
        self.assertIn("'timing' => 'results', 'timing_one' => 'results'", school)          # needs the Results permission
        vault = (HTML_SITE / "vault-store.php").read_text(encoding="utf-8")
        self.assertIn("['results', 'questions', 'report', 'timing']", vault)                 # locked with the Exam Vault
        self.assertIn("in_array($view, ['result', 'timing_one'], true)", vault)              # another teacher's student: refused
        portal = (HTML_SITE / "admin-portal.php").read_text(encoding="utf-8")
        self.assertIn("$i('Exam timing ⏱️', ['view' => 'timing', 'also' => 'timing_one'], 'results')", portal)
        page = (HTML_SITE / "admin-timing.php").read_text(encoding="utf-8")
        self.assertEqual(page.count("exam_visible_ids()"), 2)                                 # finished and running exams: only the teacher's own
        self.assertIn("!exam_visible((int) $attempt['exam_id'])", page)
        self.assertIn("ESCAPE '!'", page)                                                    # the search works the same on every database
        self.assertIn("form_csv_safe", page)
        site_db = (HTML_SITE / "site-db.php").read_text(encoding="utf-8")
        self.assertIn("const DB_SCHEMA_VERSION = '21';", site_db)
        self.assertIn("'q_times' => 'TEXT NULL',", site_db)
        for name in ("student2_exam_portal.mysql.sql", "student2_exam_portal.pgsql.sql", "studentcartonline_complete.mysql.sql",
                     "studentcartonline_complete.pgsql.sql", "student2_exam_portal_full.mysql.sql"):
            self.assertRegex((HTML_SITE.parent / "database" / name).read_text(encoding="utf-8"), r"[`\"]?q_times[`\"]? TEXT NULL", name)


class DatabaseCopiesTests(TestCase):
    """Round 52: the database for eight database programs (html_site/db-copies.php). database/ has the empty tables
    for SQLite, MySQL, PostgreSQL, MongoDB, Cassandra, Elasticsearch, Redis and the vector databases (pgvector, Qdrant);
    the owner's Settings → Database → Copies for other databases gives the same with all the data."""

    ROOT = HTML_SITE.parent
    KINDS = ["sqlite", "mysql", "pgsql", "mongodb", "cassandra", "elasticsearch", "redis", "pgvector", "qdrant"]

    def run_php(self, code, *args):
        if not shutil.which("php"):
            self.skipTest("PHP is not installed")
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        result = subprocess.run(["php", "-d", "error_reporting=-1", "-d", "display_errors=stderr", "-r", code, "--", *args],
                                capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stderr + result.stdout[-2000:])
        self.assertEqual(result.stderr.strip(), "")
        return result.stdout

    def test_database_folder_is_up_to_date(self):
        if not shutil.which("php"):
            self.skipTest("PHP is not installed")
        result = subprocess.run(["php", "deploy/make_all_databases.php", "--check"], capture_output=True, text=True, cwd=self.ROOT)
        self.assertEqual(result.returncode, 0, "Run php deploy/make_all_databases.php: " + result.stdout + result.stderr)
        db = self.ROOT / "database"
        for name in ("README.md", "sqlite/studentcartonline.sqlite.sql", "mysql/README.md", "postgresql/README.md",
                     "mongodb/studentcartonline.mongodb.js", "cassandra/studentcartonline.cql",
                     "elasticsearch/studentcartonline.elasticsearch.sh", "elasticsearch/studentcartonline.elasticsearch.console.txt",
                     "redis/studentcartonline.redis.txt", "vector/studentcartonline.pgvector.sql", "vector/studentcartonline.qdrant.sh"):
            self.assertTrue((db / name).is_file(), name)
        readme = (db / "README.md").read_text(encoding="utf-8")
        self.assertIn("61 tables (the website 34, Teacher Enterprise 23, withdrawal approvals 4)", readme)
        self.assertIn("need servers of their own", readme)
        self.assertEqual(len(re.findall(r"CREATE TABLE IF NOT EXISTS", (db / "sqlite/studentcartonline.sqlite.sql").read_text(encoding="utf-8"))), 61)
        self.assertEqual(len(re.findall(r'^CREATE TABLE IF NOT EXISTS "', (db / "cassandra/studentcartonline.cql").read_text(encoding="utf-8"), re.M)), 61)
        self.assertEqual((db / "mongodb/studentcartonline.mongodb.js").read_text(encoding="utf-8").count("\ntable('"), 61)
        redis = (db / "redis/studentcartonline.redis.txt").read_text(encoding="utf-8")
        for line in redis.splitlines():                  # redis-cli has no comments: every line is a command
            self.assertRegex(line, r"^(ECHO|HSET|DEL|SADD|ZADD) ", line)
        self.assertEqual(redis.count("DEL sco:schema:"), 61)
        # Tables only: no data, no passwords; the same every time it is written
        for path in db.rglob("*"):
            if path.is_file() and path.parent != db:
                text = path.read_text(encoding="utf-8")
                self.assertNotIn("with the data of", text, path)
                self.assertNotRegex(text, r"\b20\d\d-\d\d-\d\d \d\d:\d\d(:\d\d)?\b(?! *')", path)

    def test_one_table_list(self):
        data = json.loads(self.run_php(r"""
            require 'db-copies.php';
            $c = dbc_catalog(); $parts = []; $bad = [];
            foreach ($c as $t => $info) {
                $parts[$info['part']] = ($parts[$info['part']] ?? 0) + 1;
                if (!$info['primary']) $bad[] = "$t: no primary key";
                foreach (array_merge($info['primary'], ...array_values($info['keys']), ...array_values($info['unique'])) as $col)
                    if (!isset($info['cols'][$col])) $bad[] = "$t: $col";
            }
            echo json_encode(['n' => count($c), 'parts' => $parts, 'bad' => $bad, 'kinds' => array_keys(dbc_kinds()),
                              'secret' => array_values(array_filter(['password_hash', 'reset_hash', 'otp_code', 'api_key', 'account_number', 'email', 'title'], 'dbc_secret'))]);
        """))
        self.assertEqual(data["n"], 61)
        self.assertEqual(data["parts"], {"site": 34, "tm": 23, "tws": 4})
        self.assertEqual(data["bad"], [])
        self.assertEqual(data["kinds"], self.KINDS)
        self.assertEqual(data["secret"], ["password_hash", "reset_hash", "otp_code", "api_key", "account_number"])

    def test_copies_with_the_data(self):
        """A database with every table filled with odd text: each copy has every row, written so its database reads it back
        unchanged; the SQLite copies give back exactly the same rows."""
        tmp = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, tmp, True)
        out = json.loads(self.run_php(r"""
            require 'db-copies.php';
            $dir = $argv[1];
            $pdo = new PDO('sqlite:' . $dir . '/src.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
            db($pdo); db_prepare($pdo, false);
            dbc_catalog();                       // loads Teacher Enterprise and the withdrawal page's code
            tm_install_schema($pdo, dbc_module_dir());
            foreach (tws_schema_sql('sqlite') as $sql) $pdo->exec($sql);
            $texts = ["O'Neil \\ \"x\" সালোকসংশ্লেষণ 🎓 \$\$", "Line one\nLine two\r\nTab\there\x01end", "-- not a comment; ₹49"];
            $added = 0;
            foreach (dbc_catalog() as $table => $t) {
                for ($i = 0; $i < 3; $i++) {
                    $row = [];
                    foreach ($t['cols'] as $name => $col) {
                        if ($col['null'] && $i === 2 && !in_array($name, $t['primary'], true)) { $row[$name] = null; continue; }
                        switch ($col['kind']) {
                            case 'string':
                                if ($col['values']) { $row[$name] = $col['values'][$i % count($col['values'])]; break; }
                                $v = preg_match('/email$|_id$/', $name) ? "u$i@example.test" : $texts[$i] . " #$i";
                                $v = mb_substr($v, 0, max(1, min($col['len'], 300)));
                                $row[$name] = $name === 'password_hash' ? 'pw-hash-SECRET' : ($col['char'] ? rtrim($v, ' ') : $v);  // CHAR: end spaces are no part of it
                                break;
                            case 'text': $row[$name] = $texts[$i]; break;
                            case 'small': $row[$name] = $i % 2; break;
                            case 'int': case 'bigint': $row[$name] = $i + 1; break;
                            case 'decimal': $row[$name] = ['12.50', '0.25', '-3.00'][$i]; break;
                            case 'double': $row[$name] = 1.5 * $i; break;
                            case 'datetime': $row[$name] = '2026-12-2' . (5 + $i) . ' 10:20:3' . $i; break;
                            case 'date': $row[$name] = '2026-12-2' . (5 + $i); break;
                        }
                    }
                    $cols = array_keys($row);
                    $st = $pdo->prepare("INSERT OR IGNORE INTO $table (" . implode(', ', array_map(function ($c) { return '"' . $c . '"'; }, $cols)) .
                                        ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
                    try { $st->execute(array_values($row)); $added += $st->rowCount(); } catch (PDOException $e) { }  // a CHECK rule
                }
            }
            foreach (dbc_kinds() as $kind => $k) {
                if ($kind !== 'sqlite') file_put_contents("$dir/copy.$kind", dbc_export_text($kind, $pdo));
            }
            file_put_contents("$dir/copy.sqlite.sql", dbc_export_text('sqlite', $pdo));
            dbc_sqlite_file($pdo, "$dir/copy.sqlite");
            echo json_encode(['added' => $added, 'have' => dbc_live_tables($pdo), 'vectors' => iterator_count(dbc_vector_items($pdo, dbc_live_tables($pdo)))]);
        """, str(tmp)))
        self.assertGreater(out["added"], 150)
        self.assertEqual(len(out["have"]), 61)
        self.assertGreater(out["vectors"], 10)
        import sqlite3
        src = sqlite3.connect(tmp / "src.sqlite")
        loaded = sqlite3.connect(":memory:")
        loaded.executescript((tmp / "copy.sqlite.sql").read_text(encoding="utf-8"))
        for name, copy in (("the .sqlite file", sqlite3.connect(tmp / "copy.sqlite")), ("the SQLite .sql file", loaded)):
            for table in out["have"]:
                self.assertEqual(sorted(map(repr, copy.execute(f"SELECT * FROM {table}"))), sorted(map(repr, src.execute(f"SELECT * FROM {table}"))),
                                 f"{name}: {table}")
        text = {k: (tmp / f"copy.{k}").read_text(encoding="utf-8") for k in self.KINDS if k != "sqlite"}
        rows = sum(out["have"].values())
        for kind in ("mysql", "pgsql"):
            self.assertIn("with the data of", text[kind])
            self.assertTrue(text[kind].rstrip().endswith(f"-- End of file ({rows} rows)."), kind)
        self.assertNotIn("CREATE INDEX", text["mysql"])                            # inside CREATE TABLE: importing twice works
        self.assertIn(r"'Line one\nLine two\r\nTab	here", text["mysql"])
        self.assertIn(r"E'Line one\nLine two\r\nTab\there\x01end", text["pgsql"])    # line breaks can never be changed by an editor
        self.assertIn("NOT VALID; EXCEPTION WHEN duplicate_object THEN NULL; END $$", text["pgsql"])
        self.assertIn("ON CONFLICT DO NOTHING", text["pgsql"])
        self.assertIn("SELECT setval(", text["pgsql"])
        self.assertIn("blobAsText(0x4c696e65206f6e650a", text["cassandra"])
        self.assertRegex(text["mongodb"], r'NumberDecimal\("12\.50?"\)')
        self.assertIn("ISODate(\"2026-12-25T10:20:30Z\")", text["mongodb"])
        self.assertIn("<<'SCO_ROWS'", text["elasticsearch"])
        for line in text["redis"].splitlines():
            self.assertRegex(line, r"^(ECHO|HSET|DEL|SADD|ZADD) ", line[:80])
        self.assertIn(r'"Line one\nLine two\r\nTab\there\x01end', text["redis"])
        self.assertIn("pw-hash-SECRET", text["mysql"])                             # a full copy (keep it private) …
        for kind in ("elasticsearch", "pgvector", "qdrant"):                        # … but never in search or vectors
            self.assertNotIn("pw-hash-SECRET", text[kind], kind)
        self.assertEqual(text["pgvector"].count("INSERT INTO sco_vectors"), 1)
        self.assertGreaterEqual(text["qdrant"].count("/points?wait=true"), 1)

    def test_vectors(self):
        data = json.loads(self.run_php(r"""
            require 'db-copies.php';
            $a = dbc_embed('Photosynthesis in plants'); $b = dbc_embed('PHOTOSYNTHESIS, in plants!');
            $bn = dbc_embed('সালোকসংশ্লেষণ কী? উদ্ভিদের খাদ্য তৈরি।');
            $dot = 0; foreach ($a as $i => $x) $dot += $x * $b[$i];
            echo json_encode(['n' => count($a), 'norm' => round(sqrt(array_sum(array_map(function ($x) { return $x * $x; }, $a))), 3),
                              'same' => round($dot, 3), 'bn' => count(array_filter($bn)), 'none' => dbc_embed('the of and'),
                              'split' => preg_split('/[' . DBC_SPLIT . ']+/u', 'উদ্ভিদের। Straße—x', -1, PREG_SPLIT_NO_EMPTY),
                              'pg' => strpos(dbc_export_text('pgvector'), DBC_SPLIT_PG) !== false]);
        """))
        self.assertEqual(data["n"], 384)
        self.assertEqual(data["norm"], 1.0)
        self.assertEqual(data["same"], 1.0)                 # capitals and punctuation do not change it
        self.assertGreaterEqual(data["bn"], 4)              # Bengali words count
        self.assertEqual(data["none"], [])
        self.assertEqual(data["split"], ["উদ্ভিদের", "Straße", "x"])
        self.assertTrue(data["pg"])                         # sco_embed() in PostgreSQL splits words the same way

    def test_admin_download(self):
        admin = (HTML_SITE / "admin.php").read_text(encoding="utf-8")
        self.assertIn("if ($signedIn && ($_GET['download'] ?? '') === 'dbcopy' && admin_can('owner'))", admin)
        self.assertLess(admin.index("=== 'dbcopy' && admin_can('owner')"), admin.index("dbc_download((string) ($_GET['kind'] ?? ''));"))
        self.assertIn('<h3 id="database-copies"', admin)
        self.assertIn('href="admin.php?download=dbcopy&amp;kind=<?= h($k2) ?>"', admin)
        self.assertIn("need a server of their own", admin)
        page = (HTML_SITE / "db-copies.php").read_text(encoding="utf-8")
        self.assertIn("http_response_code(404)", page.split("require_once", 1)[0])  # not a page of its own
        tmp = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, tmp, True)
        self.run_php("echo 1;")                             # skips the test without PHP or pdo_sqlite
        setup = r"""
            require 'site-layout.php';
            require 'db-copies.php';
            db(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
            db_prepare(db(), false);
            student_create(['email' => 'mitu@example.test', 'first_name' => 'Mitu', 'last_name' => 'Roy', 'learner_type' => 'school',
                            'board' => 'CBSE', 'class_level' => '10'], 'secret-pass-1');
            $before = count(glob(contact_storage_dir() . '/copy-*.sqlite'));
            register_shutdown_function(function () use ($before) {
                file_put_contents($GLOBALS['argv'][2] . '/left.txt', count(glob(contact_storage_dir() . '/copy-*.sqlite')) - $before);
            });
        """

        def download(kind):                                 # what the browser gets: the output goes straight out
            result = subprocess.run(["php", "-d", "error_reporting=-1", "-d", "display_errors=stderr", "-r",
                                     setup + "dbc_download($argv[1]);", "--", kind, str(tmp)], capture_output=True, cwd=HTML_SITE)
            return result

        got = download("sqlite")
        self.assertEqual(got.returncode, 0, got.stderr)
        self.assertEqual(got.stderr, b"")
        self.assertTrue(got.stdout.startswith(b"SQLite format 3\x00"))
        (tmp / "dl.sqlite").write_bytes(got.stdout)
        self.assertEqual((tmp / "left.txt").read_text(), "0")                # the temporary .sqlite file is removed
        import sqlite3
        self.assertEqual(sqlite3.connect(tmp / "dl.sqlite").execute("SELECT email FROM site_students").fetchall(), [("mitu@example.test",)])
        got = download("mongodb")
        self.assertEqual(got.returncode, 0, got.stderr)
        self.assertIn(b'"mitu@example.test"', got.stdout)
        self.assertIn(b"// End of file (", got.stdout)
        got = download("nothing")
        self.assertNotEqual(got.returncode, 0)
        self.assertIn(b"There is no such copy.", got.stderr)


class ChooseExamTests(TestCase):
    """Round 53: html_site/choose-exam.php. The student chooses the class first, then the subject, then gets the
    exams sorted by class, section, subject and topic, shown section by section. One file: page, JSON and script."""

    PAGE = HTML_SITE / "choose-exam.php"

    SETUP = r"""
        require 'site-layout.php';
        db(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
        db_prepare(db(), false);
        function mk($f, $topics) {
            $e = exam_save($f + ['published' => true, 'fee_paise' => 0, 'duration' => 10, 'board' => '', 'chapter' => ''] + exam_defaults());
            $items = [];
            foreach ($topics as $i => $t) {
                $items[] = ['type' => 'mcq', 'question' => "Q$i on $t?", 'options' => ['One', 'Two'], 'answer' => 'a', 'topic' => $t];
            }
            exam_add_items($e['id'], $items);
        }
        $g = group_save(0, 'Toppers', '');
        mk(['title' => 'Light test', 'class_level' => '10', 'subject' => 'Science', 'chapter' => 'Light'], ['Reflection', 'Refraction']);
        mk(['title' => 'Full test', 'class_level' => 'Class 10', 'subject' => 'Science'], ['Electricity']);
        mk(['title' => 'Section A test', 'class_level' => '10 – A', 'subject' => 'Science', 'chapter' => 'Electricity'], ['Ohm']);
        mk(['title' => 'Section B test', 'class_level' => '10B', 'subject' => 'Science'], ['Lenses']);
        mk(['title' => 'GK for all', 'class_level' => '', 'subject' => ''], ['Capitals']);
        mk(['title' => 'Maths test', 'class_level' => '10', 'subject' => 'Maths'], ['Zeroes']);
        mk(['title' => 'Group test', 'class_level' => '10', 'subject' => 'Science', 'groups' => [$g]], ['Light']);
        mk(['title' => 'Draft test', 'class_level' => '10', 'subject' => 'Science', 'published' => false], ['Light']);
        mk(['title' => 'Class 9 test', 'class_level' => '9', 'subject' => 'Science'], ['Speed']);
    """

    def run_page(self, get):
        if not shutil.which("php"):
            self.skipTest("PHP is not installed")
        check = subprocess.run(["php", "-r", "exit(class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers()) ? 0 : 1);"])
        if check.returncode:
            self.skipTest("PHP has no pdo_sqlite")
        code = self.SETUP + "$_GET = json_decode($argv[1], true); require 'choose-exam.php';"
        sessions = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, sessions, True)
        result = subprocess.run(["php", "-d", "error_reporting=-1", "-d", "display_errors=stderr", "-d", "session.save_path=" + sessions,
                                 "-r", code, "--", json.dumps(get)], capture_output=True, text=True, cwd=HTML_SITE)
        self.assertEqual(result.returncode, 0, result.stderr + result.stdout[-2000:])
        self.assertEqual(result.stderr.strip(), "")
        return result.stdout

    def test_class_first_then_subject_then_exams(self):
        page = self.run_page({})
        self.assertIn('id="step-class"', page)
        self.assertNotIn('id="step-subject"', page)
        self.assertNotIn("data-cx-exam", page)
        self.assertIn('href="choose-exam.php?class=10"', page)
        self.assertIn("1 exam open to every class", page)
        page = self.run_page({"class": "10"})
        self.assertIn('id="step-subject"', page)
        self.assertNotIn("data-cx-exam", page)
        self.assertIn('href="choose-exam.php?class=10&amp;subject=Science"', page)
        page = self.run_page({"subject": "Science"})          # no class: still step 1
        self.assertIn('id="step-class"', page)
        self.assertNotIn("data-cx-exam", page)
        page = self.run_page({"class": "10", "subject": "Science"})
        self.assertIn('id="step-exams"', page)
        self.assertIn('<script src="choose-exam.php?js=', page)

    def test_exams_by_section_and_topic(self):
        data = json.loads(self.run_page({"json": "1", "class": "10", "subject": "science"}))
        self.assertTrue(data["ok"])
        self.assertEqual(data["subject"], "Science")
        self.assertEqual([s["label"] for s in data["sections"]],
                         ["Class 10 · all sections", "Class 10 · Section A", "Class 10 · Section B", "Open to every class"])
        whole = data["sections"][0]
        self.assertEqual([(g["label"], [e["title"] for e in g["exams"]]) for g in whole["groups"]],
                         [("Light", ["Light test"]), ("The whole subject", ["Full test"])])
        titles = {e["title"] for s in data["sections"] for g in s["groups"] for e in g["exams"]}
        self.assertNotIn("Draft test", titles)              # not published
        self.assertNotIn("Group test", titles)              # only for a group
        self.assertNotIn("Class 9 test", titles)
        self.assertNotIn("Maths test", titles)
        self.assertEqual(data["count"], 5)
        self.assertEqual([t["value"] for t in data["topics"]],
                         ["Capitals", "Electricity", "Lenses", "Light", "Ohm", "Reflection", "Refraction"])
        text = json.dumps(data)
        self.assertNotIn('"answer"', text)
        self.assertNotIn('"options"', text)
        light = json.loads(self.run_page({"json": "1", "class": "10", "subject": "Science", "topic": "light"}))
        self.assertEqual(sorted(e["title"] for s in light["sections"] for g in s["groups"] for e in g["exams"]), ["Light test"])

    def test_odd_input_is_text(self):
        page = self.run_page({"class": '<script>alert(1)</script>', "subject": '"><img src=x onerror=alert(2)>'})
        self.assertNotIn("<script>alert(1)", page)
        self.assertNotIn("<img src=x", page)
        self.assertIn("&lt;script&gt;alert(1)&lt;/script&gt;", page)
        page = self.run_page({"class": ["10"], "subject": ["x"]})
        self.assertIn('id="step-class"', page)

    def test_script_and_rules(self):
        script = self.run_page({"js": "1"})
        self.assertIn('document.querySelector("[data-cx]")', script)
        self.assertNotIn("<?", script)
        page = self.PAGE.read_text(encoding="utf-8")
        self.assertIn("$mine = $me ? exams_public($me) : $public;", page)   # a student sees only what they may start
        self.assertIn("if (!$me || !student_csrf_ok() || ($_POST['action'] ?? '') !== 'class')", page)
        self.assertIn("if (!ctype_digit($new) || (int) $new < 1 || (int) $new > 12)", page)
        self.assertIn("student_set_choice($me['email']", page)
        self.assertIn("catch (DbUnavailable | PDOException $e)", page)
        self.assertRegex("choose-exam.php", rf"^({re.search(r'RewriteRule \^\((.+)\)\$ html_site/\$1 \[L\]', (HTML_SITE.parent / '.htaccess').read_text()).group(1)})$")
        self.assertNotRegex("choose-exam.php", re.search(r'<FilesMatch "(.+)">', (HTML_SITE / ".htaccess").read_text()).group(1))
