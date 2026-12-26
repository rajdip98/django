# Test report

Automated results for the Teacher Enterprise Module. Regenerate them at any time with `php tests/run-all.php` (see INSTALLATION.md §8).

| | |
|---|---|
| Date (UTC) | 2026-12-26 10:09 |
| PHP | 8.3.6 (the code is written for PHP 7.4 and newer) |
| Database | MariaDB 10.11 (MySQL-compatible), a fresh throwaway database per suite |
| Web server | PHP built-in server running the module's real pages and APIs |
| Gateways | a local stand-in for Razorpay, RazorpayX and PhonePe (`tests/fake-gateway.php`) — no real money, no real keys |
| **Result** | **378 checks passed, 0 failed** |

## Suites

| Suite | Covers | Passed | Failed | Time |
|---|---|---|---|---|
| `tests/permission-tests.php` | Privacy, admin access, locks, access requests | 99 | 0 | 0.9s |
| `tests/payment-tests.php` | Commission split, failed and duplicate payments, gateways, refunds | 88 | 0 | 1.8s |
| `tests/wallet-tests.php` | Withdrawals, double spending, payouts, ledger | 85 | 0 | 1.1s |
| `tests/security-tests.php` | Unauthorised calls, CSRF, XSS, SQL injection, sign-in, portal adapters, audit log | 106 | 0 | 1.8s |

Every suite also checks at the end that the server logged **no PHP warning or error** during the whole run.

## The 14 required tests

| # | Required test | Suite | Checks | Result |
|---|---|---|---|---|
| 1 | Teacher A cannot see Teacher B's questions | permission-tests | 12 | PASS |
| 2 | Teacher B cannot see Teacher A's exams | permission-tests | 10 | PASS |
| 3 | The admin can see everything | permission-tests | 12 | PASS |
| 4 | The admin can lock and unlock | permission-tests | 10 | PASS |
| 5 | Locks cannot be bypassed | permission-tests | 22 | PASS |
| 6 | Access requests work | permission-tests | 29 | PASS |
| 7 | Unauthorised API calls are rejected | security-tests | 18 | PASS |
| 8 | ₹10 payment credits ₹3 to the correct teacher | payment-tests | 17 | PASS |
| 9 | A failed payment gives no commission | payment-tests | 24 | PASS |
| 10 | Duplicate webhooks give no duplicate commission | payment-tests | 12 | PASS |
| 11 | A teacher cannot withdraw another teacher's money | wallet-tests | 13 | PASS |
| 12 | No double spending of reserved money | wallet-tests | 20 | PASS |
| 13 | A payout updates the balances correctly | wallet-tests | 25 | PASS |
| 14 | Sensitive admin actions are audit-logged | security-tests | 19 | PASS |

## Other checks done during development

These were run on the same local setup with helper scripts that are not part of the module:

* every admin, teacher and student page opened as every role (60 page loads): right page or "Not allowed", no PHP warnings, no inline scripts or styles;
* the demo data imported and signed in to (16 checks);
* screenshots of the admin dashboard, withdrawals, the teacher pages on a phone-sized screen and the sign-in page, with no JavaScript errors;
* the schema, indexes and demo data imported with the standard `mysql` command-line tool;
* a scan for PHP 8-only syntax (none found) and `php -l` on every file.

## Not covered by automated tests

* Real Razorpay, PhonePe and RazorpayX servers: the requests, signatures and webhook formats are tested against the stand-in; try one small real payment and one real payout after adding live keys.
* E-mail sending (`mail()`), which depends on the hosting server.
* The portal's real sign-in: the "session" and "callback" adapters are tested with a stand-in portal (`tests/fake-portal.php`); check once with the real portal after configuring them (INTEGRATION.md §1).

## Every check

The full list from the run above, by suite and section.

### permission-tests

**Setup**

- ✅ teacher A signs in
- ✅ teacher B signs in
- ✅ teacher C signs in
- ✅ admin signs in

**Test 1 — Teacher A cannot see Teacher B's questions**

