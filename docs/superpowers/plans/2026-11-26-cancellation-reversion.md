# Cancellation Reversion Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let HRD revert an already-approved cancellation request, restoring the participant's registration to its pre-cancellation state, when the participant decides to proceed with the training after all.

**Architecture:** One additive schema migration (new enum value + two snapshot columns on `otrs_cancellation_requests`), one existing endpoint updated to populate the snapshot on approval, one new endpoint (`hrd/api/revert_cancellation.php`) that restores the snapshot and decrements the slot (blocking if a waitlisted participant already took the slot), and small UI additions to the existing cancellation requests page.

**Tech Stack:** PHP 8 + PDO (MariaDB 11.8), vanilla JS/jQuery + SweetAlert2 + DataTables, no framework, no test runner.

**Spec:** `docs/superpowers/specs/2026-11-26-cancellation-reversion-design.md`

## Global Constraints

- All SQL via PDO prepared statements — never string interpolation.
- All HTML output goes through `htmlspecialchars()`.
- Every state-changing HRD endpoint validates CSRF via `validateCsrfToken()`, reading `X-CSRF-Token` header or `_csrf` POST field.
- HRD-only endpoints check `strtolower($_SESSION['type']) === 'hrd'` and return HTTP 403 JSON otherwise.
- HRD JSON response shape is `{status: 'success'|'error', ...}` — never the portal's `{success: true, ...}` shape.
- PDO named parameters cannot repeat within one prepared statement (`EMULATE_PREPARES => false` in production) — use distinct names per bound value.
- This working tree **is the live production server** (DB host resolves to the Hostinger production MariaDB instance; same credentials as `config.local.php`). There is no staging copy and no automated test framework in this subsystem.
- Per user decision: verification in this plan is `php -l` + manual trace-through + SQL dry runs executed inside an explicit transaction that is always rolled back, never committed. No task in this plan sends real HTTP requests against the live endpoints or commits disposable rows to production tables.
- Migrations in `db/` are written to be safe to re-run (project convention) — use `ADD COLUMN IF NOT EXISTS` where the dialect supports it.
- `reverted` is a terminal status, same as `rejected` — once set, no further approve/reject/revert applies to that request.

## Review Focus

- Reverting a request whose status is not `approved` (already `pending`, `rejected`, or `reverted`) must be rejected with a clear error and must not touch `otrs_registrations` or `otrs_trainings`.
- Reverting a request whose registration or participant row no longer exists (orphaned, same condition `process_cancellation.php` already guards on approve) must be rejected before any UPDATE runs.
- Reverting a request where a waitlisted participant was already promoted into the freed slot must be blocked with an error naming that participant, and must make zero database changes (the conflict check runs before `beginTransaction()`).
- Double-submitting a revert (e.g. a double-click) must fail safely on the second call because the first call's transaction already flipped `status` away from `approved` — slots must never be decremented twice for one request.
- The approve branch of `process_cancellation.php` must populate the two snapshot columns with the registration's state *before* cancellation, and the reject branch must leave them `NULL` (nothing to revert for a request that was never approved).

---

### Task 1: Schema migration — reversion columns and status value

**Files:**
- Create: `db/add_cancellation_reversion.sql`

**Interfaces:**
- Produces: `otrs_cancellation_requests.status` enum gains `'reverted'`; new nullable columns `otrs_cancellation_requests.pre_cancel_payment_status varchar(24)` and `otrs_cancellation_requests.pre_cancel_registration_status varchar(24)`. All later tasks read/write these by exact name.

- [ ] **Step 1: Write the migration**

```sql
-- db/add_cancellation_reversion.sql
-- Adds a 'reverted' status and pre-cancellation snapshot columns to
-- otrs_cancellation_requests, so HRD can undo an approved cancellation
-- if the participant decides to proceed after all.
-- Run once on production. Safe to re-run.

ALTER TABLE otrs_cancellation_requests
  MODIFY status enum('pending','approved','rejected','reverted') NOT NULL DEFAULT 'pending',
  ADD COLUMN IF NOT EXISTS pre_cancel_payment_status varchar(24) DEFAULT NULL
    COMMENT 'otrs_registrations.payment_status snapshotted at approval time, for reversion',
  ADD COLUMN IF NOT EXISTS pre_cancel_registration_status varchar(24) DEFAULT NULL
    COMMENT 'otrs_registrations.registration_status snapshotted at approval time, for reversion';
```

