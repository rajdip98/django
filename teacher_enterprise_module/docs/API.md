# API reference

Eight JSON APIs live in `api/`. Every call goes to `api/<file>.php?action=<action>`. The same code serves the dashboards (forms and `fetch` calls) and any script of the portal.

## Calling the API

* **Sign-in**: the browser session (cookie) or `Authorization: Bearer <token>` (see INTEGRATION.md §6).
* **CSRF**: every `POST` from a browser session must carry the form token, as the header `X-CSRF-Token` or the field `_csrf`, and come from the same site. Get it with `GET ?action=csrf` (any file). Bearer-token calls and gateway webhooks do not use it.
* **Body**: `POST` takes `application/json` or a normal form. Unknown fields are ignored; ids, amounts and texts are validated on the server.
* **Amounts** are sent in rupees (`"amount": "150.50"`) and returned in paise (`amount_paise: 15050`).
* **Lists** accept `page`, `q` (search), `sort`, `dir` (`asc`/`desc`) and the filters of that list (`status`, `teacher_id`, `exam_id`, `type`, `scope`, `target_type`, `target_id`, `locked`, `event`). Sort columns come from a fixed list per table; anything else falls back to the default. They return `{"rows": [...], "total": n, "page": n, "per_page": n}`.

### Answers

```
200  {"ok": true,  "data": {...}}
4xx  {"ok": false, "error": "A plain-language message", "field": "amount"}
```

| Status | Meaning |
|---|---|
| 422 | a field is missing or wrong (`field` names it) |
| 401 | not signed in |
| 403 | signed in, but this role or this person may not do it (also: pending teacher, wrong CSRF token, bad webhook signature) |
| 404 | the item does not exist **or belongs to someone else** — the API never says which, so ids of other teachers cannot be probed |
| 405 | wrong method (`GET` for a `POST` action) |
| 409 | not possible in the item's current state (e.g. approving a withdrawal twice, paying for an exam already paid) |
| 429 | rate limit reached; try later |
| 500 | an unexpected error: nothing was changed, the details are in the server log only |

The checks run in this order for every call: method → sign-in and role → CSRF → rate limit → the action's own ownership and state checks.

### Roles

* **teacher** — an *active* teacher. A *pending* teacher may only use the actions marked "also pending teachers".
* **admin** — every admin; sees and manages everything. Payout steps that move money (`start_payout`, `confirm_paid`) may be limited to listed payout operators.
* **student** — a registered student (exams and their own payments only).
* **service** — a server-to-server token (read-only statistics).
* **anyone (signature checked)** — gateway webhooks; refused without a valid signature.

## Actions

The table below is generated from the route list in the code. "Rate limit" is per person (or per IP address) and action, on top of the general sign-in limit.

### api/teacher-api.php

| action | method | who may call | fields read by the action | rate limit |
|---|---|---|---|---|
| `me` | GET | teacher (also pending teachers) | – |  |
| `dashboard` | GET | teacher | – |  |
| `update_profile` | POST | teacher (also pending teachers) | `name`, `subject`, `phone` | 30 / 1 h |
| `change_password` | POST | teacher (also pending teachers) | `new_password`, `current_password` | 10 / 1 h |
| `notifications` | GET | teacher, admin (also pending teachers) | – |  |
| `notifications_read` | POST | teacher, admin (also pending teachers) | – (marks all as read) |  |
| `list` | GET | admin | + list filters |  |
| `get` | GET | admin | `id` |  |
| `set_status` | POST | admin | `status`, `id`, `note` |  |
| `create` | POST | admin | `name`, `email`, `password`, `subject` | 60 / 1 h |

### api/question-api.php

