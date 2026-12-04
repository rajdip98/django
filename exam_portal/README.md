# Online Examination Portal (Django)

One platform where anyone, of any age, can register and take exams: school and college
students, competitive-exam aspirants, working professionals and lifelong learners.
Exams are grouped into **School**, **College**, **Competitive**, **General Knowledge** and
**Skill Assessment** categories. Teachers manage exams from the Django admin.

## Features

| Area | What it does |
|------|--------------|
| **Registration & login** | Sign up with name, email, password and "I am a…" (school student, college student, exam aspirant, professional or other), plus optional institution and state. Duplicate emails are rejected. |
| **Profile** | Edit your details and change your password. |
| **Exam categories** | School, College, Competitive, General Knowledge and Skill Assessment. Admins can add more. |
| **Dashboard** | Category tabs, a subject filter, your best score per exam, upcoming exams and your recent results. |
| **Exam schedule** | Optional open and close times for each exam. Upcoming exams show when they open; a student who has started can finish after the exam closes. |
| **Online exam** | MCQ questions, a live countdown timer, a question navigator, and a confirm-before-submit dialog. Answers are kept in the browser, so a page refresh does not lose them. |
| **Timer enforced on the server** | The exam auto-submits when time runs out. Submissions that arrive more than 30 s late (`EXAM_SUBMIT_GRACE_SECONDS`) are not graded. |
| **Negative marking** | Set per exam. Wrong answers lose marks; unanswered questions are never penalised. |
| **Automatic results** | Score, percentage, pass/fail, correct/wrong/unanswered counts, and a review of every question with the right answer. |
| **Leaderboard** | Each student's best attempt per exam, ranked by score, with ties broken by time taken. |
| **Certificate** | A printable certificate (Print → Save as PDF) for every passed exam. |
| **Retake control** | Each exam allows one attempt only, or unlimited retakes. |
| **Admin dashboard** | Manage categories, subjects, exams, questions and choices, and view every attempt. Each question must have exactly one correct choice. |
| **Examiner role** | An `Examiners` group, created automatically on `migrate`, lets teachers manage exams and view results without being superusers. |
| **Security** | Passwords are validated; the server enforces the timer; a student can see only their own results; production refuses the default secret key and uses secure cookies. |

## Project structure

```
exam_portal/
├── manage.py
├── exam_portal/        # settings, root urls, wsgi/asgi
├── accounts/           # registration, login, logout
├── exams/              # Subject, Exam, Question, Choice + exam-taking views
│   └── management/commands/seed_demo.py
├── results/            # Attempt, Answer, grading, result/leaderboard/certificate views
├── templates/          # base, home, dashboard, exam, result, login, register …
└── static/             # css/style.css, js/script.js, images/
```

## Run it locally

```bash
cd exam_portal
python -m venv venv
# Windows:  venv\Scripts\activate
# Mac/Linux: source venv/bin/activate
pip install -r requirements.txt

python manage.py migrate
python manage.py seed_demo          # optional: 5 sample exams, one per category
python manage.py createsuperuser    # your admin login
python manage.py runserver
```

Then open:
- http://127.0.0.1:8000/ for the student site (register a student account)
- http://127.0.0.1:8000/admin/ to add exams and questions

## Adding a teacher (examiner)

1. In the admin, go to **Users → Add**, create the account and save.
2. Tick **Staff status**, add the user to the **Examiners** group, and save.

The teacher can now log in at `/admin/` and manage exams. They cannot manage users or edit results.

## Adding an exam (admin)

1. **Subjects → Add**, for example "Physics".
2. **Exams → Add**: fill in the title, category, subject, duration (minutes), negative marks,
   pass %, whether retakes are allowed, and (optionally) the open and close times.
3. Add the questions in the inline table and save.
4. Click **"edit"** next to each question to add its choices, and tick exactly one as correct.

Only active exams that have at least one question appear on the student dashboard.

## Tests

```bash
python manage.py test
```

## Production settings

Set these environment variables:

| Variable | Purpose |
|----------|---------|
| `DJANGO_SECRET_KEY` | **Required**: a long random string. The app will not start with `DEBUG=False` without it. |
| `DEBUG` | `False` |
| `ALLOWED_HOSTS` | e.g. `myexams.example.com` |
| `CSRF_TRUSTED_ORIGINS` | e.g. `https://myexams.example.com` |
| `BEHIND_HTTPS_PROXY` | `True` if a load balancer or proxy terminates HTTPS |
| `SECURE_SSL_REDIRECT` | `True` to redirect HTTP to HTTPS inside Django |
| `SECURE_HSTS_SECONDS` | e.g. `31536000`, but only once the whole site works over HTTPS |
| `DATABASE_NAME`, `DATABASE_USER`, `DATABASE_PASSWORD`, `DATABASE_HOST`, `DATABASE_PORT` | Set these to use PostgreSQL (also uncomment `psycopg` in `requirements.txt`). SQLite is used when they are not set. |

Run `python manage.py collectstatic` and serve the app with `gunicorn exam_portal.wsgi`.
WhiteNoise serves the static files.