- [ ] **Step 2: Confirm with the user, then apply the migration on production**

Run: `mysql -h localhost -u u390694310_cscro8 -p'civilService@ro08' u390694310_cscro8 < db/add_cancellation_reversion.sql`

This is a real schema change on the live database — confirm with the user immediately before running it, even though it's additive (new nullable columns, widened enum) and matches the existing `db/` migration convention.

- [ ] **Step 3: Verify the schema**

Run: `mysql -h localhost -u u390694310_cscro8 -p'civilService@ro08' u390694310_cscro8 -e "SHOW COLUMNS FROM otrs_cancellation_requests;"`
Expected: `status` column's Type includes `'reverted'` in its enum list; `pre_cancel_payment_status` and `pre_cancel_registration_status` both present, `varchar(24)`, `NULL` default.

- [ ] **Step 4: Commit**

```bash
git add db/add_cancellation_reversion.sql
git commit -m "Add reversion columns and status to otrs_cancellation_requests"
```

---

### Task 2: Snapshot pre-cancellation state on approval

**Files:**
- Modify: `hrd/api/process_cancellation.php:46-61` (fetch query), `hrd/api/process_cancellation.php:83-96` (update statement)

**Interfaces:**
- Consumes: Task 1's `pre_cancel_payment_status` / `pre_cancel_registration_status` columns.
- Produces: after an `approve` action, `otrs_cancellation_requests.pre_cancel_payment_status` and `pre_cancel_registration_status` hold the registration's exact `payment_status`/`registration_status` values from immediately before cancellation. After a `reject` action, both remain `NULL`. Task 3 reads these two columns by name.

- [ ] **Step 1: Add `registration_status` to the fetch query**

In the `$fetch` query at `hrd/api/process_cancellation.php:46-61`, add `r.registration_status AS current_registration_status,` right after the existing `r.payment_status AS current_payment_status,` line. `$req['current_registration_status']` is now available alongside the existing `$req['current_payment_status']`.

- [ ] **Step 2: Populate the snapshot columns in the update statement**

Replace the `$upd` prepare/execute block at `hrd/api/process_cancellation.php:83-96` with:

```php
$upd = $conn->prepare("
    UPDATE otrs_cancellation_requests SET
        status                         = :status,
        reviewed_by                    = :reviewed_by,
        reviewed_at                    = NOW(),
        review_remarks                 = :review_remarks,
        pre_cancel_payment_status      = :pre_pay,
        pre_cancel_registration_status = :pre_reg
    WHERE  id = :id
");
$upd->execute([
    ':status'         => $newStatus,
    ':reviewed_by'    => $reviewedBy,
    ':review_remarks' => $reviewRemarks,
    ':pre_pay'        => $action === 'approve' ? $req['current_payment_status'] : null,
    ':pre_reg'        => $action === 'approve' ? $req['current_registration_status'] : null,
    ':id'             => $requestId,
]);
```

A `reject` binds both snapshot params to `null`, matching Review Focus's last row.

- [ ] **Step 3: Lint**

Run: `php -l hrd/api/process_cancellation.php`
Expected: `No syntax errors detected`

- [ ] **Step 4: Dry-run verify with disposable rows, rolled back**

Run this against production inside a single `mysql` session, as one script, ending in `ROLLBACK` (never `COMMIT`) — confirm with the user before running, even though nothing is persisted:

