# Cancellation reversion — design

## Intent / why

In `hrd/cancellation_requests.php`, once HRD approves a field-office
cancellation request, the participant's registration is marked
`cancelled` and the training slot is restored (and possibly given to
the next waitlisted participant). Currently there is no way back: if
the participant changes their mind and decides to proceed with the
training after all, HRD has no tool to undo the approval — they'd have
to manually re-edit the registration row outside the normal workflow.

This adds a "revert" action HRD can take on an **approved** cancellation
request, restoring the participant's registration to what it was
before cancellation.

## Goals

- HRD can revert an approved cancellation request back to an active
  registration, from the same page they approved it on.
- The restored registration gets back its exact prior
  `payment_status` / `registration_status` (not a guessed default).
- The training's `slots` count is decremented again to reflect the
  seat being taken back.
- The action is fully audited, same as approve/reject.

## Non-goals

- No "Reverted" filter tab — reverted requests show under "All" only.
- No reversion of **rejected** requests (rejection never changed the
  registration, so there's nothing to undo).
- No time limit tied to training start/end dates — HRD may revert at
  any time while the request is `approved`.
- No automated handling of the promoted-waitlist-participant case
  beyond blocking (see Approaches/decisions below) — HRD resolves it
  manually.

## Anti-goals

- Must never silently overbook a training (slots exceeding capacity).
- Must never silently bump an already-promoted waitlisted participant
  back onto the waitlist without HRD's explicit, separate action.

## Constraints found in the existing code

- `otrs_cancellation_requests.status` is currently
  `enum('pending','approved','rejected')` with no snapshot of the
  registration's pre-cancellation state — `process_cancellation.php`
  only reads `current_payment_status` transiently, it's never
  persisted.
- Approving a cancellation can auto-promote the next `otrs_waitlist`
  row into the freed slot (`hrd/api/process_cancellation.php:115-162`),
  creating a new `otrs_registrations` row and marking the waitlist
  entry `promoted`. If that happened, the original slot is no longer
  free — reverting the original cancellation has nowhere to put the
  participant back.
- `otrs_cancellation_logs.action` is a free-text `varchar(32)` logging
  `submitted|approved|rejected` — adding a new action value is
  additive, no migration needed there.

## Approaches considered

There's one sensible way to build this; the only real decisions were
about edge-case behavior, settled in conversation:

1. **Slot conflict when a waitlisted participant was already promoted
   into the freed slot.** Three options considered: (a) block the
   reversion with a named error, (b) allow it and overbook by one, (c)
   allow it and automatically demote the promoted participant back to
   the waitlist. **Decided: (a), block.** This matches the existing
   conservative pattern in `process_cancellation.php` (the `is_orphaned`
   check that forces a reject instead of silently handling a broken
   state) and avoids both silently breaking the capacity invariant and
   silently undoing another participant's promotion without their
   knowledge.
2. **What status to restore.** Considered restoring to a hardcoded
   default (`pending`/`Confirmed`) vs. snapshotting the real
   pre-cancellation values. **Decided: snapshot and restore exactly** —
   small schema addition, correct in all cases (e.g. a participant who
   had already paid before cancelling comes back as `paid`, not
   `pending`).
3. **Who / when.** Considered restricting reversion once the training
   has started. **Decided: HRD only, no time restriction** — simplest,
   and HRD is trusted to use judgment on whether reverting still makes
   sense for a given training.

## Design

### Schema (`db/add_cancellation_reversion.sql`, new migration)

```sql
ALTER TABLE otrs_cancellation_requests
  MODIFY status enum('pending','approved','rejected','reverted') NOT NULL DEFAULT 'pending',
  ADD COLUMN pre_cancel_payment_status varchar(24) DEFAULT NULL
    COMMENT 'otrs_registrations.payment_status snapshotted at approval time, for reversion',
  ADD COLUMN pre_cancel_registration_status varchar(24) DEFAULT NULL
    COMMENT 'otrs_registrations.registration_status snapshotted at approval time, for reversion';
```

`process_cancellation.php`'s approve branch is updated to populate these
two columns (from `current_payment_status`/the registration's current
`registration_status`, both already fetched in `$req`) in the same
`UPDATE otrs_cancellation_requests` statement that sets `status =
'approved'`.

`reverted` is a terminal status: once reverted, no further
approve/reject/revert actions apply to that request (same rule as
`rejected` today).

### New endpoint: `hrd/api/revert_cancellation.php`

Same shape/conventions as `process_cancellation.php` (bootstrap →
`display_errors` off → JSON header → HRD role check → method guard →
CSRF → PDO prepared statements → transaction → `otrsAuditLog`):

1. Fetch the cancellation request by id, joined to the registration,
   participant, and training (same join shape as
   `process_cancellation.php`).
2. Reject with an error if `status !== 'approved'`.
3. Slot-conflict check: look for an `otrs_waitlist` row for the same
   `training_id` with `status = 'promoted'` and `promoted_at >=
   cr.reviewed_at` (i.e. promoted at or after this request's approval —
   the same moment the slot was freed). If found, return an error
   naming the promoted participant: *"Cannot revert — this slot was
   already given to {name} from the waitlist. Cancel their registration
   first, then revert."* No changes made.
4. Otherwise, in a transaction:
   - `UPDATE otrs_registrations SET payment_status =
     pre_cancel_payment_status, registration_status =
     pre_cancel_registration_status, updated_at = NOW() WHERE id =
     enrollment_id`.
   - `UPDATE otrs_trainings SET slots = slots - 1 WHERE id = training_id
     AND slots > 0` (mirrors the existing increment logic, floored at
     0 the same way the existing code never lets slots go negative).
   - `UPDATE otrs_cancellation_requests SET status = 'reverted',
     reviewed_by = <current HRD user>, reviewed_at = NOW(),
     review_remarks = <optional remarks from HRD>`. (Re-using
     `reviewed_by`/`reviewed_at` means the approval reviewer's name is
     overwritten with the reverter's — acceptable since the audit log
     and cancellation_logs row retain the full history.)
   - Insert into `otrs_cancellation_logs`: `action = 'reverted'`.
   - `otrsAuditLog(...)` entry, same pattern as the approve/reject
     calls.
   - Reuse the existing FO-notification email block (same recipients:
     `users_cscro8` at `requested_by_location`), adjusted subject/body
     to say the cancellation was **reverted** and the participant's
     registration is active again. No participant-facing email (the
     existing "your registration has been cancelled" email only fires
     on approve; there's no symmetrical "good news" email to build
     here — out of scope unless requested).

### UI: `hrd/cancellation_requests.php`

- Approved rows get a new **Revert** button next to History (the
  `actionBtns` ternary in `loadRequests()` gains a branch for
  `r.status === 'approved'`).
- Confirmation via a SweetAlert2 dialog (mirrors `approveRequest()`),
  warning that this will reinstate the participant's registration and
  take back the training slot.
- On the blocked/conflict case, the error message from the endpoint
  (naming the promoted participant) is shown via `Swal.fire({icon:
  'error', ...})` — no special UI needed beyond displaying the
  message.
- `statusBadge()` gains a `reverted` entry (e.g. grey/blue, label
  "Reverted").
- `showHistory()`'s `iconMap` gains a `reverted` entry (e.g.
  `bi-arrow-counterclockwise`, distinct color) so the timeline modal
  renders it.
- No new filter tab — reverted rows are visible under "All" per the
  non-goals above.

### Endpoints needing to recognize the new status

- `hrd/api/fetch_cancellation_requests.php` — status filter logic must
  not break on `reverted` rows when filter is `all` (likely already
  fine if it does a plain `WHERE status = :status` only when a specific
  filter is requested).
- `api/cancellation_logs.php` — purely reads `otrs_cancellation_logs`
  by `request_id`, no status-aware logic to change.

## What's left to the builder

- Exact SweetAlert2 copy/wording for the revert confirmation and
  success/error toasts (follow the tone of the existing
  approve/reject dialogs).
- Exact badge color for `reverted` (pick something visually distinct
  from pending/approved/rejected — e.g. `#6c757d` grey or `#0dcaf0`
  info-blue).
- Verify `fetch_cancellation_requests.php`'s current filter logic
  before assuming no change is needed there — read it before editing.