- ✅ A listing B's bank questions → 404 (not even told it exists)
- ✅ the answer carries none of B's content
- ✅ A reading one of B's questions by id → 404
- ✅ A's bank list holds A's banks only
- ✅ A downloading B's bank is refused
- ✅ A editing B's question → 404
- ✅ B's question is unchanged
- ✅ A deleting B's question → 404
- ✅ A adding a question to B's bank → 404
- ✅ A putting B's question into A's exam → 404
- ✅ the catalogue shows only the title of B's bank, never questions
- ✅ the vault page for B's bank → 404 for A

**Test 2 — Teacher B cannot see Teacher A's exams**

- ✅ B reading A's exam → 404
- ✅ B's exam list holds B's exams only
- ✅ B reading attempts of A's exam → 404
- ✅ B changing A's exam → 404
- ✅ B deleting A's exam → 404
- ✅ B unpublishing A's exam → 404
- ✅ A's exam is unchanged
- ✅ the exam page for A's exam → 404 for B
- ✅ B cannot see payments of A's exam
- ✅ B's earnings never list A's exam

**Test 3 — The admin sees everything**

- ✅ admin lists every teacher's banks
- ✅ admin sees questions still waiting for approval
- ✅ admin sees answers
- ✅ admin lists every teacher's exams
- ✅ admin opens A's exam
- ✅ admin exam page for B's exam opens
- ✅ admin vault page for A's bank opens
- ✅ the owner sees their own pending questions
- ✅ admin approves a pending question
- ✅ rejecting without a note is refused
- ✅ admin rejects with a note
- ✅ a teacher cannot approve questions

**Test 4 — The admin can lock and unlock**

- ✅ admin locks A's bank
- ✅ the lock is active
- ✅ a second lock on the same bank is refused (one active lock)
- ✅ the owner cannot unlock
- ✅ a teacher cannot lock anything
- ✅ admin unlocks the bank
- ✅ the lock is gone
- ✅ admin locks an exam
- ✅ admin unlocks the exam
- ✅ lock history is kept

**Test 5 — Locks cannot be bypassed**

- ✅ before the lock, C (with permission) can read A's bank
- ✅ after the lock, C's permission no longer opens the bank
- ✅ C cannot download the locked bank
- ✅ C cannot edit questions of the locked bank
- ✅ C cannot put locked questions into an exam
- ✅ the owner can still look at the locked bank
- ✅ the owner cannot edit while locked
- ✅ the owner cannot add questions while locked
- ✅ the owner cannot share a locked bank
- ✅ the owner cannot download a locked bank
- ✅ the owner cannot archive a locked bank (no way around the lock)
- ✅ exam questions from a locked bank are not given to students
- ✅ (the exam itself is not locked)
- ✅ a locked exam is closed to students
- ✅ the owner cannot edit a locked exam
- ✅ the owner cannot unpublish a locked exam
- ✅ the owner can still look at the locked exam
- ✅ a teacher-wide lock stops B adding questions
- ✅ a teacher-wide lock closes B's exams to students
- ✅ the admin can still change locked content
- ✅ the database refuses a second active lock for the same target
- ✅ after unlocking, C's earlier permission works again

**Test 6 — Access requests work**

- ✅ B sends an access request
- ✅ a second open request for the same bank is refused
- ✅ asking for your own bank is refused
- ✅ the owner (A) is notified
- ✅ the admin is notified
- ✅ while waiting, B still cannot read the bank
- ✅ another teacher (C) cannot answer the request
- ✅ the requester cannot approve their own request
- ✅ the owner approves (giving view only)
- ✅ B got view, not exam use
- ✅ the access is temporary (7 days)
- ✅ B can now read A's bank
- ✅ view-only access hides the answers
- ✅ B sees only approved questions
- ✅ view-only access cannot put questions into an exam
- ✅ an answered request cannot be answered again
- ✅ expired access no longer works
- ✅ the admin approves a request
- ✅ the request records that the admin decided
- ✅ permanent access with download
- ✅ the owner revokes the access
- ✅ revoked access no longer works
- ✅ the owner refuses a request
- ✅ a refused request gives no access
- ✅ the owner cannot approve while the admin lock is on (the lock wins)
- ✅ nobody can ask for a locked bank
- ✅ the requester can cancel a waiting request
- ✅ a teacher waiting for approval cannot create anything
- ✅ no PHP warnings or errors were logged by the server