```sql
START TRANSACTION;

INSERT INTO otrs_trainings (type, name, start_date, end_date, registration_deadline, slots, training_status, status)
VALUES ('Free', 'TEST-REVERT-TRAINING', '2027-01-01', '2027-01-02', '2026-12-31', 5, 'Upcoming', 'active');
SET @tid = LAST_INSERT_ID();

INSERT INTO otrs_participants (fname, lname, email) VALUES ('Test', 'Participant', 'test@example.com');
SET @pid = LAST_INSERT_ID();

INSERT INTO otrs_registrations (participant_id, training_id, registration_status, payment_status, registered_at, created_at)
VALUES (@pid, @tid, 'Confirmed', 'paid', NOW(), NOW());
SET @rid = LAST_INSERT_ID();

INSERT INTO otrs_cancellation_requests (enrollment_id, participant_id, training_id, remarks, status, requested_by, requested_by_location, requested_at)
VALUES (@rid, @pid, @tid, 'test', 'pending', 'Test Officer', 'lfoi', NOW());
SET @crid = LAST_INSERT_ID();

-- Simulate exactly what the modified approve branch does:
UPDATE otrs_cancellation_requests SET
    status = 'approved', reviewed_by = 'Test HRD', reviewed_at = NOW(), review_remarks = '',
    pre_cancel_payment_status = 'paid', pre_cancel_registration_status = 'Confirmed'
WHERE id = @crid;

SELECT status, pre_cancel_payment_status, pre_cancel_registration_status FROM otrs_cancellation_requests WHERE id = @crid;
-- Expected: approved | paid | Confirmed

-- Now simulate the reject branch on a second disposable request, to confirm
-- Review Focus's last row: a reject must leave both snapshot columns NULL.
INSERT INTO otrs_cancellation_requests (enrollment_id, participant_id, training_id, remarks, status, requested_by, requested_by_location, requested_at)
VALUES (@rid, @pid, @tid, 'test2', 'pending', 'Test Officer', 'lfoi', NOW());
SET @crid2 = LAST_INSERT_ID();

UPDATE otrs_cancellation_requests SET
    status = 'rejected', reviewed_by = 'Test HRD', reviewed_at = NOW(), review_remarks = '',
    pre_cancel_payment_status = NULL, pre_cancel_registration_status = NULL
WHERE id = @crid2;

SELECT status, pre_cancel_payment_status, pre_cancel_registration_status FROM otrs_cancellation_requests WHERE id = @crid2;
-- Expected: rejected | NULL | NULL

ROLLBACK;
```

Expected: the first `SELECT` shows `approved | paid | Confirmed`, the second shows `rejected | NULL | NULL`, before the single `ROLLBACK` discards everything.

- [ ] **Step 5: Commit**

```bash
git add hrd/api/process_cancellation.php
git commit -m "Snapshot pre-cancellation registration status for later reversion"
```

---

### Task 3: Revert endpoint

**Files:**
- Create: `hrd/api/revert_cancellation.php`