| action | method | who may call | fields read by the action | rate limit |
|---|---|---|---|---|
| `banks` | GET | teacher, admin | + list filters |  |
| `catalogue` | GET | teacher | – |  |
| `bank_create` | POST | teacher | `title`, `subject`, `class_level`, `description` | 60 / 1 h |
| `bank_update` | POST | teacher, admin | `bank_id`, `title`, `subject`, `class_level`, `description` |  |
| `bank_archive` | POST | teacher, admin | `bank_id`, `state` |  |
| `questions` | GET | teacher, admin | `bank_id`, + list filters |  |
| `question_get` | GET | teacher, admin | `id` |  |
| `question_create` | POST | teacher, admin | `bank_id`, `qtype`, `question_text`, `options`, `correct_answer`, `explanation`, `marks`, `difficulty` | 300 / 1 h |
| `question_update` | POST | teacher, admin | `id` + the question fields |  |
| `question_delete` | POST | teacher, admin | `id` |  |
| `upload_csv` | POST | teacher, admin | `bank_id`, `preview` | 30 / 1 h |
| `download` | GET | teacher, admin | `bank_id` | 30 / 1 h |
| `pending` | GET | admin | – |  |
| `review` | POST | admin | `ids`, `decision`, `note` |  |

### api/permission-api.php

| action | method | who may call | fields read by the action | rate limit |
|---|---|---|---|---|
| `requests` | GET | teacher, admin | `box` |  |
| `request_create` | POST | teacher | `bank_id`, `duration_days`, `message` | 30 / 1 h |
| `request_cancel` | POST | teacher | `id` |  |
| `request_decide` | POST | teacher, admin | `id`, `decision`, `note`, `give_`, `duration_days`, `limit` |  |
| `permissions` | GET | teacher, admin | `box` |  |
| `grant` | POST | teacher, admin | `bank_id`, `email`, `teacher_id`, `duration_days` | 60 / 1 h |
| `revoke` | POST | teacher, admin | `id`, `reason` |  |
| `locks` | GET | admin | – |  |
| `lock` | POST | admin | `target_type`, `target_id`, `reason` |  |
| `unlock` | POST | admin | `lock_id`, `target_type`, `target_id` |  |

### api/exam-api.php

| action | method | who may call | fields read by the action | rate limit |
|---|---|---|---|---|
| `exams` | GET | teacher, admin | + list filters |  |
| `exam_get` | GET | teacher, admin | `id` |  |
| `exam_create` | POST | teacher | `title`, `description`, `subject`, `class_level`, `price` (₹), `duration_minutes` | 60 / 1 h |
| `exam_update` | POST | teacher, admin | `id` + the exam fields |  |
| `exam_delete` | POST | teacher, admin | `id` |  |
| `add_questions` | POST | teacher, admin | `exam_id`, `question_ids` |  |
| `remove_question` | POST | teacher, admin | `exam_id`, `question_id` |  |
| `submit` | POST | teacher | `id` |  |
| `review` | POST | admin | `id`, `decision`, `note` |  |
| `publish` | POST | teacher, admin | `id`, `visibility` |  |
| `attempts` | GET | teacher, admin | `exam_id`, + list filters |  |
| `student_exams` | GET | student | – |  |
| `student_start` | POST | student | `exam_id` | 60 / 1 h |
| `student_submit` | POST | student | `attempt_id`, `answers` |  |

### api/payment-api.php

| action | method | who may call | fields read by the action | rate limit |
|---|---|---|---|---|
| `providers` | GET | student | – |  |
| `create` | POST | student | `exam_id`, `provider`, `_redirect` | 30 / 10 min |
| `status` | GET | student | `payment_id` |  |
| `razorpay_verify` | POST | student | `razorpay_order_id`, `razorpay_payment_id`, `razorpay_signature` | 30 / 10 min |
| `upi_utr` | POST | student | `payment_id`, `utr` | 10 / 10 min |
| `mock_pay` | POST | student | `payment_id`, `outcome` |  |
| `phonepe_return` | GET | student | `order` |  |
| `webhook_razorpay` | POST | anyone (signature checked) | – | 600 / 1 min |
| `webhook_razorpayx` | POST | anyone (signature checked) | – | 600 / 1 min |
| `webhook_phonepe` | POST | anyone (signature checked) | – | 600 / 1 min |
| `webhook_mock` | POST | anyone (signature checked) | – | 600 / 1 min |
| `my_payments` | GET | teacher | + list filters |  |
| `list` | GET | admin | + list filters |  |
| `verify_upi` | POST | admin | `decision`, `id`, `note` |  |
| `refund` | POST | admin | `id`, `amount`, `reason` |  |

### api/wallet-api.php

