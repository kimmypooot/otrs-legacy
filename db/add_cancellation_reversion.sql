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