### payment-tests

**Setup**

- ✅ student 1 signs in
- ✅ admin signs in
- ✅ teacher A signs in

**Test 8 — ₹10 paid → ₹3 to the right teacher, ₹7 to the platform**

- ✅ the split of ₹10 at 30% is ₹3 / ₹7
- ✅ ₹9.99 at 30%: teacher ₹2.99 (rounded down), platform ₹7.00
- ✅ 0% gives the teacher nothing
- ✅ student 1 starts a ₹10 payment
- ✅ before paying, the exam does not start (402)
- ✅ the signed success notification is processed
- ✅ teacher A (owner of the exam) got ₹3.00
- ✅ teacher B got nothing
- ✅ the platform kept ₹7.00
- ✅ the commission row records ₹10 → ₹3 / ₹7 at 30%
- ✅ the double-entry lines balance (1000 = 700 + 300)
- ✅ after the verified payment the exam starts
- ✅ 10 more paid students → ₹30.00 more for teacher A
- ✅ an exam set to 50% gives the teacher ₹5.00
- ✅ a teacher set to 40% gets ₹4.00
- ✅ the earlier payment keeps the rate of its own time (30%)
- ✅ a teacher cannot change the commission

**Test 9 — A failed payment gives nothing**

- ✅ the test checkout reports a failure
- ✅ the teacher got ₹0
- ✅ no commission row
- ✅ the exam does not open
- ✅ a failure notification is processed
- ✅ the payment is failed
- ✅ still ₹0 for the teacher
- ✅ a success for the wrong amount is turned into a failure
- ✅ no commission for the wrong amount
- ✅ the mismatch is in the audit log
- ✅ a late failure notice does not undo a verified payment
- ✅ UPI gives a payment link for the configured UPI ID
- ✅ a malformed UTR is refused
- ✅ a UTR puts the payment in the admin's check list
- ✅ a typed UTR alone gives the teacher nothing
- ✅ the exam stays closed while the UTR waits
- ✅ a teacher cannot approve a UPI payment
- ✅ the admin refuses the UTR
- ✅ a refused UTR gives nothing
- ✅ the admin approves the second UTR
- ✅ only a verified UPI payment gives the teacher ₹3.00
- ✅ approving twice does not pay twice
- ✅ a UTR already used for another payment is refused
- ✅ a student cannot look at another student's payment

**Test 10 — Duplicate notifications never pay twice**

- ✅ first delivery: processed
- ✅ second delivery of the same event: duplicate
- ✅ a new event id for the same payment is accepted…
- ✅ …but there is still one commission
- ✅ the teacher got ₹3.00 once
- ✅ 20 parallel notifications: no server errors ({"200":20})
- ✅ 20 parallel notifications → exactly one commission
- ✅ 20 parallel notifications → ₹3.00 once
- ✅ the repeated event is stored once
- ✅ a notification with a wrong signature is refused
- ✅ a notification without a signature is refused
- ✅ a signed but broken body is refused

**Razorpay (order, checkout signature, webhook)**

- ✅ a Razorpay order is created through the gateway
- ✅ checkout data has the order id and ₹10.00 in paise
- ✅ the secret key never reaches the browser
- ✅ a forged checkout signature is refused
- ✅ nothing credited for a forged signature
- ✅ the real checkout signature confirms the payment
- ✅ teacher A got ₹3.00
- ✅ the later Razorpay webhook is accepted
- ✅ checkout + webhook for one payment still pay ₹3.00 once
- ✅ a Razorpay webhook with a bad signature is refused
- ✅ replaying the checkout answer does not pay again
- ✅ a Razorpay refund notification is processed
- ✅ the refund took the ₹3.00 back
- ✅ the payment shows as refunded

**PhonePe (redirect and signed callback)**