| action | method | who may call | fields read by the action | rate limit |
|---|---|---|---|---|
| `wallet` | GET | teacher | – |  |
| `transactions` | GET | teacher, admin | `teacher_id`, + list filters |  |
| `statement` | GET | teacher, admin | `teacher_id` | 30 / 1 h |
| `earnings_daily` | GET | teacher | `days` |  |
| `earnings_by_exam` | GET | teacher | – |  |
| `payout_accounts` | GET | teacher | – |  |
| `payout_account_add` | POST | teacher | `method` (`upi`/`bank`), `upi_id` or `account_holder`, `account_number`, `account_number_confirm`, `ifsc`, `bank_name`; `label`, `is_default` | 20 / 1 h |
| `payout_account_remove` | POST | teacher | `id` |  |
| `payout_account_default` | POST | teacher | `id` |  |
| `wallets` | GET | admin | – |  |
| `teacher_wallet` | GET | admin | `teacher_id` |  |
| `adjust` | POST | admin | `direction`, `amount`, `reason`, `teacher_id` | 60 / 1 h |
| `reconcile` | GET | admin | – |  |

### api/withdrawal-api.php

| action | method | who may call | fields read by the action | rate limit |
|---|---|---|---|---|
| `mine` | GET | teacher | + list filters |  |
| `request` | POST | teacher | `amount`, `payout_account_id`, `note`, `idempotency_key` | 20 / 1 h |
| `cancel` | POST | teacher | `id` |  |
| `list` | GET | admin | + list filters |  |
| `details` | GET | admin | `id` |  |
| `approve` | POST | admin | `id`, `note` |  |
| `reject` | POST | admin | `id`, `note` |  |
| `start_payout` | POST | admin | `provider`, `id` | 60 / 1 h |
| `confirm_paid` | POST | admin | `id`, `reference` |  |
| `mark_failed` | POST | admin | `id`, `reason` |  |

### api/admin-api.php

| action | method | who may call | fields read by the action | rate limit |
|---|---|---|---|---|
| `stats` | GET | admin, service | – |  |
| `revenue_daily` | GET | admin | `days` |  |
| `revenue_by_teacher` | GET | admin | `from`, `to` |  |
| `revenue_by_exam` | GET | admin | `teacher_id` |  |
| `commission_settings` | GET | admin | – |  |
| `commission_save` | POST | admin | `scope`, `teacher_percent`, `default_price`, `min_withdrawal`, `note`, `scope_id` | 60 / 1 h |
| `commission_remove` | POST | admin | `scope`, `scope_id` |  |
| `audit_logs` | GET | admin | + list filters |  |
| `audit_verify` | POST | admin | – | 20 / 1 h |
| `export` | GET | admin | `kind`, `from`, `to` | 30 / 1 h |

## Examples

Teacher asks for ₹150 (browser session):

```
GET  /teacher_enterprise_module/api/withdrawal-api.php?action=csrf
POST /teacher_enterprise_module/api/withdrawal-api.php?action=request
     X-CSRF-Token: <token>
     {"amount": "150", "payout_account_id": 3, "idempotency_key": "wd-7f3a91c2e4"}
→ 200 {"ok": true, "data": {"withdrawal": {"id": 41, "status": "pending", "amount_paise": 15000}, "message": "Request sent. ₹150.00 is held until the admin pays it."}}
```

Sending it again with the same `idempotency_key` returns the same withdrawal ("This request was already sent."); ₹150 is held only once.

Another teacher trying to read it:

```
GET /teacher_enterprise_module/api/withdrawal-api.php?action=list      → 403 (admins only)
POST .../withdrawal-api.php?action=cancel {"id": 41}                   → 404
```

Razorpay webhook (from Razorpay's servers):

```
POST /teacher_enterprise_module/api/payment-api.php?action=webhook_razorpay
     X-Razorpay-Signature: <hex HMAC-SHA256 of the raw body with the webhook secret>
     X-Razorpay-Event-Id: evt_…
→ 200 {"ok": true, "data": {"result": "processed"}}     (a repeat: "duplicate")
```

## Pages

The pages in `admin/` and `teacher/` use these same actions (forms post to the API with `_redirect` back to the page). There is no action available to a page that is not in this list, and no page shows data that the API would refuse.