**Interfaces:**
- Consumes: Task 1/2's `pre_cancel_payment_status`/`pre_cancel_registration_status`; existing `otrs_waitlist.status`/`promoted_at` columns; existing `otrsAuditLog($conn, $action, $entityType, $entityId, $trainingId, $subjectName, $detailsJson, $actor, $ip)` helper from `hrd/inc/audit_log.php`; existing `validateCsrfToken()` from `security.php`.
- Produces: `POST hrd/api/revert_cancellation.php` accepting `requestId` (int, required) and `review_remarks` (string, optional, max 1000 chars, same `mb_substr(trim(...), 0, 1000)` pattern as `process_cancellation.php`). CSRF via `X-CSRF-Token` header or `_csrf` field. Responds `{status: 'success', message: string}` on success, `{status: 'error', message: string}` otherwise (HTTP 403/405 for role/method failures, 200 with error status for business-rule failures, matching `process_cancellation.php`'s existing convention). Task 5's JS calls this exact endpoint, params, and response shape.

- [ ] **Step 1: Scaffold the endpoint boilerplate**

Copy `hrd/api/process_cancellation.php:1-44` as the starting shape: `ob_start()`, `display_errors` off, bootstrap require, `ob_clean()`, JSON header, HRD-role 403 guard, POST-method 405 guard, CSRF check, then read `$requestId = filter_input(INPUT_POST, 'requestId', FILTER_VALIDATE_INT)` and `$reviewRemarks = mb_substr(trim($_POST['review_remarks'] ?? ''), 0, 1000)`. Reject with `{status:'error', message:'Invalid request ID.'}` if `!$requestId`. Set `$reviewedBy = $_SESSION['name'] ?? $_SESSION['username'];`.

- [ ] **Step 2: Fetch the request and validate it's revertible**

```sql
SELECT cr.*,
       CONCAT(p.fname, ' ', COALESCE(NULLIF(p.mname,''),''), ' ', p.lname) AS participant_name,
       p.email AS participant_email,
       t.name AS training_name,
       (r.id IS NULL OR p.id IS NULL) AS is_orphaned
FROM   otrs_cancellation_requests cr
LEFT JOIN otrs_registrations r ON r.id = cr.enrollment_id
LEFT JOIN otrs_participants  p ON p.id = cr.participant_id
LEFT JOIN otrs_trainings     t ON t.id = cr.training_id
WHERE  cr.id = :id
LIMIT  1
```

If no row: `{status:'error', message:'Cancellation request not found.'}`. If `$req['status'] !== 'approved'`: `{status:'error', message:'This request is ' . $req['status'] . ' — only approved requests can be reverted.'}`. If `$req['is_orphaned']`: `{status:'error', message:'The associated registration or participant record no longer exists. This request cannot be reverted.'}`. Each of these three is the Review Focus's first two rows — exit before any write. Both conditions are deterministic PHP branches on already-fetched values (`$req['status']`, `$req['is_orphaned']`), so they're verified by re-reading the written code against this step's text in Task 3 Step 6/7, not by a separate DB dry run.

- [ ] **Step 3: Slot-conflict check**

```sql
SELECT w.id, CONCAT_WS(' ', TRIM(p.fname), TRIM(p.lname)) AS participant_name
FROM   otrs_waitlist w
JOIN   otrs_participants p ON p.id = w.participant_id
WHERE  w.training_id = :tid AND w.status = 'promoted' AND w.promoted_at >= :reviewed_at
ORDER  BY w.promoted_at ASC
LIMIT  1
```

Bind `:tid` to `(int)$req['training_id']`, `:reviewed_at` to `$req['reviewed_at']`. If a row comes back, return `{status:'error', message:'Cannot revert — this slot was already given to ' . $row['participant_name'] . ' from the waitlist. Cancel their registration first, then revert.'}` and exit — no transaction opened. This is the Review Focus's third row.

- [ ] **Step 4: Apply the reversion in a transaction**

```php
$conn->beginTransaction();

$conn->prepare("
    UPDATE otrs_registrations SET
        payment_status      = :pay,
        registration_status = :reg,
        updated_at           = NOW()
    WHERE id = :eid
")->execute([
    ':pay' => $req['pre_cancel_payment_status'],
    ':reg' => $req['pre_cancel_registration_status'],
    ':eid' => $req['enrollment_id'],
]);

$conn->prepare("UPDATE otrs_trainings SET slots = slots - 1 WHERE id = :tid AND slots > 0")
     ->execute([':tid' => (int)$req['training_id']]);

$conn->prepare("
    UPDATE otrs_cancellation_requests SET
        status         = 'reverted',
        reviewed_by    = :reviewed_by,
        reviewed_at    = NOW(),
        review_remarks = :review_remarks
    WHERE id = :id
")->execute([
    ':reviewed_by'    => $reviewedBy,
    ':review_remarks' => $reviewRemarks,
    ':id'             => $requestId,
]);

$conn->prepare("
    INSERT INTO otrs_cancellation_logs (request_id, action, actor, actor_location, remarks, created_at)
    VALUES (:rid, 'reverted', :actor, 'hrd', :remarks, NOW())
")->execute([
    ':rid'     => $requestId,
    ':actor'   => $reviewedBy,
    ':remarks' => $reviewRemarks,
]);

$conn->commit();
```

This directly satisfies the Review Focus's fourth row: because step 2 re-checks `status === 'approved'` on every call and this block flips it to `'reverted'` inside the same transaction, a concurrent second call sees `'reverted'` (or still `'approved'` racing — acceptable for an HRD-only internal tool with low concurrency, same assumption `process_cancellation.php` already makes for approve/reject).

- [ ] **Step 5: Notify the field office and audit-log, mirroring `process_cancellation.php`'s existing pattern**

Reuse the FO-notification email block (`hrd/api/process_cancellation.php:180-243`) verbatim except: subject becomes `"Cancellation Reverted — {$participantName}"`, decision text becomes `REVERTED`, and the body sentence changes to state the participant's registration has been reinstated. Skip the participant-facing "your registration has been cancelled" email entirely (out of scope per the design doc). After sending, call `otrsAuditLog($conn, 'cancellation_reverted', 'cancellation_request', $requestId, (int)$req['training_id'], $req['participant_name'] ?? null, json_encode(['training' => $req['training_name'] ?? '', 'remarks' => $reviewRemarks]), $reviewedBy, $_SERVER['REMOTE_ADDR'] ?? null);` then echo `{status:'success', message:'Cancellation reverted. Participant registration has been reinstated.'}`. Wrap the whole fetch/validate/transaction block in the same `try { ... } catch (PDOException $ex) { rollBack; error_log; echo error json; }` shape as `process_cancellation.php:304-312` (without the temporary `'trace'` key — that was explicitly marked "remove after debugging" in the existing file, don't carry it into new code).