- ✅ a PhonePe payment starts
- ✅ the student is sent to the PhonePe page
- ✅ a PhonePe callback with a bad X-VERIFY is refused
- ✅ the signed PhonePe callback is processed
- ✅ teacher A got ₹3.00
- ✅ the same callback again is a duplicate
- ✅ still ₹3.00 once

**Refunds take the teacher's share back**

- ✅ a teacher cannot refund
- ✅ the admin refunds ₹5 of ₹10
- ✅ half the payment back → half the teacher's share (₹1.50) back
- ✅ a payment is refunded once only
- ✅ a refunded payment no longer opens the exam
- ✅ a failed payment cannot be refunded

**The books still balance**

- ✅ every wallet matches its ledger, and debits equal credits
- ✅ money received from students (net of refunds) = gateway account
- ✅ teacher shares + platform shares = money received
- ✅ the audit chain is unbroken
- ✅ no PHP warnings or errors were logged by the server

### wallet-tests

**Setup**

- ✅ teacher A earned ₹90.00 from three ₹100 exams
- ✅ teacher B earned ₹30.00

**Payout accounts**

- ✅ a wrong UPI ID is refused
- ✅ two different account numbers are refused
- ✅ a wrong IFSC is refused
- ✅ teacher A adds a bank account
- ✅ the account number is stored encrypted
- ✅ the teacher's list shows only the last 4 digits

**Test 11 — A teacher cannot withdraw another teacher's money**

- ✅ B cannot use A's payout account
- ✅ B cannot take more than B's own ₹30 (A's ₹90 does not count)
- ✅ B asks for B's own ₹30 (extra teacher_id / wallet_id fields are ignored)
- ✅ A's wallet is untouched
- ✅ the ₹30 is held in B's own wallet
- ✅ B cannot cancel A's request
- ✅ B's list never shows A's requests
- ✅ B asking for A's transactions gets B's own
- ✅ B cannot call the admin action approve
- ✅ B cannot call the admin action details
- ✅ B cannot call the admin action teacher_wallet
- ✅ B cannot call the admin action adjust
- ✅ B cannot remove A's payout account

**Test 12 — No double spending of held money**

- ✅ 10 parallel ₹20 requests on ₹30 → exactly one accepted ({"409":9,"200":1})
- ✅ no server errors under the race
- ✅ C: balance ₹30, held ₹20, available ₹10
- ✅ one request is stored
- ✅ a repeated request key returns the same request
- ✅ A: ₹40 + ₹20 held once, ₹30 still available
- ✅ held money cannot be asked for again (₹31 > ₹30 available)
- ✅ less than the smallest withdrawal (₹20) is refused
- ✅ a third open request is allowed
- ✅ a fourth open request is refused (at most 3)
- ✅ a negative amount is refused
- ✅ a missing request key is refused
- ✅ an admin correction cannot take money that is held for a withdrawal
- ✅ A cancels the ₹20 request
- ✅ the ₹20 is available again (₹10 → ₹30)
- ✅ a request cannot be cancelled twice
- ✅ a second cancel does not add money
- ✅ refusing needs a reason
- ✅ the admin refuses C's request
- ✅ the refused amount went back to available

**Test 13 — A payout updates the balances**

- ✅ a teacher cannot approve their own request
- ✅ it cannot be marked paid before it is approved and sent
- ✅ the admin approves A's ₹40
- ✅ approval alone does not take the money (still held)
- ✅ an approved request cannot be cancelled by the teacher
- ✅ the operator sees the full account number to send the money
- ✅ looking at the bank details is logged
- ✅ the admin starts a manual transfer
- ✅ while the transfer is on its way the money stays held
- ✅ a wrong-looking bank reference is refused
- ✅ five parallel confirmations: no server errors
- ✅ after payment: balance −₹40, held −₹40, withdrawn +₹40 (once)
- ✅ the request is paid, with the bank reference
- ✅ one payout transaction in the ledger
- ✅ the teacher is told the money was sent
- ✅ the test payout provider accepted the transfer
- ✅ a provider transfer cannot be marked paid by hand
- ✅ a payout notice with the wrong amount changes nothing
- ✅ the provider reports the transfer failed
- ✅ a failed transfer gives the ₹20 back to available
- ✅ a provider success pays ₹25 once, even when the notice repeats
- ✅ money returned by the bank goes back into the wallet
- ✅ the returned withdrawal shows as failed
- ✅ the admin marks a manual transfer as failed
- ✅ C has the ₹30 back

