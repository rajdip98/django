# Online Examination Portal (Django)

Students register, log in, take timed MCQ exams and see their results straight away.
Teachers and admins manage subjects, exams and questions from the Django admin.

## Features

| Area | What it does |
|------|--------------|
| **Student registration & login** | Sign up with name, email and password (duplicate emails are rejected). Uses Django's built-in auth. |
| **Dashboard** | Lists active exams, with a subject filter, your best score per exam, and your recent results. |
| **Online exam** | MCQ questions, a live countdown timer, a question navigator, and a confirm-before-submit dialog. Answers are kept in the browser, so a page refresh does not lose them. |
| **Timer enforced on the server** | The exam auto-submits when time runs out. Submissions that arrive more than 30 s late (`EXAM_SUBMIT_GRACE_SECONDS`) are not graded. |
| **Negative marking** | Set per exam. Wrong answers lose marks; unanswered questions are never penalised. |
| **Automatic results** | Score, percentage, pass/fail, correct/wrong/unanswered counts, and a review of every question with the right answer. |
| **Leaderboard** | Each student's best attempt per exam, ranked by score, with ties broken by time taken. |
| **Certificate** | A printable certificate (Print → Save as PDF) for every passed exam. |
| **Retake control** | Each exam allows one attempt only, or unlimited retakes. |
| **Admin dashboard** | Manage subjects, exams, questions and choices, and view every attempt. Each question must have exactly one correct choice. |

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
python manage.py seed_demo          # optional: 3 sample exams
python manage.py createsuperuser    # your admin login
python manage.py runserver
```

Then open:
- http://127.0.0.1:8000/ for the student site (register a student account)
- http://127.0.0.1:8000/admin/ to add exams and questions

## Adding an exam (admin)

1. **Subjects → Add**, for example "Physics".
2. **Exams → Add**: fill in the title, subject, duration (minutes), negative marks, pass %, and whether retakes are allowed.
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
| `DJANGO_SECRET_KEY` | **Required**: a long random string |
| `DEBUG` | `False` |
| `ALLOWED_HOSTS` | e.g. `myexams.example.com` |
| `CSRF_TRUSTED_ORIGINS` | e.g. `https://myexams.example.com` |
| `DATABASE_NAME`, `DATABASE_USER`, `DATABASE_PASSWORD`, `DATABASE_HOST`, `DATABASE_PORT` | Set these to use PostgreSQL (also uncomment `psycopg` in `requirements.txt`). SQLite is used when they are not set. |

Run `python manage.py collectstatic` and serve the app with `gunicorn exam_portal.wsgi`.
WhiteNoise serves the static files.
