-- One active iam_account_user row per user.
--
-- NOT applied automatically. Run by hand, only with approval, after the release that contains
-- UserHelper::activeAccountRelation(). Step 1 keeps the row that function already picks (the lowest id),
-- so no user's current account changes when it runs.
--
-- ============================================================================================================
-- WARNING: DO NOT RUN STEP 2 (the unique index) YET.
-- These code paths still insert or update an iam_account_user row with is_active = true while the user already
-- has another active row:
--   * nextdeveloper/iam   SyncSameDomainUsersJob (same-domain join)
--   * nextdeveloper/iam   UsersService::create() with addToCurrentAccount, UserHelper::addUserToCurrentAccount()
--   * leo4                AssociateUserWithAccountJob
--   * nextdeveloper/intelligence  PlusCloudsCrmPusher
--   * nextdeveloper/fixlean       TenantUsersService / TenantTeamsService
-- With the index in place those writes fail with a unique violation (SQLSTATE 23505): same-domain join,
-- user creation and the pushers would break. Change them first. is_active also means "membership enabled" in
-- the team list, so the proper fix is a separate "current account" column (follow-up issue).
-- Until then, step 1 can be re-run to remove duplicates that come back.
-- ============================================================================================================

-- 0. Users with more than one active row (read-only)
SELECT count(*) AS users_with_several_active
FROM (SELECT iam_user_id FROM iam_account_user WHERE is_active GROUP BY iam_user_id HAVING count(*) > 1) x;

-- 1. Cleanup: keep the oldest active row per user, turn the others off
BEGIN;

UPDATE iam_account_user au
SET is_active = false
WHERE au.is_active
  AND EXISTS (
      SELECT 1 FROM iam_account_user older
      WHERE older.iam_user_id = au.iam_user_id
        AND older.is_active
        AND older.id < au.id
  );

-- expect 0 before COMMIT
SELECT count(*) FROM (SELECT iam_user_id FROM iam_account_user WHERE is_active GROUP BY iam_user_id HAVING count(*) > 1) x;

COMMIT;

-- 2. Guard. See the WARNING above: only after the writers listed there are changed.
-- CREATE UNIQUE INDEX CONCURRENTLY iam_account_user_one_active_per_user
--     ON iam_account_user (iam_user_id) WHERE is_active;