**RazorpayX automatic payout (stand-in gateway)**

- ✅ RazorpayX accepted the transfer (contact, fund account, payout)
- ✅ the fund account is remembered for next time
- ✅ a RazorpayX notice with a bad signature is refused
- ✅ nothing changed
- ✅ the signed "payout.processed" notice is applied
- ✅ B's balance and held amount drop by ₹30
- ✅ the bank reference (UTR) from RazorpayX is stored

**The ledger cannot be changed**

- ✅ the database refuses: UPDATE tm_wallet_ledger SET amount_paise = amount_paise + 100 LIMIT 1
- ✅ the database refuses: DELETE FROM tm_wallet_ledger LIMIT 1
- ✅ the database refuses: UPDATE tm_wallet_transactions SET balance_change = 999999 LIMIT 1
- ✅ the database refuses: DELETE FROM tm_wallet_transactions LIMIT 1
- ✅ the database refuses: UPDATE tm_admin_audit_logs SET action = 'nothing' LIMIT 1
- ✅ the database refuses: DELETE FROM tm_admin_audit_logs LIMIT 1
- ✅ an admin correction is a new, balanced ledger entry
- ✅ the correction is logged
- ✅ every wallet equals the sum of its ledger lines; debits equal credits
- ✅ money paid out = payouts account (₹40)
- ✅ the audit chain is unbroken
- ✅ no PHP warnings or errors were logged by the server

### security-tests

**Setup**

- ✅ student signs in
- ✅ teacher A signs in
- ✅ teacher B signs in
- ✅ a pending teacher can sign in (to see the waiting message)
- ✅ admin signs in

**Test 7 — Unauthorised API calls are rejected (every action, every role)**

- ✅ 336 unauthorised calls were tried
- ✅ every one was refused with 401 (not signed in) or 403 (wrong role)
- ✅ an unknown action → 404
- ✅ a changing action sent as GET → 405 (no changes through links)
- ✅ a made-up API token → 401
- ✅ a visitor opening admin/index.php is sent to sign in
- ✅ a visitor opening admin/wallet-management.php is sent to sign in
- ✅ a visitor opening teacher/my-wallet.php is sent to sign in
- ✅ a visitor opening student/index.php is sent to sign in
- ✅ a student cannot open admin pages
- ✅ a teacher cannot open admin pages
- ✅ the admin is not a teacher (no wallet of their own)
- ✅ opening includes/helpers.php directly shows nothing (404, 0 bytes)
- ✅ opening includes/wallet-engine.php directly shows nothing (404, 0 bytes)
- ✅ opening includes/auth.php directly shows nothing (404, 0 bytes)
- ✅ opening config/config.example.php directly shows nothing (200, 0 bytes)
- ✅ opening tests/test-helpers.php directly shows nothing (404, 0 bytes)
- ✅ opening tests/fake-gateway.php directly shows nothing (404, 21 bytes)

**Suspended and pending teachers**

- ✅ a pending teacher cannot use the vault
- ✅ a pending teacher may fill in their profile…
- ✅ …but cannot make themselves active (extra fields are ignored)
- ✅ the admin suspends teacher B
- ✅ B's open session stops working at once (401)
- ✅ a suspended teacher cannot sign in
- ✅ once active again, B can sign in

**CSRF and same-origin checks**

- ✅ a change without the CSRF token is refused
- ✅ a wrong CSRF token is refused
- ✅ a request from another website is refused even with a token
- ✅ one user's token does not work in another user's session
- ✅ none of those created anything
- ✅ a form cannot send the user to another website after saving

**Cross-site scripting (XSS)**