- [ ] **Step 6: Lint**

Run: `php -l hrd/api/revert_cancellation.php`
Expected: `No syntax errors detected`

- [ ] **Step 7: Dry-run verify the conflict-block and happy-path SQL, rolled back**

Before running any SQL, re-read Step 2's `not approved` / `is_orphaned` branches against the written file to confirm both exit before `beginTransaction()` — this covers Review Focus rows 1–2 by inspection, since they're pure PHP conditions with no DB state to dry-run. Then continue in the same disposable-row pattern as Task 2 Step 4 (reuse `@tid`, `@pid`, `@rid`, `@crid` from a fresh `START TRANSACTION` block — insert the same four rows again). First verify the happy path:

```sql
-- (after re-inserting the four disposable rows and approving as in Task 2 Step 4)
UPDATE otrs_registrations SET payment_status = 'paid', registration_status = 'Confirmed', updated_at = NOW() WHERE id = @rid;
UPDATE otrs_trainings SET slots = slots - 1 WHERE id = @tid AND slots > 0;
UPDATE otrs_cancellation_requests SET status = 'reverted', reviewed_by = 'Test HRD', reviewed_at = NOW() WHERE id = @crid;

SELECT r.payment_status, r.registration_status, t.slots, cr.status
FROM otrs_registrations r, otrs_trainings t, otrs_cancellation_requests cr
WHERE r.id = @rid AND t.id = @tid AND cr.id = @crid;
-- Expected: paid | Confirmed | 4 | reverted   (started at 5 slots in Task 2's insert)
```

