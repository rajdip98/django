# Online Examination Portal (Django)

One platform where anyone, of any age, can register and take exams: school and college
students, competitive-exam aspirants, working professionals and lifelong learners.
Exams are grouped into **School**, **College**, **Competitive**, **General Knowledge** and
**Skill Assessment** categories. Teachers manage exams from the Django admin.

It has two parts:

1. **AI question generator**: upload one chapter of a book as a PDF and AI writes 100–300
   questions with answers (multiple choice, true/false, fill in the blanks, short and
   conceptual), each with an explanation, difficulty and page reference. A teacher reviews
   and approves them before students see them. You can also upload questions you already
   have, as a CSV or JSON file.
2. **Smart online exam**: every attempt draws its questions at random from the chapter's
   question bank, in a new order with the options shuffled, so learning the paper by heart
   does not work. A retake gives the questions the student has seen least. Answers are
   marked automatically and the result is shown immediately.

## Features

| Area | What it does |
|------|--------------|
| **Registration & login** | Sign up with name, email, password and "I am a…" (school student, college student, exam aspirant, professional or other), plus optional institution and state. Duplicate emails are rejected. |
| **Profile** | Edit your details and change your password. |
| **Exam categories** | School, College, Competitive, General Knowledge and Skill Assessment. Admins can add more. |
| **Dashboard** | Category tabs, subject and chapter filters, your best score per exam, upcoming exams and your recent results. |
| **Exam schedule** | Optional open and close times for each exam. Upcoming exams show when they open; a student who has started can finish after the exam closes. |
| **Question bank** | Each exam (for example one chapter) holds a bank of questions of five types: multiple choice, true/false, fill in the blank, short answer and conceptual, each with an explanation, difficulty (easy/medium/hard) and page reference. |
| **AI question generator** | Upload a chapter PDF and choose how many questions of each type (100 MCQ, 50 true/false, 50 fill in the blanks, 50 short and 50 conceptual by default). Claude writes them in batches in the background; the job page shows progress. AI questions are saved **unapproved** for a teacher to check, because AI can get an answer wrong. |
| **Import questions** | Upload a CSV or JSON file of questions and answers (Bengali and other scripts work). Bad rows are listed with the reason and skipped. A sample CSV is provided. |
| **Review** | In **Questions**, filter by "waiting for review", AI generated, type, difficulty, subject or chapter; fix anything wrong; then approve with one click. |
| **Random question papers** | Set "questions per attempt" (for example 30 of 300). Each attempt draws its own set (unseen questions first on a retake), in its own order, with shuffled options. The paper is stored, so a page refresh shows the same paper. |
| **Revision page** | Short and conceptual questions are not auto-marked, so they appear on the exam's revision page with model answers instead. |
| **Online exam** | Multiple choice, true/false and fill-in-the-blank questions (typed answers are matched ignoring capitals and extra spaces; alternatives separated by `|` are all accepted), a live countdown timer, a question navigator, and a confirm-before-submit dialog. Answers are kept in the browser, so a page refresh does not lose them. |
| **Timer enforced on the server** | The exam auto-submits when time runs out. Submissions that arrive more than 30 s late (`EXAM_SUBMIT_GRACE_SECONDS`) are not graded. |
| **Negative marking** | Set per exam. Wrong answers lose marks; unanswered questions are never penalised. |
| **Automatic results** | Score, percentage, pass/fail, correct/wrong/unanswered counts, and a review of every question with the right answer, the explanation and the page to read again. |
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
├── exams/              # Subject, Chapter, Exam, Question, Choice + exam-taking views
│   └── management/commands/seed_demo.py
├── questionbank/       # CSV/JSON import, AI question generator (Claude), generation jobs
│   └── management/commands/import_questions.py, generate_questions.py
├── results/            # Attempt, its random question paper, grading, result/leaderboard/certificate views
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
python manage.py seed_demo          # optional: sample exams, incl. a Biology chapter question bank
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

1. **Subjects → Add** (for example "Class 11 Biology"), then **Chapters → Add** ("Plant Kingdom").
2. **Exams → Add**: title, category, subject, chapter, duration (minutes), negative marks,
   pass %, retakes, and (optionally) the open and close times. Under **Question paper**, set
   *questions per attempt* (for example 30) and leave the shuffle boxes ticked. Save.
3. Fill its question bank, using the buttons in the exam's **Question bank** section:
   - **Generate with AI from a PDF**: upload the chapter PDF and choose how many questions of
     each type. Wait for the job to finish (the page refreshes itself).
   - **Import a file**: a CSV or JSON file of questions you already have
     (`python manage.py import_questions <exam id> file.csv` does the same).
   - **Add a question**: type one in by hand.
4. **Review waiting questions**: read each one, correct mistakes, then select them and choose
   **Approve selected questions**. Only approved questions are used.

Only active exams with at least one approved multiple choice, true/false or fill-in-the-blank
question appear on the student dashboard.

## AI question generator setup

The generator uses Anthropic's Claude API (model `claude-opus-5-5`, set `QUESTION_AI_MODEL` to change it).

1. Create an API key at https://console.anthropic.com/ and set it on the server:
   `export ANTHROPIC_API_KEY=...` (Windows: `set ANTHROPIC_API_KEY=...`). Never put the key in the code.
2. Restart the server. Generation runs in a background thread of the web server.
   If your host stops background threads, set `QUESTION_AI_RUN_IN_BACKGROUND=0` and run
   `python manage.py generate_questions` (for example every minute from cron) instead.

A PDF can be up to 20 MB, so upload one chapter at a time. The API is billed per use:
a 300-question chapter is several requests (at most 50 questions each), and the chapter is
cached between them to keep the cost down. If a job fails, the questions already written are
kept; select the job and choose **Run again**.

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
| `ANTHROPIC_API_KEY` | Needed only for the AI question generator. |
| `DJANGO_MEDIA_ROOT` | Where uploaded chapter PDFs are stored (default `media/`). They are never served publicly. |
| `DATABASE_NAME`, `DATABASE_USER`, `DATABASE_PASSWORD`, `DATABASE_HOST`, `DATABASE_PORT` | Set these to use PostgreSQL (also uncomment `psycopg` in `requirements.txt`). SQLite is used when they are not set. |

Run `python manage.py collectstatic` and serve the app with `gunicorn exam_portal.wsgi`.
WhiteNoise serves the static files.