- ✅ a bank with HTML in its title is saved as plain text
- ✅ a question with HTML is saved
- ✅ no raw HTML from users on teacher/question-vault.php
- ✅ no raw HTML from users on teacher/question-vault.php
- ✅ no raw HTML from users on admin/question-vault.php
- ✅ no raw HTML from users on admin/question-approval.php
- ✅ no raw HTML from users on admin/audit-logs.php
- ✅ the title is shown escaped (&lt;script&gt;)
- ✅ pages send a strict Content-Security-Policy (no inline scripts)
- ✅ pages cannot be framed; no MIME sniffing
- ✅ API answers are JSON with a locked-down policy

**SQL injection**

- ✅ search text "' OR 1=1 -- " is only text
- ✅ search text "\" OR \"\"=\"" is only text
- ✅ search text "1; DROP TABLE tm_wallets; --" is only text
- ✅ search text "%' UNION SELECT password_hash FROM tm_teacher_profiles -- " is only text
- ✅ a sort value "id; DROP TABLE tm_wallets" falls back to the default order
- ✅ a sort value "title desc, (select 1)" falls back to the default order
- ✅ a sort value "1 OR 1=1" falls back to the default order
- ✅ a bank id of "1 OR 1=1" is refused (422)
- ✅ a bank id of "1e1" is refused (422)
- ✅ a bank id of "-1" is refused (422)
- ✅ a bank id of "0x10" is refused (422)
- ✅ a bank id of "1;" is refused (422)
- ✅ an id sent as a list is refused
- ✅ the tables are all still there

**Sign-in protection and sessions**

- ✅ after 5 wrong passwords even the right one is refused for 15 minutes
- ✅ wrong passwords are logged
- ✅ signing in gives a new session id (no session fixation)
- ✅ the session cookie is HttpOnly and SameSite
- ✅ after signing out the old session no longer works
- ✅ the student's exam list carries no answers

**Test 14 — Sensitive admin actions are logged**

- ✅ "lock" is logged with the admin and the IP address
- ✅ "unlock" is logged with the admin and the IP address
- ✅ "permission_granted" is logged with the admin and the IP address
- ✅ "permission_revoked" is logged with the admin and the IP address
- ✅ "commission_settings" is logged with the admin and the IP address
- ✅ "wallet_adjustment" is logged with the admin and the IP address
- ✅ "payment_refund" is logged with the admin and the IP address
- ✅ "teacher_active" is logged with the admin and the IP address
- ✅ "report_exported" is logged with the admin and the IP address
- ✅ "withdrawal_approved" is logged with the admin and the IP address
- ✅ "payout_details_viewed" is logged with the admin and the IP address
- ✅ "payout_started" is logged with the admin and the IP address
- ✅ "payout_confirmed" is logged with the admin and the IP address
- ✅ the log keeps the reason given
- ✅ teachers cannot read the audit log
- ✅ the admin can search the audit log
- ✅ the audit log downloads as CSV
- ✅ the hash chain checks out (37 entries)
- ✅ a changed log entry is detected, at the right row (#27)

**Portal sign-in: "session" and "callback" adapters**

- ✅ session adapter: nobody signed in on the portal → 401
- ✅ the sign-in page sends people to the portal's sign-in, with no password form of its own
- ✅ a portal teacher's first visit makes a pending profile linked to the portal id (no password stored)
- ✅ a pending portal teacher cannot use the vault yet
- ✅ the admin is told a new teacher is waiting
- ✅ a portal admin (admin flag in the portal session) approves the teacher
- ✅ the approved portal teacher works in the vault, with the form token in the shared session
- ✅ dashboard: "Sign out" goes to the portal's sign-out page
- ✅ the same privacy rules apply: another teacher's question is "not found"
- ✅ a portal student who has not finished registration cannot pay
- ✅ after registration the same student can pay
- ✅ signing out on the portal signs out of the module too
- ✅ callback adapter: the function says nobody → 401
- ✅ the same portal id maps to the same teacher profile
- ✅ a signed-in portal user opening the module goes straight to the dashboard
- ✅ role "admin" from the function opens the admin API
- ✅ an unknown role from the function is treated as nobody
- ✅ a teacher without a portal id is treated as nobody
- ✅ the callback file itself shows nothing when opened
- ✅ no PHP warnings or errors were logged by the server