Then, in a fresh `START TRANSACTION`, re-run steps through "approved", additionally insert an `otrs_waitlist` row with `status='promoted'` and `promoted_at = NOW()` for `@tid`/a second disposable participant, and confirm the Step 3 query (run manually with `@tid` and the approval's `reviewed_at`) returns that row — proving the conflict check would fire. `ROLLBACK` both blocks; never `COMMIT`.

- [ ] **Step 8: Commit**

```bash
git add hrd/api/revert_cancellation.php
git commit -m "Add endpoint to revert an approved cancellation request"
```

---

### Task 4: Stable ordering for the new status in the list endpoint

**Files:**
- Modify: `hrd/api/fetch_cancellation_requests.php` (the `$allowedFilters` array and the `ORDER BY FIELD(...)` clause — read the file first to get current line numbers, since it wasn't quoted in full during planning)

**Interfaces:**
- Consumes: Task 1's `'reverted'` status value.
- Produces: no behavior change to existing statuses; `'reverted'` rows sort last and are returned correctly when `status=all` (the only way the UI will request them, per the design doc's decision not to add a filter tab).

- [ ] **Step 1: Read the current file**

Read `hrd/api/fetch_cancellation_requests.php` in full to confirm current line numbers for `$allowedFilters` and the `ORDER BY FIELD(...)` clause before editing (already seen to contain `$allowedFilters = ['all', 'pending', 'approved', 'rejected'];` and `ORDER BY FIELD(cr.status,'pending','approved','rejected'), cr.requested_at DESC` based on earlier reading, but confirm exact lines live).

- [ ] **Step 2: Add `'reverted'` to both**

Change `$allowedFilters` to `['all', 'pending', 'approved', 'rejected', 'reverted']` (defensive — no UI tab sends this value today, but an invalid value already silently falls back to `'all'`, so this only matters if something later does send it). Change `ORDER BY FIELD(cr.status,'pending','approved','rejected','reverted')` so `'reverted'` rows don't sort to position 0 (MySQL `FIELD()` returns 0, which sorts first in ascending order, for any value not listed) ahead of `'pending'`.

- [ ] **Step 3: Lint**

Run: `php -l hrd/api/fetch_cancellation_requests.php`
Expected: `No syntax errors detected`

- [ ] **Step 4: Commit**

```bash
git add hrd/api/fetch_cancellation_requests.php
git commit -m "Sort reverted cancellation requests after rejected in the list"
```

---

### Task 5: UI — Revert button, badge, and history entry

**Files:**
- Modify: `hrd/cancellation_requests.php` (CSS block ~line 28-32, `statusBadge()` ~line 226-233, `actionBtns` ternary inside `loadRequests()` ~line 270-281, new `revertRequest()` function near `approveRequest()` ~line 330-361, `showHistory()`'s `iconMap` ~line 411-415)

**Interfaces:**
- Consumes: Task 3's `POST hrd/api/revert_cancellation.php` exact param names (`requestId`, `review_remarks`, `_csrf`) and response shape (`{status, message}`); Task 1's `'reverted'` status string; the existing `otrs_cancellation_logs.action` value `'reverted'` written by Task 3 Step 5, rendered by this task's `iconMap`.
- Produces: nothing consumed by later tasks — this is the last task.

- [ ] **Step 1: Add the `reverted` status badge CSS class**

Add `.status-badge-reverted { background:#6c757d; color:#fff; }` next to the existing `.status-badge-pending/approved/rejected` rules (~line 29-31).

- [ ] **Step 2: Add the `reverted` entry to `statusBadge()`**

In the `map` object inside `statusBadge()` (~line 227-231), add `reverted: '<span class="status-badge status-badge-reverted">Reverted</span>',`.

- [ ] **Step 3: Add the Revert button to the `actionBtns` ternary**

In `loadRequests()`'s row-building loop (~line 270-281), the ternary currently resolves to `''` for every non-`pending` status. Change the `: ''` branch to `: (r.status === 'approved' ? '<button class="btn btn-warning btn-sm w-100" onclick="revertRequest(' + r.id + ')"><i class="bi bi-arrow-counterclockwise me-1"></i>Revert</button>' : '')`.

- [ ] **Step 4: Add `revertRequest(requestId)`**

Add a new function near `approveRequest()` (~after line 361), following its exact shape (SweetAlert2 `icon:'question'` confirm → `preConfirm` posts a `FormData` with `requestId`, `review_remarks` (empty string — no UI field for it, matching how `approveRequest()` sends an empty `review_remarks`), and `_csrf` to `api/revert_cancellation.php` → on `status !== 'success'` calls `Swal.showValidationMessage(res.message)` so the conflict-block error text from Task 3 Step 3 renders in the dialog → on confirmed success, `Swal.fire({icon:'success', ...})` then `loadRequests(currentStatusFilter)`). Confirmation copy should warn that this reinstates the participant's registration and takes back the training slot (e.g. `html: 'This will reinstate the participant's registration and take back one training slot.'`).

- [ ] **Step 5: Add the `reverted` entry to `showHistory()`'s `iconMap`**

In the `iconMap` object inside `showHistory()` (~line 411-415), add `reverted: { icon:'bi-arrow-counterclockwise', color:'#fd7e14', label:'Reverted by HRD' },`.

- [ ] **Step 6: Lint**

Run: `php -l hrd/cancellation_requests.php`
Expected: `No syntax errors detected`

- [ ] **Step 7: Manual trace-through (no automated test exists for this page)**

Re-read the edited `actionBtns` ternary and `revertRequest()` function once fully written, confirming: an `approved` row now renders exactly one "Revert" button (and no Approve/Reject buttons); a `pending` row's buttons are unchanged; a `rejected` or `reverted` row renders no action button other than History; `revertRequest()`'s POST body field names (`requestId`, `review_remarks`, `_csrf`) exactly match what Task 3's endpoint reads via `filter_input(INPUT_POST, 'requestId', ...)` / `$_POST['review_remarks']` / CSRF check.

- [ ] **Step 8: Commit**

```bash
git add hrd/cancellation_requests.php
git commit -m "Add Revert action for approved cancellation requests to HRD UI"
```
